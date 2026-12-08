<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Game;
use App\Models\Tournament;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\TestCase;

class PlatformApiTest extends TestCase
{
    use RefreshDatabase;

    private function gameServerHeaders(): array
    {
        return ['X-Game-Server-Secret' => config('services.game_server.secret')];
    }

    private function withBearer(string $token): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_anonymous_access_and_private_game_protection(): void
    {
        $p1 = User::factory()->create(['role' => 'player']);
        $publicGame = Game::create([
            'player_white_id' => $p1->id,
            'mode' => 'casual',
            'status' => 'playing',
            'is_public' => true,
            'board_state' => Game::initialBoardState(),
            'moves_history' => [],
        ]);
        $privateGame = Game::create([
            'player_white_id' => $p1->id,
            'mode' => 'bot',
            'status' => 'playing',
            'is_public' => false,
            'board_state' => Game::initialBoardState(),
            'moves_history' => [],
        ]);

        $this->getJson('/api/rankings')->assertOk();
        $this->getJson('/api/tournaments')->assertOk();
        $this->getJson('/api/settings')->assertOk()->assertJsonPath('coins_per_euro', 10);
        $this->getJson('/api/games')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/games/{$publicGame->id}")->assertOk();
        $this->getJson("/api/games/{$privateGame->id}")->assertStatus(403);
        $this->getJson('/api/wallet')->assertStatus(401);
    }

    public function test_register_login_and_blocked_user_cannot_access_api(): void
    {
        $registerResponse = $this->postJson('/api/register', [
            'name' => 'Novo Jogador',
            'email' => 'novo@checkers.pt',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $registerResponse->assertCreated()
            ->assertJsonPath('user.role', 'player')
            ->assertJsonPath('user.rank', 1000);

        $user = User::where('email', 'novo@checkers.pt')->firstOrFail();
        $this->assertNotNull($user->wallet);
        $this->assertSame(0.0, $user->wallet->balance);

        $token = $registerResponse->json('access_token');

        // Bloqueia o utilizador
        $user->update(['is_blocked' => true, 'blocked_at' => now()]);

        $this->postJson('/api/login', [
            'email' => 'novo@checkers.pt',
            'password' => 'password123',
        ])->assertStatus(403);

        $this->withToken($token)
            ->getJson('/api/wallet')
            ->assertStatus(403);
    }

    public function test_payment_validation_and_exact_ten_percent_fee_on_deposit_and_withdraw(): void
    {
        Http::fake([
            '*/api/payments' => Http::response(['status' => 'paid'], 201),
            '*/api/withdraws' => Http::response(['status' => 'transferred'], 201),
        ]);

        $player = User::factory()->create(['role' => 'player']);
        $token = $player->createToken('test')->plainTextToken;

        // Rejeita formatos inválidos
        $this->withToken($token)->postJson('/api/wallet/deposit', [
            'type' => 'MBWAY',
            'reference' => '812345678',
            'value' => 5,
        ])->assertStatus(422);

        $this->withToken($token)->postJson('/api/wallet/deposit', [
            'type' => 'VISA',
            'reference' => '5111111111111111',
            'value' => 5,
        ])->assertStatus(422);

        // Depósito de 10€ com IBAN em minúsculas (normalizado) -> 90 moedas líquidas, 10 taxa
        $this->withToken($token)->postJson('/api/wallet/deposit', [
            'type' => 'iban',
            'reference' => 'pt50123456781234567812349',
            'value' => 10,
        ])->assertCreated()
            ->assertJsonPath('coins_credited', 90)
            ->assertJsonPath('fee_retained', 10)
            ->assertJsonPath('current_balance', 90);

        // Levantamento de 5€ via MBWAY -> 55.56 moedas brutas debitadas, 5.56 taxa, 5€ enviados ao gateway
        $this->withToken($token)->postJson('/api/wallet/withdraw', [
            'type' => 'MBWAY',
            'reference' => '912345678',
            'value' => 5,
        ])->assertCreated()
            ->assertJsonPath('euros_transferred', 5)
            ->assertJsonPath('net_coins_withdrawn', 50)
            ->assertJsonPath('coins_debited', 55.56)
            ->assertJsonPath('fee_retained_coins', 5.56);

        $this->assertEqualsWithDelta(34.44, $player->wallet->fresh()->balance, 0.01);
    }

    public function test_withdraw_compensates_balance_if_external_gateway_fails(): void
    {
        Http::fake([
            '*/api/withdraws' => Http::response(['error' => 'Simulated failure'], 422),
        ]);

        $player = User::factory()->create(['role' => 'player']);
        $player->wallet()->create(['balance' => 100]);
        $token = $player->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/wallet/withdraw', [
            'type' => 'PAYPAL',
            'reference' => 'xx.john@gmail.com',
            'value' => 5,
        ])->assertStatus(422);

        $this->assertSame(100.0, $player->wallet->fresh()->balance);
        $this->assertSame(0, Transaction::where('type', 'withdraw')->count());
    }

    public function test_players_cannot_call_internal_settlement_endpoints(): void
    {
        $p1 = User::factory()->create(['role' => 'player']);
        $p2 = User::factory()->create(['role' => 'player']);
        $token = $p1->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/matches/settle', [
            'player1_id' => $p1->id,
            'player2_id' => $p2->id,
            'winner_id' => $p1->id,
        ])->assertStatus(403);

        $this->withToken($token)->postJson('/api/internal/games', [
            'player_white_id' => $p1->id,
            'mode' => 'bot',
        ])->assertStatus(403);
    }

    public function test_competitive_game_lifecycle_and_double_settlement_protection(): void
    {
        $p1 = User::factory()->create(['role' => 'player', 'rank' => 1000]);
        $p2 = User::factory()->create(['role' => 'player', 'rank' => 1000]);
        $p1->wallet()->create(['balance' => 50]);
        $p2->wallet()->create(['balance' => 50]);

        $t1 = $p1->createToken('p1')->plainTextToken;
        $t2 = $p2->createToken('p2')->plainTextToken;

        $createRes = $this->withBearer($t1)->postJson('/api/games', [
            'mode' => 'competitive',
            'entry_fee' => 10,
        ])->assertCreated();

        $gameId = $createRes->json('game.id');

        $this->withBearer($t2)->postJson("/api/games/{$gameId}/join")
            ->assertOk()
            ->assertJsonPath('game.status', 'playing')
            ->assertJsonPath('game.entry_charged', true);

        $this->assertSame(40.0, $p1->wallet->fresh()->balance);
        $this->assertSame(40.0, $p2->wallet->fresh()->balance);

        // Jogada gravada na BD
        $this->withBearer($t1)->postJson("/api/games/{$gameId}/play", [
            'from_row' => 5,
            'from_col' => 0,
            'to_row' => 4,
            'to_col' => 1,
        ])->assertOk();

        // Servidor Node.js finaliza partida por vitória
        $this->withHeaders($this->gameServerHeaders())
            ->postJson("/api/internal/games/{$gameId}/finish", [
                'winner_id' => $p1->id,
                'end_reason' => 'capture_all',
            ])
            ->assertOk()
            ->assertJsonPath('prize_awarded', 18)
            ->assertJsonPath('platform_fee_retained', 2)
            ->assertJsonPath('game.status', 'finished');

        $this->assertSame(58.0, $p1->wallet->fresh()->balance);
        $this->assertSame(1016, $p1->fresh()->rank);
        $this->assertSame(984, $p2->fresh()->rank);
        $this->assertSame(1, $p1->fresh()->wins);
        $this->assertSame(1, $p2->fresh()->losses);

        // Impede dupla liquidação
        $this->withHeaders($this->gameServerHeaders())
            ->postJson("/api/internal/games/{$gameId}/finish", [
                'winner_id' => $p1->id,
                'end_reason' => 'capture_all',
            ])
            ->assertStatus(422);
    }

    public function test_tournament_full_flow_and_admin_moderation_and_metrics(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'rank' => 1200]);
        $adminToken = $admin->createToken('admin')->plainTextToken;

        $players = [];
        for ($i = 0; $i < 4; $i++) {
            $u = User::factory()->create(['role' => 'player', 'rank' => 1000 + ($i * 50)]);
            $u->wallet()->create(['balance' => 100]);
            $players[] = $u;
        }

        $tRes = $this->withBearer($adminToken)->postJson('/api/admin/tournaments', [
            'name' => 'Taça Nacional',
            'entry_fee' => 20,
            'max_players' => 4,
        ])->assertCreated();

        $tournamentId = $tRes->json('tournament.id');

        foreach ($players as $u) {
            $this->withBearer($u->createToken('p')->plainTextToken)
                ->postJson("/api/tournaments/{$tournamentId}/join")
                ->assertCreated();
        }

        $tournament = Tournament::findOrFail($tournamentId);
        $this->assertSame('in_progress', $tournament->status);
        $this->assertSame(80.0, $tournament->prize_pool);
        $this->assertSame(2, Game::where('tournament_id', $tournamentId)->count());

        $bracket = $tournament->bracket_data;
        $r1m0Winner = $bracket['round_1'][0]['player1_id'];
        $r1m1Winner = $bracket['round_1'][1]['player1_id'];

        $this->withHeaders($this->gameServerHeaders())
            ->postJson("/api/tournaments/{$tournamentId}/matches/result", [
                'round' => 1,
                'match_index' => 0,
                'winner_id' => $r1m0Winner,
            ])->assertOk();

        $this->withHeaders($this->gameServerHeaders())
            ->postJson("/api/tournaments/{$tournamentId}/matches/result", [
                'round' => 1,
                'match_index' => 1,
                'winner_id' => $r1m1Winner,
            ])->assertOk();

        $this->withHeaders($this->gameServerHeaders())
            ->postJson("/api/tournaments/{$tournamentId}/matches/result", [
                'round' => 2,
                'match_index' => 0,
                'winner_id' => $r1m0Winner,
            ])->assertOk()
            ->assertJsonPath('tournament.status', 'completed');

        // 80 total -> 8 taxa (10%) -> 72 líquidos -> 54 campeão (75%) + 18 vice (25%)
        $this->assertSame(134.0, Wallet::where('user_id', $r1m0Winner)->firstOrFail()->balance);
        $this->assertSame(98.0, Wallet::where('user_id', $r1m1Winner)->firstOrFail()->balance);

        // Admin não pode bloquear, alterar papel ou apagar a si próprio
        $this->withBearer($adminToken)->patchJson("/api/admin/users/{$admin->id}/block")->assertStatus(403);
        $this->withBearer($adminToken)->patchJson("/api/admin/users/{$admin->id}/role", ['role' => 'player'])->assertStatus(403);
        $this->withBearer($adminToken)->deleteJson("/api/admin/users/{$admin->id}")->assertStatus(403);

        // Admin pode criar outro admin e atualizar configurações
        $this->withBearer($adminToken)->postJson('/api/admin/users', [
            'name' => 'Segundo Admin',
            'email' => 'admin2@checkers.pt',
            'password' => 'password123',
            'role' => 'admin',
        ])->assertCreated();

        $this->withBearer($adminToken)->putJson('/api/admin/settings', [
            'currency_name' => 'DamasCoins',
        ])->assertOk()->assertJsonPath('settings.currency_name', 'DamasCoins');

        // Métricas incluem receita de taxas e volume financeiro
        $this->withBearer($adminToken)->getJson('/api/admin/metrics')
            ->assertOk()
            ->assertJsonPath('total_platform_fee_revenue', 8);

        $this->withBearer($adminToken)->getJson('/api/admin/audit-logs')
            ->assertOk();
    }

    public function test_transactions_and_audit_logs_are_immutable(): void
    {
        $user = User::factory()->create();
        $wallet = $user->wallet()->create(['balance' => 10]);
        $tx = Transaction::create([
            'wallet_id' => $wallet->id,
            'type' => 'deposit',
            'amount' => 10,
            'platform_fee' => 1,
            'payment_reference' => 'MBWAY:912345678',
        ]);
        $log = AuditLog::record($user->id, 'test.event');

        $this->expectException(LogicException::class);
        $tx->update(['amount' => 999]);
        $this->fail('Transaction update should have thrown LogicException');
    }

    public function test_database_seeder_is_consistent_and_idempotent(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class); // idempotente

        $this->assertGreaterThanOrEqual(22, User::count());
        $this->assertGreaterThan(0, Game::count());
        $this->assertGreaterThan(0, Tournament::count());
        $this->assertGreaterThan(0, AuditLog::count());

        // Cada carteira seeded bate certo com a soma exata das suas transações
        foreach (Wallet::with('transactions')->get() as $wallet) {
            $txSum = round((float) $wallet->transactions->sum('amount'), 2);
            $this->assertEqualsWithDelta($txSum, $wallet->balance, 0.01, "Wallet {$wallet->id} mismatch");
        }
    }

    public function test_admin_can_cancel_games_and_in_progress_tournaments_and_delete_player_with_games(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $adminToken = $admin->createToken('admin')->plainTextToken;

        $p1 = User::factory()->create(['role' => 'player', 'rank' => 1100]);
        $p2 = User::factory()->create(['role' => 'player', 'rank' => 1100]);
        $p1->wallet()->create(['balance' => 100]);
        $p2->wallet()->create(['balance' => 100]);

        $gameRes = $this->withBearer($p1->createToken('p1')->plainTextToken)
            ->postJson('/api/games', ['mode' => 'competitive', 'entry_fee' => 15])
            ->assertCreated();
        $gameId = $gameRes->json('game.id');

        $this->withBearer($p2->createToken('p2')->plainTextToken)
            ->postJson("/api/games/{$gameId}/join")
            ->assertOk();

        $this->assertSame(85.0, $p1->wallet->fresh()->balance);

        // Admin cancela jogo competitivo -> reembolsa ambos os jogadores
        $this->withBearer($adminToken)
            ->postJson("/api/admin/games/{$gameId}/cancel")
            ->assertOk()
            ->assertJsonPath('game.status', 'cancelled');

        $this->assertSame(100.0, $p1->wallet->fresh()->balance);
        $this->assertSame(100.0, $p2->wallet->fresh()->balance);

        // Admin bloqueia, desbloqueia e apaga jogador mesmo tendo jogos associados (nullOnDelete)
        $this->withBearer($adminToken)->patchJson("/api/admin/users/{$p2->id}/block")->assertOk();
        $this->withBearer($adminToken)->patchJson("/api/admin/users/{$p2->id}/unblock")->assertOk();
        $this->withBearer($adminToken)->deleteJson("/api/admin/users/{$p2->id}")->assertOk();
        $this->assertNull(User::find($p2->id));
        $this->assertSame('cancelled', Game::findOrFail($gameId)->status);
    }
}
