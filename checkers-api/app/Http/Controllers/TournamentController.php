<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\Tournament;
use App\Models\Transaction;
use App\Models\User;
use App\Services\EloService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TournamentController extends Controller
{
    private const PLATFORM_FEE_RATE = 0.10;

    public function __construct(
        private EloService $eloService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $userId = auth('sanctum')->id();

        $tournaments = Tournament::withCount('participants')
            ->with(['participants:id,name,rank', 'winner:id,name'])
            ->orderByDesc('created_at')
            ->paginate(15);

        $tournaments->getCollection()->transform(function (Tournament $tournament) use ($userId) {
            $tournament->is_registered = $userId
                ? $tournament->participants->contains('id', $userId)
                : false;
            return $tournament;
        });

        return response()->json($tournaments);
    }

    public function show(Tournament $tournament): JsonResponse
    {
        $userId = auth('sanctum')->id();

        $tournament->loadCount('participants')
            ->load(['participants:id,name,rank', 'winner:id,name,rank']);

        $tournament->is_registered = $userId
            ? $tournament->participants->contains('id', $userId)
            : false;

        return response()->json($tournament);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'entry_fee' => ['required', 'numeric', 'min:5', 'max:500'],
            'max_players' => ['required', 'integer', Rule::in([4, 8, 16])],
            'starts_at' => ['nullable', 'date'],
        ]);

        $tournament = Tournament::create([
            'name' => $validated['name'],
            'entry_fee' => $validated['entry_fee'],
            'max_players' => $validated['max_players'],
            'prize_pool' => 0,
            'status' => 'open',
            'starts_at' => $validated['starts_at'] ?? now()->addHour(),
        ]);

        return response()->json([
            'message' => 'Torneio criado com sucesso.',
            'tournament' => $tournament->loadCount('participants'),
        ], 201);
    }

    public function join(Request $request, Tournament $tournament): JsonResponse
    {
        $user = $request->user();

        if ($tournament->status !== 'open') {
            return response()->json(['message' => 'Este torneio já não aceita inscrições.'], 422);
        }

        if ($tournament->participants()->where('user_id', $user->id)->exists()) {
            return response()->json(['message' => 'Já estás inscrito neste torneio.'], 422);
        }

        if ($tournament->participants()->count() >= (int) $tournament->max_players) {
            return response()->json(['message' => 'O torneio já atingiu o limite máximo de jogadores.'], 422);
        }

        $wallet = $user->getOrCreateWallet();

        if ($wallet->balance < $tournament->entry_fee) {
            return response()->json([
                'message' => "Saldo insuficiente. Precisas de {$tournament->entry_fee} moedas.",
            ], 422);
        }

        DB::transaction(function () use ($user, $wallet, $tournament) {
            $wallet->decrement('balance', $tournament->entry_fee);
            $tournament->increment('prize_pool', $tournament->entry_fee);

            $tournament->participants()->attach($user->id, ['status' => 'registered']);

            Transaction::create([
                'wallet_id' => $wallet->id,
                'type' => 'game_fee',
                'amount' => -$tournament->entry_fee,
                'platform_fee' => 0,
                'payment_reference' => "TOURNAMENT:{$tournament->id}",
            ]);

            if ($tournament->participants()->count() >= (int) $tournament->max_players) {
                $this->startTournamentBracket($tournament);
            }
        });

        $updatedTournament = $tournament->fresh()
            ->loadCount('participants')
            ->load(['participants:id,name,rank', 'winner:id,name']);
        $updatedTournament->is_registered = true;

        return response()->json([
            'message' => $updatedTournament->status === 'in_progress'
                ? 'Inscrição efetuada! O torneio atingiu o máximo de jogadores e começou.'
                : 'Inscrição no torneio efetuada com sucesso.',
            'current_balance' => (float) $wallet->fresh()->balance,
            'tournament' => $updatedTournament,
        ], 201);
    }

    public function recordMatchResult(Request $request, Tournament $tournament): JsonResponse
    {
        if ($tournament->status !== 'in_progress') {
            return response()->json(['message' => 'O torneio não está em curso.'], 422);
        }

        $validated = $request->validate([
            'round' => ['required', 'integer', 'min:1'],
            'match_index' => ['required', 'integer', 'min:0'],
            'winner_id' => ['required', 'integer', 'exists:users,id'],
            'end_reason' => ['nullable', 'string', 'max:100'],
            'moves_history' => ['nullable'],
        ]);

        $bracket = $tournament->bracket_data;
        $roundKey = 'round_' . $validated['round'];
        $matchIndex = $validated['match_index'];

        if (!isset($bracket[$roundKey][$matchIndex])) {
            return response()->json(['message' => 'Partida não encontrada no bracket.'], 404);
        }

        $match = $bracket[$roundKey][$matchIndex];

        if ($match['winner_id'] !== null) {
            return response()->json(['message' => 'O resultado desta partida já foi registado.'], 422);
        }

        $p1Id = $match['player1_id'];
        $p2Id = $match['player2_id'];
        $winnerId = (int) $validated['winner_id'];

        if (!$p1Id || !$p2Id || !in_array($winnerId, [$p1Id, $p2Id], true)) {
            return response()->json(['message' => 'Vencedor inválido para esta partida.'], 422);
        }

        $loserId = $winnerId === $p1Id ? $p2Id : $p1Id;

        DB::transaction(function () use ($tournament, &$bracket, $roundKey, $matchIndex, $validated, $p1Id, $p2Id, $winnerId, $loserId) {
            $bracket[$roundKey][$matchIndex]['winner_id'] = $winnerId;
            $tournament->participants()->updateExistingPivot($loserId, ['status' => 'eliminated']);

            $player1 = User::findOrFail($p1Id);
            $player2 = User::findOrFail($p2Id);
            $this->eloService->updateMatchRatings($player1, $player2, $winnerId);

            // Regista ou finaliza a partida de torneio no histórico de jogos (GET /api/my-games)
            $existingGame = Game::where('tournament_id', $tournament->id)
                ->where(function ($q) use ($p1Id, $p2Id) {
                    $q->where(function ($sub) use ($p1Id, $p2Id) {
                        $sub->where('player_white_id', $p1Id)->where('player_black_id', $p2Id);
                    })->orWhere(function ($sub) use ($p1Id, $p2Id) {
                        $sub->where('player_white_id', $p2Id)->where('player_black_id', $p1Id);
                    });
                })
                ->where('status', '!=', 'finished')
                ->latest()
                ->first();

            if ($existingGame) {
                $existingGame->update([
                    'mode' => 'tournament',
                    'status' => 'finished',
                    'winner_id' => $winnerId,
                    'end_reason' => $validated['end_reason'] ?? $existingGame->end_reason ?? 'completed',
                    'moves_history' => $validated['moves_history'] ?? $existingGame->moves_history,
                    'finished_at' => now(),
                ]);
            } else {
                Game::create([
                    'player_white_id' => $p1Id,
                    'player_black_id' => $p2Id,
                    'mode' => 'tournament',
                    'status' => 'finished',
                    'is_public' => true,
                    'entry_fee' => $tournament->entry_fee,
                    'winner_id' => $winnerId,
                    'end_reason' => $validated['end_reason'] ?? 'completed',
                    'tournament_id' => $tournament->id,
                    'moves_history' => $validated['moves_history'] ?? [],
                    'started_at' => now(),
                    'finished_at' => now(),
                ]);
            }

            $nextRoundKey = 'round_' . ($validated['round'] + 1);

            if (isset($bracket[$nextRoundKey])) {
                $nextMatchIndex = intdiv($matchIndex, 2);
                $slot = ($matchIndex % 2 === 0) ? 'player1_id' : 'player2_id';
                $bracket[$nextRoundKey][$nextMatchIndex][$slot] = $winnerId;
                $tournament->update(['bracket_data' => $bracket]);
            } else {
                $totalPool = (float) $tournament->prize_pool;
                $platformFee = round($totalPool * self::PLATFORM_FEE_RATE, 2);
                $netPrizePool = round($totalPool - $platformFee, 2);

                $championPrize = round($netPrizePool * 0.75, 2);
                $runnerUpPrize = round($netPrizePool - $championPrize, 2);

                $championWallet = User::findOrFail($winnerId)->getOrCreateWallet();
                $runnerUpWallet = User::findOrFail($loserId)->getOrCreateWallet();

                $championWallet->increment('balance', $championPrize);
                $runnerUpWallet->increment('balance', $runnerUpPrize);

                $tournament->participants()->updateExistingPivot($winnerId, ['status' => 'winner']);

                Transaction::create([
                    'wallet_id' => $championWallet->id,
                    'type' => 'prize',
                    'amount' => $championPrize,
                    'platform_fee' => $platformFee,
                    'payment_reference' => "TOURNAMENT:{$tournament->id}:1ST",
                ]);

                if ($runnerUpPrize > 0) {
                    Transaction::create([
                        'wallet_id' => $runnerUpWallet->id,
                        'type' => 'prize',
                        'amount' => $runnerUpPrize,
                        'platform_fee' => 0,
                        'payment_reference' => "TOURNAMENT:{$tournament->id}:2ND",
                    ]);
                }

                $tournament->update([
                    'status' => 'completed',
                    'winner_id' => $winnerId,
                    'bracket_data' => $bracket,
                ]);
            }
        });

        return response()->json([
            'message' => $tournament->fresh()->status === 'completed'
                ? 'Torneio concluído e prémios distribuídos!'
                : 'Resultado registado e vencedor avançou no bracket.',
            'tournament' => $tournament->fresh()->loadCount('participants')->load(['participants:id,name,rank', 'winner:id,name']),
        ]);
    }

    public function cancel(Tournament $tournament): JsonResponse
    {
        if ($tournament->status !== 'open') {
            return response()->json(['message' => 'Apenas torneios abertos podem ser cancelados.'], 422);
        }

        DB::transaction(function () use ($tournament) {
            foreach ($tournament->participants as $participant) {
                $wallet = $participant->getOrCreateWallet();
                $wallet->increment('balance', $tournament->entry_fee);

                Transaction::create([
                    'wallet_id' => $wallet->id,
                    'type' => 'prize',
                    'amount' => $tournament->entry_fee,
                    'platform_fee' => 0,
                    'payment_reference' => "TOURNAMENT:{$tournament->id}:REFUND",
                ]);
            }

            $tournament->update([
                'status' => 'cancelled',
                'prize_pool' => 0,
            ]);
        });

        return response()->json([
            'message' => 'Torneio cancelado e inscrições reembolsadas.',
            'tournament' => $tournament->fresh()->loadCount('participants'),
        ]);
    }

    private function startTournamentBracket(Tournament $tournament): void
    {
        $seededPlayers = $tournament->participants()->orderByDesc('rank')->get()->values();

        foreach ($seededPlayers as $index => $player) {
            $tournament->participants()->updateExistingPivot($player->id, ['seed' => $index + 1]);
        }

        $totalPlayers = $seededPlayers->count();
        $totalRounds = (int) log($totalPlayers, 2);
        $bracket = [];

        $round1Matches = [];
        $half = intdiv($totalPlayers, 2);
        for ($i = 0; $i < $half; $i++) {
            $round1Matches[] = [
                'player1_id' => $seededPlayers[$i]->id,
                'player2_id' => $seededPlayers[$totalPlayers - 1 - $i]->id,
                'winner_id' => null,
            ];
        }
        $bracket['round_1'] = $round1Matches;

        for ($r = 2; $r <= $totalRounds; $r++) {
            $matchesInRound = intdiv($totalPlayers, (int) pow(2, $r));
            $bracket['round_' . $r] = array_fill(0, $matchesInRound, [
                'player1_id' => null,
                'player2_id' => null,
                'winner_id' => null,
            ]);
        }

        $tournament->update([
            'status' => 'in_progress',
            'bracket_data' => $bracket,
        ]);
    }
}