<?php

namespace App\Http\Controllers;

use App\Models\Game;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GameController extends Controller
{
    private array $relations = [
        'playerWhite:id,name,rank',
        'playerBlack:id,name,rank',
        'winner:id,name',
        'tournament:id,name',
    ];

    public function index(Request $request): JsonResponse
    {
        return $this->myHistory($request);
    }

    public function show($id): JsonResponse
    {
        $game = Game::with($this->relations)->findOrFail($id);

        return response()->json($game);
    }

    public function myHistory(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $games = Game::with($this->relations)
            ->where(function ($query) use ($userId) {
                $query->where('player_white_id', $userId)
                      ->orWhere('player_black_id', $userId);
            })
            ->orderByDesc('created_at')
            ->get();

        return response()->json($games);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'player_white_id' => ['nullable', 'integer', 'exists:users,id'],
            'player_black_id' => ['nullable', 'integer', 'exists:users,id'],
            'mode' => ['sometimes', 'string', 'in:casual,ranked,competitive,bot,tournament'],
            'status' => ['sometimes', 'string', 'in:pending,waiting,in_progress,finished,cancelled'],
            'is_public' => ['sometimes', 'boolean'],
            'entry_fee' => ['sometimes', 'numeric', 'min:0'],
            'winner_id' => ['nullable', 'integer', 'exists:users,id'],
            'end_reason' => ['nullable', 'string', 'max:100'],
            'tournament_id' => ['nullable', 'integer', 'exists:tournaments,id'],
            'board_state' => ['nullable'],
            'moves_history' => ['nullable'],
        ]);

        $status = $validated['status'] ?? 'finished';
        $mode = $validated['mode']
            ?? (!empty($validated['tournament_id']) ? 'tournament' : (($validated['player_black_id'] ?? null) === null ? 'bot' : 'casual'));

        $game = Game::create([
            'player_white_id' => $validated['player_white_id'] ?? $request->user()->id,
            'player_black_id' => $validated['player_black_id'] ?? null,
            'mode' => $mode,
            'status' => $status,
            'is_public' => $validated['is_public'] ?? true,
            'entry_fee' => $validated['entry_fee'] ?? 0,
            'winner_id' => $validated['winner_id'] ?? null,
            'end_reason' => $validated['end_reason'] ?? null,
            'tournament_id' => $validated['tournament_id'] ?? null,
            'board_state' => $validated['board_state'] ?? null,
            'moves_history' => $validated['moves_history'] ?? [],
            'started_at' => now(),
            'finished_at' => $status === 'finished' ? now() : null,
        ]);

        return response()->json([
            'message' => 'Partida registada com sucesso.',
            'id' => $game->id,
            'game' => $game->load($this->relations),
        ], 201);
    }

    public function join(Request $request, $id): JsonResponse
    {
        $game = Game::findOrFail($id);

        if ($game->player_black_id && $game->player_black_id !== $request->user()->id) {
            return response()->json(['message' => 'Esta partida já está cheia.'], 422);
        }

        $game->update([
            'player_black_id' => $request->user()->id,
            'status' => 'in_progress',
            'started_at' => $game->started_at ?? now(),
        ]);

        return response()->json([
            'message' => 'Entraste na partida.',
            'game' => $game->fresh()->load($this->relations),
        ]);
    }

    public function play(Request $request, $id): JsonResponse
    {
        $game = Game::findOrFail($id);

        $validated = $request->validate([
            'mode' => ['sometimes', 'string', 'in:casual,ranked,competitive,bot,tournament'],
            'status' => ['sometimes', 'string', 'in:pending,waiting,in_progress,finished,cancelled'],
            'winner_id' => ['nullable', 'integer', 'exists:users,id'],
            'end_reason' => ['nullable', 'string', 'max:100'],
            'tournament_id' => ['nullable', 'integer', 'exists:tournaments,id'],
            'board_state' => ['nullable'],
            'moves_history' => ['nullable'],
        ]);

        $status = $validated['status'] ?? $game->status;

        $game->update([
            'mode' => $validated['mode'] ?? $game->mode,
            'status' => $status,
            'winner_id' => array_key_exists('winner_id', $validated) ? $validated['winner_id'] : $game->winner_id,
            'end_reason' => $validated['end_reason'] ?? $game->end_reason,
            'tournament_id' => array_key_exists('tournament_id', $validated) ? $validated['tournament_id'] : $game->tournament_id,
            'board_state' => $validated['board_state'] ?? $game->board_state,
            'moves_history' => $validated['moves_history'] ?? $game->moves_history,
            'finished_at' => $status === 'finished' ? ($game->finished_at ?? now()) : $game->finished_at,
        ]);

        return response()->json([
            'message' => 'Partida atualizada com sucesso.',
            'game' => $game->fresh()->load($this->relations),
        ]);
    }

    public function resign(Request $request, $id): JsonResponse
    {
        $game = Game::findOrFail($id);
        $userId = $request->user()->id;
        $winnerId = $game->player_white_id === $userId ? $game->player_black_id : $game->player_white_id;

        $game->update([
            'status' => 'finished',
            'winner_id' => $winnerId,
            'end_reason' => 'resignation',
            'finished_at' => now(),
        ]);

        return response()->json([
            'message' => 'Desistência registada.',
            'game' => $game->fresh()->load($this->relations),
        ]);
    }

    public function cancel(Request $request, $id): JsonResponse
    {
        $game = Game::findOrFail($id);

        $game->update([
            'status' => 'cancelled',
            'end_reason' => 'cancelled',
            'finished_at' => now(),
        ]);

        return response()->json([
            'message' => 'Partida cancelada.',
            'game' => $game->fresh()->load($this->relations),
        ]);
    }

    // --- Rotas Internas para o Servidor WebSocket (/api/internal/games) ---

    public function serverStore(Request $request): JsonResponse
    {
        return $this->store($request);
    }

    public function serverUpdate(Request $request, $id): JsonResponse
    {
        return $this->play($request, $id);
    }

    public function serverFinish(Request $request, $id): JsonResponse
    {
        $game = Game::findOrFail($id);

        $validated = $request->validate([
            'mode' => ['sometimes', 'string', 'in:casual,ranked,competitive,bot,tournament'],
            'winner_id' => ['nullable', 'integer', 'exists:users,id'],
            'end_reason' => ['nullable', 'string', 'max:100'],
            'tournament_id' => ['nullable', 'integer', 'exists:tournaments,id'],
            'board_state' => ['nullable'],
            'moves_history' => ['nullable'],
        ]);

        $game->update([
            'mode' => $validated['mode'] ?? $game->mode,
            'status' => 'finished',
            'winner_id' => array_key_exists('winner_id', $validated) ? $validated['winner_id'] : $game->winner_id,
            'end_reason' => $validated['end_reason'] ?? $game->end_reason ?? 'completed',
            'tournament_id' => array_key_exists('tournament_id', $validated) ? $validated['tournament_id'] : $game->tournament_id,
            'board_state' => $validated['board_state'] ?? $game->board_state,
            'moves_history' => $validated['moves_history'] ?? $game->moves_history,
            'finished_at' => now(),
        ]);

        return response()->json([
            'message' => 'Partida finalizada pelo servidor.',
            'game' => $game->fresh()->load($this->relations),
        ]);
    }
}