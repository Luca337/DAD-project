<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\MatchSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MatchEconomyController extends Controller
{
    public function __construct(
        private MatchSettlementService $settlementService
    ) {}

    public function rankings(): JsonResponse
    {
        $players = User::where('role', '!=', 'admin')
            ->where('is_blocked', false)
            ->orderByDesc('rank')
            ->orderByDesc('wins')
            ->orderBy('id')
            ->select(['id', 'name', 'rank', 'games_played', 'wins', 'losses', 'draws'])
            ->paginate(20);

        return response()->json($players);
    }

    public function chargeEntry(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'player1_id' => ['required', 'integer', 'exists:users,id'],
            'player2_id' => ['required', 'integer', 'exists:users,id', 'different:player1_id'],
            'entry_fee' => ['sometimes', 'numeric', 'min:1', 'max:1000'],
            'game_id' => ['nullable', 'integer', 'exists:games,id'],
        ]);

        $defaultFee = (float) SystemSetting::getValue('default_competitive_entry_fee', 10);
        $entryFee = (float) ($validated['entry_fee'] ?? $defaultFee);

        $p1 = User::findOrFail($validated['player1_id']);
        $p2 = User::findOrFail($validated['player2_id']);
        $game = isset($validated['game_id']) ? Game::findOrFail($validated['game_id']) : null;

        $balances = $this->settlementService->chargeMatchEntry($p1, $p2, $entryFee, $game);

        return response()->json([
            'message' => 'Taxas de entrada cobradas com sucesso.',
            'entry_fee_per_player' => $entryFee,
            'total_pot' => $entryFee * 2,
            'player1_balance' => $balances['player1_balance'],
            'player2_balance' => $balances['player2_balance'],
        ], 201);
    }

    public function settleMatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'player1_id' => ['required', 'integer', 'exists:users,id'],
            'player2_id' => ['required', 'integer', 'exists:users,id', 'different:player1_id'],
            'winner_id' => ['nullable', 'integer', 'exists:users,id'],
            'entry_fee' => ['sometimes', 'numeric', 'min:1', 'max:1000'],
            'game_id' => ['nullable', 'integer', 'exists:games,id'],
            'end_reason' => ['nullable', 'string', 'in:' . implode(',', Game::END_REASONS)],
        ]);

        $p1 = User::findOrFail($validated['player1_id']);
        $p2 = User::findOrFail($validated['player2_id']);
        $winnerId = isset($validated['winner_id']) ? (int) $validated['winner_id'] : null;
        $defaultFee = (float) SystemSetting::getValue('default_competitive_entry_fee', 10);
        $entryFee = (float) ($validated['entry_fee'] ?? $defaultFee);
        $game = isset($validated['game_id']) ? Game::findOrFail($validated['game_id']) : null;

        $result = $this->settlementService->settleMatch(
            $p1,
            $p2,
            $winnerId,
            $entryFee,
            $game,
            $validated['end_reason'] ?? null
        );

        return response()->json([
            'message' => 'Partida liquidada e rankings atualizados.',
            'winner_id' => $winnerId,
            'prize_awarded' => $result['prize_awarded'],
            'platform_fee_retained' => $result['platform_fee_retained'],
            'rank_updates' => $result['rank_updates'],
        ]);
    }
}
