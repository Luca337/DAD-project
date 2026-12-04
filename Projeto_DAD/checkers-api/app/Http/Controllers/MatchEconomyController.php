<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Models\User;
use App\Services\EloService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MatchEconomyController extends Controller
{
    private const DEFAULT_ENTRY_FEE = 10;
    private const PLATFORM_FEE_RATE = 0.10;

    public function __construct(
        private EloService $eloService
    ) {}

    public function rankings(): JsonResponse
    {
        $players = User::where('role', '!=', 'admin')
            ->orderByDesc('rank')
            ->orderBy('id')
            ->select(['id', 'name', 'rank'])
            ->paginate(20);

        return response()->json($players);
    }

    public function chargeEntry(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'player1_id' => ['required', 'integer', 'exists:users,id'],
            'player2_id' => ['required', 'integer', 'exists:users,id', 'different:player1_id'],
            'entry_fee' => ['sometimes', 'numeric', 'min:1', 'max:1000'],
            'game_id' => ['nullable', 'integer'],
        ]);

        $entryFee = (float) ($validated['entry_fee'] ?? self::DEFAULT_ENTRY_FEE);
        $gameRef = isset($validated['game_id']) ? "GAME:{$validated['game_id']}" : 'MATCH_ENTRY';

        $p1 = User::findOrFail($validated['player1_id']);
        $p2 = User::findOrFail($validated['player2_id']);
        $w1 = $p1->getOrCreateWallet();
        $w2 = $p2->getOrCreateWallet();

        if ($w1->balance < $entryFee || $w2->balance < $entryFee) {
            return response()->json([
                'message' => "Saldo insuficiente. Ambos os jogadores precisam de {$entryFee} moedas.",
            ], 422);
        }

        DB::transaction(function () use ($w1, $w2, $entryFee, $gameRef) {
            foreach ([$w1, $w2] as $wallet) {
                $wallet->decrement('balance', $entryFee);
                Transaction::create([
                    'wallet_id' => $wallet->id,
                    'type' => 'game_fee',
                    'amount' => -$entryFee,
                    'platform_fee' => 0,
                    'payment_reference' => $gameRef,
                ]);
            }
        });

        return response()->json([
            'message' => 'Taxas de entrada cobradas com sucesso.',
            'entry_fee_per_player' => $entryFee,
            'total_pot' => $entryFee * 2,
            'player1_balance' => (float) $w1->fresh()->balance,
            'player2_balance' => (float) $w2->fresh()->balance,
        ], 201);
    }

    public function settleMatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'player1_id' => ['required', 'integer', 'exists:users,id'],
            'player2_id' => ['required', 'integer', 'exists:users,id', 'different:player1_id'],
            'winner_id' => ['nullable', 'integer', 'exists:users,id'],
            'entry_fee' => ['sometimes', 'numeric', 'min:1', 'max:1000'],
            'game_id' => ['nullable', 'integer'],
        ]);

        if (
            isset($validated['winner_id']) &&
            !in_array((int) $validated['winner_id'], [(int) $validated['player1_id'], (int) $validated['player2_id']], true)
        ) {
            return response()->json(['message' => 'O vencedor tem de ser um dos dois jogadores.'], 422);
        }

        $p1 = User::findOrFail($validated['player1_id']);
        $p2 = User::findOrFail($validated['player2_id']);
        $winnerId = isset($validated['winner_id']) ? (int) $validated['winner_id'] : null;
        $entryFee = (float) ($validated['entry_fee'] ?? self::DEFAULT_ENTRY_FEE);
        $gameRef = isset($validated['game_id']) ? "GAME:{$validated['game_id']}" : 'MATCH_PRIZE';

        $totalPot = $entryFee * 2;
        $platformFee = round($totalPot * self::PLATFORM_FEE_RATE, 2);
        $netPrize = round($totalPot - $platformFee, 2);

        $eloResult = DB::transaction(function () use ($p1, $p2, $winnerId, $entryFee, $netPrize, $platformFee, $gameRef) {
            if ($winnerId !== null) {
                $winner = $winnerId === $p1->id ? $p1 : $p2;
                $wallet = $winner->getOrCreateWallet();
                $wallet->increment('balance', $netPrize);

                Transaction::create([
                    'wallet_id' => $wallet->id,
                    'type' => 'prize',
                    'amount' => $netPrize,
                    'platform_fee' => $platformFee,
                    'payment_reference' => $gameRef,
                ]);
            } else {
                foreach ([$p1, $p2] as $player) {
                    $wallet = $player->getOrCreateWallet();
                    $wallet->increment('balance', $entryFee);
                    Transaction::create([
                        'wallet_id' => $wallet->id,
                        'type' => 'prize',
                        'amount' => $entryFee,
                        'platform_fee' => 0,
                        'payment_reference' => 'MATCH_DRAW_REFUND',
                    ]);
                }
            }

            return $this->eloService->updateMatchRatings($p1, $p2, $winnerId);
        });

        return response()->json([
            'message' => 'Partida liquidada e rankings atualizados.',
            'winner_id' => $winnerId,
            'prize_awarded' => $winnerId !== null ? $netPrize : 0,
            'platform_fee_retained' => $winnerId !== null ? $platformFee : 0,
            'rank_updates' => $eloResult,
        ]);
    }
}