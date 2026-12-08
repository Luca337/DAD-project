<?php

namespace App\Services;

use App\Models\Game;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MatchSettlementService
{
    public function __construct(
        private EloService $eloService
    ) {}

    public function platformFeeRate(): float
    {
        return (float) SystemSetting::getValue('platform_fee_rate', 0.10);
    }

    /**
     * Atomically charges the entry fee from both players' wallets.
     */
    public function chargeMatchEntry(User $p1, User $p2, float $entryFee, ?Game $game = null): array
    {
        if ($p1->id === $p2->id) {
            throw ValidationException::withMessages([
                'player2_id' => ['Os dois jogadores têm de ser distintos.'],
            ]);
        }

        return DB::transaction(function () use ($p1, $p2, $entryFee, $game) {
            if ($game) {
                $lockedGame = Game::whereKey($game->id)->lockForUpdate()->firstOrFail();
                if ($lockedGame->entry_charged) {
                    throw ValidationException::withMessages([
                        'game_id' => ['A taxa de entrada desta partida já foi cobrada.'],
                    ]);
                }
            }

            // Lock wallets in deterministic order by user_id to prevent deadlocks
            $orderedIds = [$p1->id, $p2->id];
            sort($orderedIds);

            $wallets = [];
            foreach ($orderedIds as $uid) {
                $wallet = Wallet::firstOrCreate(['user_id' => $uid], ['balance' => 0]);
                $wallets[$uid] = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            }

            if ($wallets[$p1->id]->balance < $entryFee || $wallets[$p2->id]->balance < $entryFee) {
                throw ValidationException::withMessages([
                    'entry_fee' => ["Saldo insuficiente. Ambos os jogadores precisam de {$entryFee} moedas."],
                ]);
            }

            $gameRef = $game ? "GAME:{$game->id}" : 'MATCH_ENTRY';

            foreach ([$p1->id, $p2->id] as $uid) {
                $wallets[$uid]->decrement('balance', $entryFee);
                Transaction::create([
                    'wallet_id' => $wallets[$uid]->id,
                    'type' => 'game_fee',
                    'amount' => -$entryFee,
                    'platform_fee' => 0,
                    'payment_reference' => $gameRef,
                    'game_id' => $game?->id,
                ]);
            }

            if (isset($lockedGame)) {
                $lockedGame->update([
                    'entry_fee' => $entryFee,
                    'entry_charged' => true,
                ]);
            }

            return [
                'player1_balance' => (float) $wallets[$p1->id]->fresh()->balance,
                'player2_balance' => (float) $wallets[$p2->id]->fresh()->balance,
            ];
        });
    }

    /**
     * Atomically finishes a persisted Game (if provided), updates player stats,
     * settles competitive prizes (with 10% platform fee) or draw refunds, and updates ELO.
     */
    public function settleMatch(
        User $p1,
        User $p2,
        ?int $winnerId,
        float $entryFee,
        ?Game $game = null,
        ?string $endReason = null,
        ?array $boardState = null,
        ?array $movesHistory = null
    ): array {
        if ($winnerId !== null && !in_array($winnerId, [$p1->id, $p2->id], true)) {
            throw ValidationException::withMessages([
                'winner_id' => ['O vencedor tem de ser um dos dois jogadores da partida.'],
            ]);
        }

        $feeRate = $this->platformFeeRate();

        return DB::transaction(function () use ($p1, $p2, $winnerId, $entryFee, $game, $endReason, $boardState, $movesHistory, $feeRate) {
            $lockedGame = null;
            if ($game) {
                $lockedGame = Game::whereKey($game->id)->lockForUpdate()->firstOrFail();

                if ($lockedGame->is_settled) {
                    throw ValidationException::withMessages([
                        'game_id' => ['Esta partida já foi liquidada.'],
                    ]);
                }

                if ($lockedGame->status === 'cancelled') {
                    throw ValidationException::withMessages([
                        'game_id' => ['Não é possível finalizar uma partida cancelada.'],
                    ]);
                }
            }

            $mode = $lockedGame?->mode ?? 'competitive';
            $shouldSettleEconomy = $lockedGame ? ($mode === 'competitive' && $lockedGame->entry_charged) : ($entryFee > 0);
            $effectiveFee = $lockedGame ? (float) $lockedGame->entry_fee : $entryFee;

            $netPrize = 0.0;
            $platformFee = 0.0;

            if ($shouldSettleEconomy && $effectiveFee > 0) {
                $totalPot = $effectiveFee * 2;
                $gameRef = $lockedGame ? "GAME:{$lockedGame->id}" : 'MATCH_PRIZE';

                if ($winnerId !== null) {
                    $platformFee = round($totalPot * $feeRate, 2);
                    $netPrize = round($totalPot - $platformFee, 2);

                    $winnerWallet = Wallet::firstOrCreate(['user_id' => $winnerId], ['balance' => 0]);
                    $lockedWallet = Wallet::whereKey($winnerWallet->id)->lockForUpdate()->firstOrFail();
                    $lockedWallet->increment('balance', $netPrize);

                    Transaction::create([
                        'wallet_id' => $lockedWallet->id,
                        'type' => 'prize',
                        'amount' => $netPrize,
                        'platform_fee' => $platformFee,
                        'payment_reference' => $gameRef,
                        'game_id' => $lockedGame?->id,
                    ]);
                } else {
                    foreach ([$p1->id, $p2->id] as $uid) {
                        $wallet = Wallet::firstOrCreate(['user_id' => $uid], ['balance' => 0]);
                        $lockedWallet = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
                        $lockedWallet->increment('balance', $effectiveFee);

                        Transaction::create([
                            'wallet_id' => $lockedWallet->id,
                            'type' => 'refund',
                            'amount' => $effectiveFee,
                            'platform_fee' => 0,
                            'payment_reference' => $lockedGame ? "GAME:{$lockedGame->id}:DRAW_REFUND" : 'MATCH_DRAW_REFUND',
                            'game_id' => $lockedGame?->id,
                        ]);
                    }
                }
            }

            // Update user match statistics
            $this->recordPlayerStats($p1, $p2, $winnerId);

            // ELO applies exclusively to two-player ranked (competitive) and tournament matches
            $eloResult = null;
            if (in_array($mode, ['competitive', 'tournament'], true)) {
                $eloResult = $this->eloService->updateMatchRatings($p1->fresh(), $p2->fresh(), $winnerId);
            }

            if ($lockedGame) {
                $resolvedReason = $endReason ?? ($winnerId !== null ? 'victory' : 'draw');
                $lockedGame->update([
                    'status' => 'finished',
                    'winner_id' => $winnerId,
                    'end_reason' => $resolvedReason,
                    'is_settled' => true,
                    'board_state' => $boardState ?? $lockedGame->board_state,
                    'moves_history' => $movesHistory ?? $lockedGame->moves_history,
                    'finished_at' => $lockedGame->finished_at ?? now(),
                ]);
            }

            return [
                'prize_awarded' => $netPrize,
                'platform_fee_retained' => $platformFee,
                'rank_updates' => $eloResult,
                'game' => $lockedGame?->fresh(),
            ];
        });
    }

    public function recordBotOrSingleStats(User $player, ?int $winnerId): void
    {
        $player->increment('games_played');
        if ($winnerId === $player->id) {
            $player->increment('wins');
        } elseif ($winnerId === null) {
            $player->increment('draws');
        } else {
            $player->increment('losses');
        }
    }

    private function recordPlayerStats(User $p1, User $p2, ?int $winnerId): void
    {
        $p1->increment('games_played');
        $p2->increment('games_played');

        if ($winnerId === null) {
            $p1->increment('draws');
            $p2->increment('draws');
        } elseif ($winnerId === $p1->id) {
            $p1->increment('wins');
            $p2->increment('losses');
        } else {
            $p2->increment('wins');
            $p1->increment('losses');
        }
    }
}
