<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\MatchSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GameController extends Controller
{
    public function __construct(
        private MatchSettlementService $settlementService
    ) {}

    /**
     * Public listing of games (anonymous users and players can browse/spectate public matches).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Game::query()
            ->publiclyVisible()
            ->with(['playerWhite:id,name,rank', 'playerBlack:id,name,rank', 'winner:id,name'])
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('mode')) {
            $query->where('mode', $request->string('mode'));
        }

        return response()->json($query->paginate(20));
    }

    /**
     * View a single game (public games can be spectated by anyone; private games only by participants or admins).
     */
    public function show(Request $request, Game $game): JsonResponse
    {
        $user = $request->user('sanctum');

        $isStrictlyPublic = $game->is_public || in_array($game->mode, ['competitive', 'tournament'], true);

        if (!$isStrictlyPublic) {
            if (!$user || (!$user->isAdmin() && !$game->isParticipant($user->id))) {
                return response()->json(['message' => 'Esta partida é privada.'], 403);
            }
        }

        $game->load(['playerWhite:id,name,rank', 'playerBlack:id,name,rank', 'winner:id,name', 'tournament:id,name']);

        return response()->json($game);
    }

    /**
     * Authenticated player's personal match history.
     */
    public function myHistory(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $query = Game::query()
            ->where(function ($q) use ($userId) {
                $q->where('player_white_id', $userId)
                    ->orWhere('player_black_id', $userId);
            })
            ->with(['playerWhite:id,name,rank', 'playerBlack:id,name,rank', 'winner:id,name'])
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('mode')) {
            $query->where('mode', $request->string('mode'));
        }

        return response()->json($query->paginate(20));
    }

    /**
     * Create a new game lobby (bot, casual, or competitive).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['sometimes', 'string', Rule::in(['bot', 'casual', 'competitive'])],
            'is_public' => ['sometimes', 'boolean'],
            'entry_fee' => ['sometimes', 'numeric', 'min:1', 'max:1000'],
        ]);

        $user = $request->user();
        $mode = $validated['mode'] ?? 'casual';

        // Ranked (competitive) matches are strictly public per specification
        $isPublic = $mode === 'competitive' ? true : (bool) ($validated['is_public'] ?? true);
        $entryFee = 0.0;

        if ($mode === 'competitive') {
            $defaultFee = (float) SystemSetting::getValue('default_competitive_entry_fee', 10);
            $entryFee = (float) ($validated['entry_fee'] ?? $defaultFee);

            $wallet = $user->getOrCreateWallet();
            if ($wallet->balance < $entryFee) {
                return response()->json([
                    'message' => "Saldo insuficiente. Precisas de {$entryFee} moedas para criar uma partida competitiva.",
                ], 422);
            }
        }

        $isBot = $mode === 'bot';

        $game = Game::create([
            'player_white_id' => $user->id,
            'player_black_id' => null,
            'mode' => $mode,
            'status' => $isBot ? 'playing' : 'pending',
            'is_public' => $isPublic,
            'entry_fee' => $entryFee,
            'entry_charged' => false,
            'is_settled' => false,
            'board_state' => Game::initialBoardState(),
            'moves_history' => [],
            'started_at' => $isBot ? now() : null,
        ]);

        return response()->json([
            'message' => 'Partida criada com sucesso.',
            'game' => $game->load('playerWhite:id,name,rank'),
        ], 201);
    }

    /**
     * Join a pending multiplayer game as the black player.
     */
    public function join(Request $request, Game $game): JsonResponse
    {
        $user = $request->user();

        $joinError = DB::transaction(function () use ($user, $game) {
            $lockedGame = Game::whereKey($game->id)->lockForUpdate()->firstOrFail();

            if ($lockedGame->status !== 'pending' || $lockedGame->mode === 'bot') {
                return ['message' => 'Esta partida não está disponível para adesão.', 'status' => 422];
            }

            if ($lockedGame->player_white_id === $user->id) {
                return ['message' => 'Não podes entrar na tua própria partida como adversário.', 'status' => 422];
            }

            if ($lockedGame->player_black_id !== null) {
                return ['message' => 'A partida já está completa.', 'status' => 422];
            }

            $lockedGame->update([
                'player_black_id' => $user->id,
                'status' => 'playing',
                'started_at' => now(),
            ]);

            return null;
        });

        if ($joinError !== null) {
            return response()->json(['message' => $joinError['message']], $joinError['status']);
        }

        $game->refresh();

        if ($game->mode === 'competitive' && $game->entry_fee > 0) {
            $p1 = User::findOrFail($game->player_white_id);
            $p2 = User::findOrFail($game->player_black_id);

            try {
                $this->settlementService->chargeMatchEntry($p1, $p2, (float) $game->entry_fee, $game);
            } catch (\Throwable $e) {
                $game->update([
                    'player_black_id' => null,
                    'status' => 'pending',
                    'started_at' => null,
                ]);
                throw $e;
            }
        }

        return response()->json([
            'message' => 'Entraste na partida com sucesso.',
            'game' => $game->fresh()->load(['playerWhite:id,name,rank', 'playerBlack:id,name,rank']),
        ]);
    }

    /**
     * Record a move on an active game (for bot/casual/API-driven gameplay).
     */
    public function play(Request $request, Game $game): JsonResponse
    {
        $user = $request->user();

        if (!$game->isParticipant($user->id)) {
            return response()->json(['message' => 'Não fazes parte desta partida.'], 403);
        }

        if ($game->status !== 'playing') {
            return response()->json(['message' => 'Esta partida não está em curso.'], 422);
        }

        $validated = $request->validate([
            'from_row' => ['required', 'integer', 'between:0,7'],
            'from_col' => ['required', 'integer', 'between:0,7'],
            'to_row' => ['required', 'integer', 'between:0,7'],
            'to_col' => ['required', 'integer', 'between:0,7'],
            'captured' => ['sometimes', 'array'],
            'board_state' => ['sometimes', 'array'],
        ]);

        $move = [
            'player_id' => $user->id,
            'from' => ['row' => $validated['from_row'], 'col' => $validated['from_col']],
            'to' => ['row' => $validated['to_row'], 'col' => $validated['to_col']],
            'captured' => $validated['captured'] ?? [],
            'played_at' => now()->toIso8601String(),
        ];

        $history = $game->moves_history ?? [];
        $history[] = $move;

        $game->update([
            'moves_history' => $history,
            'board_state' => $validated['board_state'] ?? $game->board_state,
        ]);

        return response()->json([
            'message' => 'Jogada registada com sucesso.',
            'game_id' => $game->id,
            'move' => $move,
            'game' => $game->fresh(),
        ]);
    }

    /**
     * Participant resigns from an active game.
     */
    public function resign(Request $request, Game $game): JsonResponse
    {
        $user = $request->user();

        if (!$game->isParticipant($user->id)) {
            return response()->json(['message' => 'Não fazes parte desta partida.'], 403);
        }

        if ($game->status !== 'playing') {
            return response()->json(['message' => 'Apenas partidas em curso podem ser abandonadas.'], 422);
        }

        if ($game->mode === 'bot') {
            $game->update([
                'status' => 'finished',
                'winner_id' => null,
                'end_reason' => 'resignation',
                'is_settled' => true,
                'finished_at' => now(),
            ]);
            $this->settlementService->recordBotOrSingleStats($user, null);

            return response()->json([
                'message' => 'Partida contra bot terminada por desistência.',
                'game' => $game->fresh(),
            ]);
        }

        $winnerId = $game->player_white_id === $user->id
            ? $game->player_black_id
            : $game->player_white_id;

        $p1 = User::findOrFail($game->player_white_id);
        $p2 = User::findOrFail($game->player_black_id);

        $result = $this->settlementService->settleMatch(
            $p1,
            $p2,
            $winnerId,
            (float) $game->entry_fee,
            $game,
            'resignation'
        );

        return response()->json([
            'message' => 'Desistência registada e partida finalizada.',
            'game' => $result['game'],
            'prize_awarded' => $result['prize_awarded'],
            'rank_updates' => $result['rank_updates'],
        ]);
    }

    /**
     * Creator cancels their own pending lobby before an opponent joins.
     */
    public function cancel(Request $request, Game $game): JsonResponse
    {
        $user = $request->user();

        if ($game->player_white_id !== $user->id) {
            return response()->json(['message' => 'Apenas o criador pode cancelar a sala pendente.'], 403);
        }

        if ($game->status !== 'pending' || $game->player_black_id !== null) {
            return response()->json(['message' => 'Apenas partidas pendentes sem adversário podem ser canceladas.'], 422);
        }

        $game->update([
            'status' => 'cancelled',
            'end_reason' => 'cancelled',
            'finished_at' => now(),
        ]);

        return response()->json([
            'message' => 'Partida cancelada com sucesso.',
            'game' => $game->fresh(),
        ]);
    }

    /**
     * Internal WebSocket Server / Admin endpoint: create and start a persisted match.
     */
    public function serverStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'player_white_id' => ['required', 'integer', 'exists:users,id'],
            'player_black_id' => ['nullable', 'integer', 'exists:users,id', 'different:player_white_id'],
            'mode' => ['required', 'string', Rule::in(Game::MODES)],
            'status' => ['sometimes', 'string', Rule::in(['pending', 'playing'])],
            'is_public' => ['sometimes', 'boolean'],
            'entry_fee' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'tournament_id' => ['nullable', 'integer', 'exists:tournaments,id'],
            'board_state' => ['sometimes', 'array'],
            'charge_entry' => ['sometimes', 'boolean'],
        ]);

        $mode = $validated['mode'];
        $isPublic = in_array($mode, ['competitive', 'tournament'], true)
            ? true
            : (bool) ($validated['is_public'] ?? true);

        $status = $validated['status'] ?? ($validated['player_black_id'] ?? null || $mode === 'bot' ? 'playing' : 'pending');
        $entryFee = (float) ($validated['entry_fee'] ?? 0);

        $game = Game::create([
            'player_white_id' => $validated['player_white_id'],
            'player_black_id' => $validated['player_black_id'] ?? null,
            'mode' => $mode,
            'status' => $status,
            'is_public' => $isPublic,
            'entry_fee' => $entryFee,
            'tournament_id' => $validated['tournament_id'] ?? null,
            'board_state' => $validated['board_state'] ?? Game::initialBoardState(),
            'moves_history' => [],
            'started_at' => $status === 'playing' ? now() : null,
        ]);

        if (!empty($validated['charge_entry']) && $mode === 'competitive' && $entryFee > 0 && $game->player_black_id) {
            $p1 = User::findOrFail($game->player_white_id);
            $p2 = User::findOrFail($game->player_black_id);
            $this->settlementService->chargeMatchEntry($p1, $p2, $entryFee, $game);
        }

        return response()->json([
            'message' => 'Partida registada pelo servidor de jogo.',
            'game' => $game->fresh(),
        ], 201);
    }

    /**
     * Internal WebSocket Server / Admin endpoint: update board state / moves history.
     */
    public function serverUpdate(Request $request, Game $game): JsonResponse
    {
        if (in_array($game->status, ['finished', 'cancelled'], true)) {
            return response()->json(['message' => 'Partida já encerrada.'], 422);
        }

        $validated = $request->validate([
            'status' => ['sometimes', 'string', Rule::in(['pending', 'playing'])],
            'player_black_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'board_state' => ['sometimes', 'array'],
            'moves_history' => ['sometimes', 'array'],
        ]);

        if (($validated['status'] ?? null) === 'playing' && !$game->started_at) {
            $validated['started_at'] = now();
        }

        $game->update($validated);

        return response()->json([
            'message' => 'Estado da partida atualizado.',
            'game' => $game->fresh(),
        ]);
    }

    /**
     * Internal WebSocket Server / Admin endpoint: finalize match, persist end_reason,
     * settle entry fees/prizes & update ELO rankings.
     */
    public function serverFinish(Request $request, Game $game): JsonResponse
    {
        $validated = $request->validate([
            'winner_id' => ['nullable', 'integer', 'exists:users,id'],
            'end_reason' => ['required', 'string', Rule::in(Game::END_REASONS)],
            'board_state' => ['sometimes', 'array'],
            'moves_history' => ['sometimes', 'array'],
        ]);

        $winnerId = isset($validated['winner_id']) ? (int) $validated['winner_id'] : null;

        if ($game->mode === 'bot' || !$game->player_black_id) {
            if ($game->is_settled) {
                return response()->json(['message' => 'Esta partida já foi liquidada.'], 422);
            }

            if ($winnerId !== null && $winnerId !== $game->player_white_id) {
                return response()->json(['message' => 'Vencedor inválido para partida contra bot.'], 422);
            }

            $game->update([
                'status' => 'finished',
                'winner_id' => $winnerId,
                'end_reason' => $validated['end_reason'],
                'is_settled' => true,
                'board_state' => $validated['board_state'] ?? $game->board_state,
                'moves_history' => $validated['moves_history'] ?? $game->moves_history,
                'finished_at' => now(),
            ]);

            if ($game->player_white_id) {
                $this->settlementService->recordBotOrSingleStats(User::findOrFail($game->player_white_id), $winnerId);
            }

            return response()->json([
                'message' => 'Partida finalizada com sucesso.',
                'game' => $game->fresh(),
            ]);
        }

        $p1 = User::findOrFail($game->player_white_id);
        $p2 = User::findOrFail($game->player_black_id);

        $result = $this->settlementService->settleMatch(
            $p1,
            $p2,
            $winnerId,
            (float) $game->entry_fee,
            $game,
            $validated['end_reason'],
            $validated['board_state'] ?? null,
            $validated['moves_history'] ?? null
        );

        return response()->json([
            'message' => 'Partida finalizada e liquidada com sucesso.',
            'game' => $result['game'],
            'prize_awarded' => $result['prize_awarded'],
            'platform_fee_retained' => $result['platform_fee_retained'],
            'rank_updates' => $result['rank_updates'],
        ]);
    }
}
