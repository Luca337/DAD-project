<?php

namespace Database\Seeders;

use App\Models\Tournament;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Administrador Principal
        $admin = User::firstOrCreate(
            ['email' => 'admin@checkers.pt'],
            [
                'name' => 'Administrador ESTG',
                'password' => Hash::make('password'),
                'role' => 'admin',
                'rank' => 1200,
            ]
        );
        $admin->getOrCreateWallet();

        // 2. Criar 20 Jogadores Realistas com Saldo, Rank e Transações
        $methods = [
            ['type' => 'MB', 'ref' => '45634-123456789'],
            ['type' => 'MBWAY', 'ref' => '912345678'],
            ['type' => 'IBAN', 'ref' => 'PT50123456781234567812349'],
            ['type' => 'PAYPAL', 'ref' => 'jogador@paypal.pt'],
            ['type' => 'VISA', 'ref' => '4111111111111111'],
        ];

        $players = [];
        for ($i = 1; $i <= 20; $i++) {
            $player = User::firstOrCreate(
                ['email' => "player{$i}@checkers.pt"],
                [
                    'name' => "Jogador {$i}",
                    'password' => Hash::make('password'),
                    'role' => 'player',
                    'rank' => rand(950, 1550),
                ]
            );

            $wallet = $player->getOrCreateWallet();
            $method = $methods[$i % count($methods)];

            // Depósito inicial realista (20€ -> 180 moedas líquidas + 20 taxa)
            $wallet->update(['balance' => 180 + ($i * 10)]);

            Transaction::create([
                'wallet_id' => $wallet->id,
                'type' => 'deposit',
                'amount' => 180,
                'platform_fee' => 20,
                'payment_reference' => "{$method['type']}:{$method['ref']}",
            ]);

            if ($i % 3 === 0) {
                Transaction::create([
                    'wallet_id' => $wallet->id,
                    'type' => 'prize',
                    'amount' => 18,
                    'platform_fee' => 2,
                    'payment_reference' => 'MATCH_PRIZE',
                ]);
            }

            $players[] = $player;
        }

        // 3. Torneio Aberto (pronto para inscrições no frontend)
        $openTournament = Tournament::create([
            'name' => 'Taça Aberta de Damas ESTG',
            'entry_fee' => 20,
            'max_players' => 8,
            'prize_pool' => 40,
            'status' => 'open',
            'starts_at' => now()->addHours(3),
        ]);
        $openTournament->participants()->attach([$players[0]->id, $players[1]->id], ['status' => 'registered']);

        // 4. Torneio Concluído (histórico realista)
        $completedTournament = Tournament::create([
            'name' => 'Open Inaugural Politécnico',
            'entry_fee' => 25,
            'max_players' => 4,
            'prize_pool' => 100,
            'status' => 'completed',
            'winner_id' => $players[2]->id,
            'bracket_data' => [
                'round_1' => [
                    ['player1_id' => $players[2]->id, 'player2_id' => $players[5]->id, 'winner_id' => $players[2]->id],
                    ['player1_id' => $players[3]->id, 'player2_id' => $players[4]->id, 'winner_id' => $players[3]->id],
                ],
                'round_2' => [
                    ['player1_id' => $players[2]->id, 'player2_id' => $players[3]->id, 'winner_id' => $players[2]->id],
                ],
            ],
            'starts_at' => now()->subDays(2),
        ]);
        $completedTournament->participants()->attach([
            $players[2]->id => ['seed' => 1, 'status' => 'winner'],
            $players[3]->id => ['seed' => 2, 'status' => 'eliminated'],
            $players[4]->id => ['seed' => 3, 'status' => 'eliminated'],
            $players[5]->id => ['seed' => 4, 'status' => 'eliminated'],
        ]);
    }
}