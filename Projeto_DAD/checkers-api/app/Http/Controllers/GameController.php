<?php

namespace App\Http\Controllers;

use App\Models\Game;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GameController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->myHistory($request);
    }

    public function myHistory(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $games = Game::with([
                'playerWhite:id,name,rank',
                'playerBlack:id,name,rank',
                'winner:id,name',
            ])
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
            'player_black_id' => ['nullable', 'integer', 'exists:users,id'], // null = Bot
            'status' => ['sometimes', 'in:pending,in_progress,finished'],
            'winner_id' => ['nullable', 'integer', 'exists:users,id'],
            'moves_history' => ['nullable'],
        ]);

        $game = Game::create([
            'player_white_id' => $validated['player_white_id'] ?? $request->user()->id,
            'player_black_id' => $validated['player_black_id'] ?? null,
            'status' => $validated['status'] ?? 'finished',
            'winner_id' => $validated['winner_id'] ?? null,
            'moves_history' => $validated['moves_history'] ?? [],
        ]);

        return response()->json([
            'message' => 'Partida registada com sucesso.',
            'game' => $game->load(['playerWhite:id,name,rank', 'playerBlack:id,name,rank', 'winner:id,name']),
        ], 201);
    }

    public function play(Request $request, $id): JsonResponse
    {
        $game = Game::findOrFail($id);

        $validated = $request->validate([
            'status' => ['sometimes', 'in:pending,in_progress,finished'],
            'winner_id' => ['nullable', 'integer', 'exists:users,id'],
            'moves_history' => ['nullable'],
        ]);

        $game->update([
            'status' => $validated['status'] ?? $game->status,
            'winner_id' => array_key_exists('winner_id', $validated) ? $validated['winner_id'] : $game->winner_id,
            'moves_history' => $validated['moves_history'] ?? $game->moves_history,
        ]);

        return response()->json([
            'message' => 'Partida atualizada com sucesso.',
            'game' => $game->fresh()->load(['playerWhite:id,name,rank', 'playerBlack:id,name,rank', 'winner:id,name']),
        ]);
    }
}