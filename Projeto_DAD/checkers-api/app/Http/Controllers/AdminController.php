<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Game;
use App\Models\SystemSetting;
use App\Models\Tournament;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    public function listUsers(Request $request): JsonResponse
    {
        $query = User::query()->with('wallet:id,user_id,balance');

        if ($request->filled('role')) {
            $query->where('role', $request->string('role'));
        }

        if ($request->has('is_blocked') && $request->input('is_blocked') !== '') {
            $isBlocked = filter_var($request->input('is_blocked'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isBlocked !== null) {
                $query->where('is_blocked', $isBlocked);
            }
        }

        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->input('search')) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                    ->orWhere('email', 'like', $term);
            });
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));

        return response()->json($query->orderBy('id')->paginate($perPage));
    }

    public function createUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', 'string', Rule::in(['player', 'admin'])],
            'rank' => ['sometimes', 'integer', 'min:0'],
        ]);

        $user = DB::transaction(function () use ($validated) {
            $newUser = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'role' => $validated['role'],
                'is_blocked' => false,
                'rank' => $validated['rank'] ?? ($validated['role'] === 'admin' ? 1200 : 1000),
            ]);

            $newUser->wallet()->create(['balance' => 0]);

            return $newUser;
        });

        AuditLog::record(
            $request->user()->id,
            'admin.user_created',
            User::class,
            $user->id,
            ['email' => $user->email, 'role' => $user->role],
            $request
        );

        return response()->json([
            'message' => 'Utilizador criado com sucesso.',
            'user' => $user->load('wallet'),
        ], 201);
    }

    public function showUser(int $id): JsonResponse
    {
        $user = User::with('wallet')->find($id);

        if (!$user) {
            return response()->json(['message' => 'Utilizador não encontrado'], 404);
        }

        return response()->json($user);
    }

    public function blockUser(Request $request, int $id): JsonResponse
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json(['message' => 'Utilizador não encontrado'], 404);
        }

        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'Não podes bloquear a tua própria conta.'], 403);
        }

        if ($user->isAdmin()) {
            return response()->json(['message' => 'Não é possível bloquear contas de administrador.'], 403);
        }

        $user->update([
            'is_blocked' => true,
            'blocked_at' => now(),
        ]);
        $user->tokens()->delete();

        AuditLog::record(
            $request->user()->id,
            'admin.user_blocked',
            User::class,
            $user->id,
            ['reason' => $request->input('reason')],
            $request
        );

        return response()->json([
            'message' => 'Utilizador bloqueado com sucesso.',
            'user' => $user->fresh(),
        ]);
    }

    public function unblockUser(Request $request, int $id): JsonResponse
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json(['message' => 'Utilizador não encontrado'], 404);
        }

        $user->update([
            'is_blocked' => false,
            'blocked_at' => null,
        ]);

        AuditLog::record(
            $request->user()->id,
            'admin.user_unblocked',
            User::class,
            $user->id,
            [],
            $request
        );

        return response()->json([
            'message' => 'Utilizador desbloqueado com sucesso.',
            'user' => $user->fresh(),
        ]);
    }

    public function updateUserRole(Request $request, int $id): JsonResponse
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json(['message' => 'Utilizador não encontrado'], 404);
        }

        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'Não podes alterar o teu próprio papel.'], 403);
        }

        $validated = $request->validate([
            'role' => ['required', 'string', Rule::in(['player', 'admin'])],
        ]);

        $previousRole = $user->role;
        $user->update(['role' => $validated['role']]);

        AuditLog::record(
            $request->user()->id,
            'admin.user_role_updated',
            User::class,
            $user->id,
            ['from' => $previousRole, 'to' => $validated['role']],
            $request
        );

        return response()->json([
            'message' => 'Papel do utilizador atualizado com sucesso.',
            'user' => $user->fresh(),
        ]);
    }

    public function deleteUser(Request $request, int $id): JsonResponse
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json(['message' => 'Utilizador não encontrado'], 404);
        }

        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'Não é possível apagar a tua própria conta'], 403);
        }

        if ($user->isAdmin()) {
            return response()->json(['message' => 'Não é possível apagar contas de administrador'], 403);
        }

        $email = $user->email;
        $user->tokens()->delete();
        $user->delete();

        AuditLog::record(
            $request->user()->id,
            'admin.user_deleted',
            User::class,
            $id,
            ['email' => $email],
            $request
        );

        return response()->json(['message' => 'Conta apagada com sucesso']);
    }

    public function listGames(Request $request): JsonResponse
    {
        $query = Game::query()
            ->with(['playerWhite:id,name,email', 'playerBlack:id,name,email', 'winner:id,name'])
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('mode')) {
            $query->where('mode', $request->string('mode'));
        }

        if ($request->filled('player_id')) {
            $playerId = (int) $request->input('player_id');
            $query->where(function ($q) use ($playerId) {
                $q->where('player_white_id', $playerId)
                    ->orWhere('player_black_id', $playerId);
            });
        }

        return response()->json($query->paginate(20));
    }

    public function cancelGame(Request $request, Game $game): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $game) {
            $lockedGame = Game::whereKey($game->id)->lockForUpdate()->firstOrFail();

            if (!in_array($lockedGame->status, ['pending', 'playing'], true)) {
                return ['error' => 'Apenas partidas pendentes ou em curso podem ser canceladas.', 'status' => 422];
            }

            $refunded = false;
            if ($lockedGame->entry_charged && !$lockedGame->is_settled && $lockedGame->entry_fee > 0) {
                foreach (array_filter([$lockedGame->player_white_id, $lockedGame->player_black_id]) as $uid) {
                    $wallet = Wallet::firstOrCreate(['user_id' => $uid], ['balance' => 0]);
                    $lockedWallet = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
                    $lockedWallet->increment('balance', $lockedGame->entry_fee);

                    Transaction::create([
                        'wallet_id' => $lockedWallet->id,
                        'type' => 'refund',
                        'amount' => $lockedGame->entry_fee,
                        'platform_fee' => 0,
                        'payment_reference' => "GAME:{$lockedGame->id}:ADMIN_CANCEL",
                        'game_id' => $lockedGame->id,
                    ]);
                }
                $refunded = true;
            }

            $lockedGame->update([
                'status' => 'cancelled',
                'end_reason' => 'cancelled',
                'is_settled' => true,
                'finished_at' => now(),
            ]);

            AuditLog::record(
                $request->user()->id,
                'admin.game_cancelled',
                Game::class,
                $lockedGame->id,
                ['refunded' => $refunded],
                $request
            );

            return ['game' => $lockedGame->fresh()];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['status']);
        }

        return response()->json([
            'message' => 'Partida cancelada pelo administrador.',
            'game' => $result['game'],
        ]);
    }

    public function getSettings(): JsonResponse
    {
        return response()->json([
            'settings' => SystemSetting::allAsMap(),
            'records' => SystemSetting::all(),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'currency_name' => ['sometimes', 'string', 'min:2', 'max:40'],
            'coins_per_euro' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'platform_fee_rate' => ['sometimes', 'numeric', 'min:0', 'max:0.50'],
            'default_competitive_entry_fee' => ['sometimes', 'numeric', 'min:1', 'max:1000'],
            'default_tournament_entry_fee' => ['sometimes', 'numeric', 'min:5', 'max:1000'],
            'maintenance_mode' => ['sometimes', 'boolean'],
        ]);

        foreach ($validated as $key => $value) {
            SystemSetting::setValue($key, $value);
        }

        AuditLog::record(
            $request->user()->id,
            'admin.settings_updated',
            SystemSetting::class,
            null,
            $validated,
            $request
        );

        return response()->json([
            'message' => 'Configurações do sistema atualizadas com sucesso.',
            'settings' => SystemSetting::allAsMap(),
        ]);
    }

    public function auditLedger(Request $request): JsonResponse
    {
        $query = Transaction::with('wallet.user:id,name,email,role')->latest();

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        if ($request->filled('user_id')) {
            $userId = (int) $request->input('user_id');
            $query->whereHas('wallet', fn ($q) => $q->where('user_id', $userId));
        }

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->string('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->string('to'));
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 30)));
        $summaryQuery = clone $query;

        return response()->json([
            'summary' => [
                'total_platform_fees' => round((float) $summaryQuery->sum('platform_fee'), 2),
                'total_transactions' => (clone $query)->count(),
            ],
            'transactions' => $query->paginate($perPage),
        ]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $query = AuditLog::with('actor:id,name,email,role')->latest('id');

        if ($request->filled('action')) {
            $query->where('action', $request->string('action'));
        }

        if ($request->filled('actor_id')) {
            $query->where('actor_id', (int) $request->input('actor_id'));
        }

        return response()->json($query->paginate(30));
    }

    public function getMetrics(): JsonResponse
    {
        $totalPlayers = User::where('role', 'player')->count();
        $totalAdmins = User::where('role', 'admin')->count();
        $blockedUsers = User::where('is_blocked', true)->count();

        $totalMoneyInCirculation = (float) Wallet::sum('balance');
        $totalPlatformFeeRevenue = (float) Transaction::sum('platform_fee');

        $totalDeposits = (float) Transaction::where('type', 'deposit')->sum('amount');
        $totalWithdrawals = (float) abs((float) Transaction::where('type', 'withdraw')->sum('amount'));
        $totalGameFees = (float) abs((float) Transaction::where('type', 'game_fee')->sum('amount'));
        $totalTournamentFees = (float) abs((float) Transaction::where('type', 'tournament_fee')->sum('amount'));
        $totalPrizes = (float) Transaction::where('type', 'prize')->sum('amount');
        $totalRefunds = (float) Transaction::where('type', 'refund')->sum('amount');

        $totalTransactionVolume = round(
            $totalDeposits + $totalWithdrawals + $totalGameFees + $totalTournamentFees + $totalPrizes + $totalRefunds,
            2
        );

        $gamesByStatus = Game::selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $gamesByMode = Game::selectRaw('mode, count(*) as total')
            ->groupBy('mode')
            ->pluck('total', 'mode');

        $tournamentsByStatus = Tournament::selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return response()->json([
            'total_users' => $totalPlayers + $totalAdmins,
            'total_players' => $totalPlayers,
            'total_admins' => $totalAdmins,
            'blocked_users' => $blockedUsers,
            'total_games_played' => Game::count(),
            'games_by_status' => $gamesByStatus,
            'games_by_mode' => $gamesByMode,
            'total_tournaments' => Tournament::count(),
            'tournaments_by_status' => $tournamentsByStatus,
            'total_money_in_circulation' => round($totalMoneyInCirculation, 2),
            'total_platform_fee_revenue' => round($totalPlatformFeeRevenue, 2),
            'financial_volume' => [
                'total_volume' => $totalTransactionVolume,
                'deposits_net_coins' => round($totalDeposits, 2),
                'withdrawals_gross_coins' => round($totalWithdrawals, 2),
                'game_fees_coins' => round($totalGameFees, 2),
                'tournament_fees_coins' => round($totalTournamentFees, 2),
                'prizes_coins' => round($totalPrizes, 2),
                'refunds_coins' => round($totalRefunds, 2),
            ],
        ]);
    }
}
