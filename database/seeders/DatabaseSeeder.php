<?php

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\Game;
use App\Models\SystemSetting;
use App\Models\Tournament;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 0. Configurações padrão do sistema
        foreach (SystemSetting::DEFAULTS as $key => $meta) {
            SystemSetting::firstOrCreate(
                ['key' => $key],
                [
                    'value' => $meta['value'],
                    'type' => $meta['type'],
                    'description' => $meta['description'],
                ]
            );
        }

        // Evita duplicação caso o seeder já tenha sido executado
        if (User::where('email', 'admin@checkers.pt')->exists()) {
            return;
        }

        // 1. Administradores
        $admin = User::create([
            'name' => 'Administrador ESTG',
            'email' => 'admin@checkers.pt',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_blocked' => false,
            'rank' => 1200,
        ]);
        $admin->getOrCreateWallet();

        $moderator = User::create([
            'name' => 'Moderador Plataforma',
            'email' => 'mod@checkers.pt',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_blocked' => false,
            'rank' => 1200,
        ]);
        $moderator->getOrCreateWallet();

        // 2. Criar 20 Jogadores Realistas com Saldo consistente e Transações
        $methods = [
            ['type' => 'MB', 'ref' => '45634-123456789'],
            ['type' => 'MBWAY', 'ref' => '912345678'],
            ['type' => 'IBAN', 'ref' => 'PT50123456781234567812349'],
            ['type' => 'PAYPAL', 'ref' => 'jogador@paypal.pt'],
            ['type' => 'VISA', 'ref' => '4111111111111111'],
        ];

        $players = [];
        $wallets = [];

        for ($i = 1; $i <= 20; $i++) {
            $isBlocked = $i >= 19;
            $player = User::create([
                'name' => "Jogador {$i}",
                'email' => "player{$i}@checkers.pt",
                'password' => Hash::make('password'),
                'role' => 'player',
                'is_blocked' => $isBlocked,
                'blocked_at' => $isBlocked ? now()->subDays(1) : null,
                'rank' => 950 + ($i * 25),
            ]);

            $wallet = $player->getOrCreateWallet();
            $method = $methods[$i % count($methods)];

            // Depósito inicial realista: (20 + i*2)€ => 10% taxa retida
            $euros = 20 + ($i * 2);
            $grossCoins = $euros * 10;
            $feeCoins = round($grossCoins * 0.10, 2);
            $netCoins = round($grossCoins - $feeCoins, 2);

            Transaction::create([
                'wallet_id' => $wallet->id,
                'type' => 'deposit',
                'amount' => $netCoins,
                'platform_fee' => $feeCoins,
                'payment_reference' => "{$method['type']}:{$method['ref']}",
            ]);
            $wallet->increment('balance', $netCoins);

            // Levantamento realista para alguns jogadores (ex: 5€ líquidos via gateway => 55.56 moedas brutas)
            if ($i <= 5) {
                $withdrawNet = 50.0;
                $withdrawGross = round($withdrawNet / 0.90, 2);
                $withdrawFee = round($withdrawGross - $withdrawNet, 2);

                Transaction::create([
                    'wallet_id' => $wallet->id,
                    'type' => 'withdraw',
                    'amount' => -$withdrawGross,
                    'platform_fee' => $withdrawFee,
                    'payment_reference' => "{$method['type']}:{$method['ref']}",
                ]);
                $wallet->decrement('balance', $withdrawGross);
            }

            $players[] = $player;
            $wallets[] = $wallet;
        }

        // 3. Partidas Realistas em vários modos, estados e motivos de término
        $sampleMoves = [
            ['from' => ['row' => 5, 'col' => 0], 'to' => ['row' => 4, 'col' => 1]],
            ['from' => ['row' => 2, 'col' => 3], 'to' => ['row' => 3, 'col' => 2]],
            ['from' => ['row' => 4, 'col' => 1], 'to' => ['row' => 2, 'col' => 3], 'captured' => [['row' => 3, 'col' => 2]]],
        ];

        // Partidas competitivas concluídas (com game_fee e prize/refund consistentes)
        $competitiveOutcomes = [
            ['w' => 0, 'b' => 1, 'winner' => 0, 'reason' => 'capture_all'],
            ['w' => 2, 'b' => 3, 'winner' => 3, 'reason' => 'blocked'],
            ['w' => 4, 'b' => 5, 'winner' => null, 'reason' => 'twelve_move_rule'],
            ['w' => 6, 'b' => 7, 'winner' => null, 'reason' => 'twenty_move_rule'],
            ['w' => 8, 'b' => 9, 'winner' => 8, 'reason' => 'resignation'],
        ];

        foreach ($competitiveOutcomes as $idx => $outcome) {
            $pWhite = $players[$outcome['w']];
            $pBlack = $players[$outcome['b']];
            $winnerPlayer = $outcome['winner'] !== null ? $players[$outcome['winner']] : null;

            $game = Game::create([
                'player_white_id' => $pWhite->id,
                'player_black_id' => $pBlack->id,
                'mode' => 'competitive',
                'status' => 'finished',
                'is_public' => true,
                'entry_fee' => 10,
                'entry_charged' => true,
                'is_settled' => true,
                'winner_id' => $winnerPlayer?->id,
                'end_reason' => $outcome['reason'],
                'board_state' => Game::initialBoardState(),
                'moves_history' => $sampleMoves,
                'started_at' => now()->subDays(3)->addHours($idx),
                'finished_at' => now()->subDays(3)->addHours($idx)->addMinutes(18),
            ]);

            foreach ([$outcome['w'], $outcome['b']] as $pIdx) {
                $wallets[$pIdx]->decrement('balance', 10);
                Transaction::create([
                    'wallet_id' => $wallets[$pIdx]->id,
                    'type' => 'game_fee',
                    'amount' => -10,
                    'platform_fee' => 0,
                    'payment_reference' => "GAME:{$game->id}",
                    'game_id' => $game->id,
                ]);
                $players[$pIdx]->increment('games_played');
            }

            if ($winnerPlayer !== null) {
                $winnerIdx = $outcome['winner'];
                $loserIdx = $winnerIdx === $outcome['w'] ? $outcome['b'] : $outcome['w'];
                $wallets[$winnerIdx]->increment('balance', 18);
                Transaction::create([
                    'wallet_id' => $wallets[$winnerIdx]->id,
                    'type' => 'prize',
                    'amount' => 18,
                    'platform_fee' => 2,
                    'payment_reference' => "GAME:{$game->id}",
                    'game_id' => $game->id,
                ]);
                $players[$winnerIdx]->increment('wins');
                $players[$loserIdx]->increment('losses');
            } else {
                foreach ([$outcome['w'], $outcome['b']] as $pIdx) {
                    $wallets[$pIdx]->increment('balance', 10);
                    Transaction::create([
                        'wallet_id' => $wallets[$pIdx]->id,
                        'type' => 'refund',
                        'amount' => 10,
                        'platform_fee' => 0,
                        'payment_reference' => "GAME:{$game->id}:DRAW_REFUND",
                        'game_id' => $game->id,
                    ]);
                    $players[$pIdx]->increment('draws');
                }
            }
        }

        // Partida em curso (para espectador em tempo real)
        Game::create([
            'player_white_id' => $players[10]->id,
            'player_black_id' => $players[11]->id,
            'mode' => 'competitive',
            'status' => 'playing',
            'is_public' => true,
            'entry_fee' => 10,
            'entry_charged' => true,
            'is_settled' => false,
            'board_state' => Game::initialBoardState(),
            'moves_history' => $sampleMoves,
            'started_at' => now()->subMinutes(8),
        ]);
        foreach ([10, 11] as $pIdx) {
            $wallets[$pIdx]->decrement('balance', 10);
            Transaction::create([
                'wallet_id' => $wallets[$pIdx]->id,
                'type' => 'game_fee',
                'amount' => -10,
                'platform_fee' => 0,
                'payment_reference' => 'GAME:LIVE',
            ]);
        }

        // Partida casual pendente (sala aberta)
        Game::create([
            'player_white_id' => $players[12]->id,
            'mode' => 'casual',
            'status' => 'pending',
            'is_public' => true,
            'board_state' => Game::initialBoardState(),
            'moves_history' => [],
        ]);

        // Partida contra Bot concluída + cancelada
        Game::create([
            'player_white_id' => $players[13]->id,
            'mode' => 'bot',
            'status' => 'finished',
            'is_public' => false,
            'is_settled' => true,
            'winner_id' => $players[13]->id,
            'end_reason' => 'capture_all',
            'board_state' => Game::initialBoardState(),
            'moves_history' => $sampleMoves,
            'started_at' => now()->subDay(),
            'finished_at' => now()->subDay()->addMinutes(12),
        ]);
        $players[13]->increment('games_played');
        $players[13]->increment('wins');

        Game::create([
            'player_white_id' => $players[14]->id,
            'mode' => 'casual',
            'status' => 'cancelled',
            'is_public' => true,
            'end_reason' => 'cancelled',
            'board_state' => Game::initialBoardState(),
            'moves_history' => [],
            'finished_at' => now()->subHours(5),
        ]);

        // 4. Torneio Aberto (pronto para inscrições no frontend)
        $openTournament = Tournament::create([
            'name' => 'Taça Aberta de Damas ESTG',
            'entry_fee' => 20,
            'max_players' => 8,
            'prize_pool' => 40,
            'status' => 'open',
            'starts_at' => now()->addHours(3),
        ]);
        $openTournament->participants()->attach([$players[0]->id, $players[1]->id], ['status' => 'registered']);
        foreach ([0, 1] as $pIdx) {
            $wallets[$pIdx]->decrement('balance', 20);
            Transaction::create([
                'wallet_id' => $wallets[$pIdx]->id,
                'type' => 'tournament_fee',
                'amount' => -20,
                'platform_fee' => 0,
                'payment_reference' => "TOURNAMENT:{$openTournament->id}",
                'tournament_id' => $openTournament->id,
            ]);
        }

        // 5. Torneio Concluído (com taxas de entrada, jogos persistidos e prémios distribuídos)
        $completedTournament = Tournament::create([
            'name' => 'Open Inaugural Politécnico',
            'entry_fee' => 25,
            'max_players' => 4,
            'prize_pool' => 100,
            'status' => 'completed',
            'winner_id' => $players[2]->id,
            'starts_at' => now()->subDays(2),
        ]);
        $completedTournament->participants()->attach([
            $players[2]->id => ['seed' => 1, 'status' => 'winner'],
            $players[3]->id => ['seed' => 2, 'status' => 'eliminated'],
            $players[4]->id => ['seed' => 3, 'status' => 'eliminated'],
            $players[5]->id => ['seed' => 4, 'status' => 'eliminated'],
        ]);

        foreach ([2, 3, 4, 5] as $pIdx) {
            $wallets[$pIdx]->decrement('balance', 25);
            Transaction::create([
                'wallet_id' => $wallets[$pIdx]->id,
                'type' => 'tournament_fee',
                'amount' => -25,
                'platform_fee' => 0,
                'payment_reference' => "TOURNAMENT:{$completedTournament->id}",
                'tournament_id' => $completedTournament->id,
            ]);
        }

        $tGame1 = Game::create([
            'player_white_id' => $players[2]->id,
            'player_black_id' => $players[5]->id,
            'mode' => 'tournament',
            'status' => 'finished',
            'is_public' => true,
            'is_settled' => true,
            'winner_id' => $players[2]->id,
            'end_reason' => 'capture_all',
            'tournament_id' => $completedTournament->id,
            'board_state' => Game::initialBoardState(),
            'moves_history' => $sampleMoves,
            'started_at' => now()->subDays(2),
            'finished_at' => now()->subDays(2)->addMinutes(20),
        ]);
        $tGame2 = Game::create([
            'player_white_id' => $players[3]->id,
            'player_black_id' => $players[4]->id,
            'mode' => 'tournament',
            'status' => 'finished',
            'is_public' => true,
            'is_settled' => true,
            'winner_id' => $players[3]->id,
            'end_reason' => 'victory',
            'tournament_id' => $completedTournament->id,
            'board_state' => Game::initialBoardState(),
            'moves_history' => $sampleMoves,
            'started_at' => now()->subDays(2),
            'finished_at' => now()->subDays(2)->addMinutes(25),
        ]);
        $tFinal = Game::create([
            'player_white_id' => $players[2]->id,
            'player_black_id' => $players[3]->id,
            'mode' => 'tournament',
            'status' => 'finished',
            'is_public' => true,
            'is_settled' => true,
            'winner_id' => $players[2]->id,
            'end_reason' => 'capture_all',
            'tournament_id' => $completedTournament->id,
            'board_state' => Game::initialBoardState(),
            'moves_history' => $sampleMoves,
            'started_at' => now()->subDays(2)->addMinutes(35),
            'finished_at' => now()->subDays(2)->addMinutes(55),
        ]);

        $completedTournament->update([
            'bracket_data' => [
                'round_1' => [
                    ['player1_id' => $players[2]->id, 'player2_id' => $players[5]->id, 'winner_id' => $players[2]->id, 'game_id' => $tGame1->id],
                    ['player1_id' => $players[3]->id, 'player2_id' => $players[4]->id, 'winner_id' => $players[3]->id, 'game_id' => $tGame2->id],
                ],
                'round_2' => [
                    ['player1_id' => $players[2]->id, 'player2_id' => $players[3]->id, 'winner_id' => $players[2]->id, 'game_id' => $tFinal->id],
                ],
            ],
        ]);

        // Prémios do torneio (100 total -> 10 taxa -> 90 líquidos -> 67.50 1º + 22.50 2º)
        $wallets[2]->increment('balance', 67.50);
        Transaction::create([
            'wallet_id' => $wallets[2]->id,
            'type' => 'prize',
            'amount' => 67.50,
            'platform_fee' => 10.00,
            'payment_reference' => "TOURNAMENT:{$completedTournament->id}:1ST",
            'tournament_id' => $completedTournament->id,
        ]);
        $wallets[3]->increment('balance', 22.50);
        Transaction::create([
            'wallet_id' => $wallets[3]->id,
            'type' => 'prize',
            'amount' => 22.50,
            'platform_fee' => 0,
            'payment_reference' => "TOURNAMENT:{$completedTournament->id}:2ND",
            'tournament_id' => $completedTournament->id,
        ]);

        // 6. Registos de Auditoria Administrativa
        AuditLog::record($admin->id, 'tournament.created', Tournament::class, $openTournament->id, ['name' => $openTournament->name]);
        AuditLog::record($admin->id, 'admin.user_blocked', User::class, $players[18]->id, ['reason' => 'Comportamento impróprio no chat']);
        AuditLog::record($moderator->id, 'admin.user_blocked', User::class, $players[19]->id, ['reason' => 'Abandono recorrente de partidas']);
    }
}
