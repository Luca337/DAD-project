<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Game;
use App\Models\SystemSetting;
use App\Models\Tournament;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\EloService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TournamentController extends Controller
{
    public function __construct(
        private EloService $eloService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Tournament::withCount('participants')
            ->with('winner:id,name')
            ->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        return response()->json($query->paginate(15));
    }

    public function show(Tournament $tournament): JsonResponse
    {
        $tournament->load([
            'participants:id,name,rank',
            'winner:id,name,rank',
            'games:id,tournament_id,player_white_id,player_black_id,status,winner_id,end_reason',
        ]);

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

        AuditLog::record(
            $request->user()?->id,
            'tournament.created',
            Tournament::class,
            $tournament->id,
            ['name' => $tournament->name, 'entry_fee' => $tournament->entry_fee, 'max_players' => $tournament->max_players],
            $request
        );

        return response()->json([
            'message' => 'Torneio criado com sucesso.',
            'tournament' => $tournament,
        ], 201);
    }

    public function join(Request $request, Tournament $tournament): JsonResponse
    {
        $user = $request->user();

        $result = DB::transaction(function () use ($user, $tournament) {
            $lockedTournament = Tournament::whereKey($tournament->id)->lockForUpdate()->firstOrFail();

            if ($lockedTournament->status !== 'open') {
                return ['error' => 'Este torneio já não aceita inscrições.', 'status' => 422];
            }

            if ($lockedTournament->participants()->where('user_id', $user->id)->exists()) {
                return ['error' => 'Já estás inscrito neste torneio.', 'status' => 422];
            }

            if ($lockedTournament->participants()->count() >= $lockedTournament->max_players) {
                return ['error' => 'O torneio já atingiu o limite máximo de jogadores.', 'status' => 422];
            }

            $wallet = Wallet::firstOrCreate(['user_id' => $user->id], ['balance' => 0]);
            $lockedWallet = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            if ($lockedWallet->balance < $lockedTournament->entry_fee) {
                return [
                    'error' => "Saldo insuficiente. Precisas de {$lockedTournament->entry_fee} moedas.",
                    'status' => 422,
                ];
            }

            $lockedWallet->decrement('balance', $lockedTournament->entry_fee);
            $lockedTournament->increment('prize_pool', $lockedTournament->entry_fee);
            $lockedTournament->participants()->attach($user->id, ['status' => 'registered']);

            Transaction::create([
                'wallet_id' => $lockedWallet->id,
                'type' => 'tournament_fee',
                'amount' => -$lockedTournament->entry_fee,
                'platform_fee' => 0,
                'payment_reference' => "TOURNAMENT:{$lockedTournament->id}",
                'tournament_id' => $lockedTournament->id,
            ]);

            if ($lockedTournament->participants()->count() === $lockedTournament->max_players) {
                $this->startTournamentBracket($lockedTournament);
            }

            return [
                'balance' => (float) $lockedWallet->fresh()->balance,
                'tournament' => $lockedTournament->fresh()->load('participants:id,name,rank'),
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['status']);
        }

        return response()->json([
            'message' => 'Inscrição no torneio efetuada com sucesso.',
            'current_balance' => $result['balance'],
            'tournament' => $result['tournament'],
        ], 201);
    }

    public function recordMatchResult(Request $request, Tournament $tournament): JsonResponse
    {
        $validated = $request->validate([
            'round' => ['required', 'integer', 'min:1'],
            'match_index' => ['required', 'integer', 'min:0'],
            'winner_id' => ['required', 'integer', 'exists:users,id'],
            'end_reason' => ['nullable', 'string', 'in:' . implode(',', Game::END_REASONS)],
        ]);

        $feeRate = (float) SystemSetting::getValue('platform_fee_rate', 0.10);

        $outcome = DB::transaction(function () use ($tournament, $validated, $feeRate) {
            $lockedTournament = Tournament::whereKey($tournament->id)->lockForUpdate()->firstOrFail();

            if ($lockedTournament->status !== 'in_progress') {
                return ['error' => 'O torneio não está em curso.', 'status' => 422];
            }

            $bracket = $lockedTournament->bracket_data;
            $roundKey = 'round_' . $validated['round'];
            $matchIndex = $validated['match_index'];

            if (!isset($bracket[$roundKey][$matchIndex])) {
                return ['error' => 'Partida não encontrada no bracket.', 'status' => 404];
            }

            $match = $bracket[$roundKey][$matchIndex];

            if ($match['winner_id'] !== null) {
                return ['error' => 'O resultado desta partida já foi registado.', 'status' => 422];
            }

            $p1Id = $match['player1_id'];
            $p2Id = $match['player2_id'];
            $winnerId = (int) $validated['winner_id'];

            if (!$p1Id || !$p2Id || !in_array($winnerId, [$p1Id, $p2Id], true)) {
                return ['error' => 'Vencedor inválido para esta partida.', 'status' => 422];
            }

            $loserId = $winnerId === $p1Id ? $p2Id : $p1Id;

            $bracket[$roundKey][$matchIndex]['winner_id'] = $winnerId;
            $lockedTournament->participants()->updateExistingPivot($loserId, ['status' => 'eliminated']);

            if (!empty($match['game_id'])) {
                Game::whereKey($match['game_id'])->update([
                    'status' => 'finished',
                    'winner_id' => $winnerId,
                    'end_reason' => $validated['end_reason'] ?? 'victory',
                    'is_settled' => true,
                    'finished_at' => now(),
                ]);
            }

            $player1 = User::findOrFail($p1Id);
            $player2 = User::findOrFail($p2Id);
            $player1->increment('games_played');
            $player2->increment('games_played');
            ($winnerId === $p1Id ? $player1 : $player2)->increment('wins');
            ($winnerId === $p1Id ? $player2 : $player1)->increment('losses');

            $this->eloService->updateMatchRatings($player1->fresh(), $player2->fresh(), $winnerId);

            $nextRoundKey = 'round_' . ($validated['round'] + 1);

            if (isset($bracket[$nextRoundKey])) {
                $nextMatchIndex = intdiv($matchIndex, 2);
                $slot = ($matchIndex % 2 === 0) ? 'player1_id' : 'player2_id';
                $bracket[$nextRoundKey][$nextMatchIndex][$slot] = $winnerId;

                $nextMatch = $bracket[$nextRoundKey][$nextMatchIndex];
                if ($nextMatch['player1_id'] && $nextMatch['player2_id'] && empty($nextMatch['game_id'])) {
                    $nextGame = Game::create([
                        'player_white_id' => $nextMatch['player1_id'],
                        'player_black_id' => $nextMatch['player2_id'],
                        'mode' => 'tournament',
                        'status' => 'pending',
                        'is_public' => true,
                        'tournament_id' => $lockedTournament->id,
                        'board_state' => Game::initialBoardState(),
                        'moves_history' => [],
                    ]);
                    $bracket[$nextRoundKey][$nextMatchIndex]['game_id'] = $nextGame->id;
                }

                $lockedTournament->update(['bracket_data' => $bracket]);
            } else {
                $totalPool = (float) $lockedTournament->prize_pool;
                $platformFee = round($totalPool * $feeRate, 2);
                $netPrizePool = round($totalPool - $platformFee, 2);

                $championPrize = round($netPrizePool * 0.75, 2);
                $runnerUpPrize = round($netPrizePool - $championPrize, 2);

                $championWallet = Wallet::firstOrCreate(['user_id' => $winnerId], ['balance' => 0]);
                $lockedChampionWallet = Wallet::whereKey($championWallet->id)->lockForUpdate()->firstOrFail();
                $lockedChampionWallet->increment('balance', $championPrize);

                $runnerUpWallet = Wallet::firstOrCreate(['user_id' => $loserId], ['balance' => 0]);
                $lockedRunnerUpWallet = Wallet::whereKey($runnerUpWallet->id)->lockForUpdate()->firstOrFail();
                $lockedRunnerUpWallet->increment('balance', $runnerUpPrize);

                $lockedTournament->participants()->updateExistingPivot($winnerId, ['status' => 'winner']);

                Transaction::create([
                    'wallet_id' => $lockedChampionWallet->id,
                    'type' => 'prize',
                    'amount' => $championPrize,
                    'platform_fee' => $platformFee,
                    'payment_reference' => "TOURNAMENT:{$lockedTournament->id}:1ST",
                    'tournament_id' => $lockedTournament->id,
                ]);

                if ($runnerUpPrize > 0) {
                    Transaction::create([
                        'wallet_id' => $lockedRunnerUpWallet->id,
                        'type' => 'prize',
                        'amount' => $runnerUpPrize,
                        'platform_fee' => 0,
                        'payment_reference' => "TOURNAMENT:{$lockedTournament->id}:2ND",
                        'tournament_id' => $lockedTournament->id,
                    ]);
                }

                $lockedTournament->update([
                    'status' => 'completed',
                    'winner_id' => $winnerId,
                    'bracket_data' => $bracket,
                ]);
            }

            return [
                'tournament' => $lockedTournament->fresh()->load(['participants:id,name,rank', 'winner:id,name']),
            ];
        });

        if (isset($outcome['error'])) {
            return response()->json(['message' => $outcome['error']], $outcome['status']);
        }

        return response()->json([
            'message' => $outcome['tournament']->status === 'completed'
                ? 'Torneio concluído e prémios distribuídos!'
                : 'Resultado registado e vencedor avançou no bracket.',
            'tournament' => $outcome['tournament'],
        ]);
    }

    public function cancel(Request $request, Tournament $tournament): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $tournament) {
            $lockedTournament = Tournament::whereKey($tournament->id)->lockForUpdate()->firstOrFail();

            if (!in_array($lockedTournament->status, ['open', 'in_progress'], true)) {
                return ['error' => 'Apenas torneios abertos ou em curso podem ser cancelados.', 'status' => 422];
            }

            foreach ($lockedTournament->participants as $participant) {
                $wallet = Wallet::firstOrCreate(['user_id' => $participant->id], ['balance' => 0]);
                $lockedWallet = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
                $lockedWallet->increment('balance', $lockedTournament->entry_fee);

                Transaction::create([
                    'wallet_id' => $lockedWallet->id,
                    'type' => 'refund',
                    'amount' => $lockedTournament->entry_fee,
                    'platform_fee' => 0,
                    'payment_reference' => "TOURNAMENT:{$lockedTournament->id}:REFUND",
                    'tournament_id' => $lockedTournament->id,
                ]);
            }

            Game::where('tournament_id', $lockedTournament->id)
                ->whereIn('status', ['pending', 'playing'])
                ->update([
                    'status' => 'cancelled',
                    'end_reason' => 'cancelled',
                    'finished_at' => now(),
                ]);

            $lockedTournament->update([
                'status' => 'cancelled',
                'prize_pool' => 0,
            ]);

            AuditLog::record(
                $request->user()?->id,
                'tournament.cancelled',
                Tournament::class,
                $lockedTournament->id,
                ['refunded_players' => $lockedTournament->participants()->count()],
                $request
            );

            return ['tournament' => $lockedTournament->fresh()];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['status']);
        }

        return response()->json([
            'message' => 'Torneio cancelado e inscrições reembolsadas.',
            'tournament' => $result['tournament'],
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
            $p1Id = $seededPlayers[$i]->id;
            $p2Id = $seededPlayers[$totalPlayers - 1 - $i]->id;

            $game = Game::create([
                'player_white_id' => $p1Id,
                'player_black_id' => $p2Id,
                'mode' => 'tournament',
                'status' => 'pending',
                'is_public' => true,
                'tournament_id' => $tournament->id,
                'board_state' => Game::initialBoardState(),
                'moves_history' => [],
            ]);

            $round1Matches[] = [
                'player1_id' => $p1Id,
                'player2_id' => $p2Id,
                'winner_id' => null,
                'game_id' => $game->id,
            ];
        }
        $bracket['round_1'] = $round1Matches;

        for ($r = 2; $r <= $totalRounds; $r++) {
            $matchesInRound = intdiv($totalPlayers, (int) pow(2, $r));
            $bracket['round_' . $r] = array_fill(0, $matchesInRound, [
                'player1_id' => null,
                'player2_id' => null,
                'winner_id' => null,
                'game_id' => null,
            ]);
        }

        $tournament->update([
            'status' => 'in_progress',
            'bracket_data' => $bracket,
        ]);
    }
}
