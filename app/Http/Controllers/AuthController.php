<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => 'player',
            'is_blocked' => false,
            'rank' => 1000,
        ]);

        $user->wallet()->create(['balance' => 0]);

        $token = $user->createToken('auth_token')->plainTextToken;

        AuditLog::record($user->id, 'user.registered', User::class, $user->id, ['email' => $user->email], $request);

        return response()->json([
            'message' => 'Jogador registado com sucesso',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user,
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $validated['email'])->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            return response()->json(['message' => 'Credenciais inválidas'], 401);
        }

        if ($user->isBlocked()) {
            return response()->json([
                'message' => 'A tua conta encontra-se bloqueada. Contacta um administrador.',
            ], 403);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Sessão terminada com sucesso']);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user()->load('wallet');

        return response()->json($user);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'password' => ['sometimes', 'string', 'min:8', 'confirmed'],
        ]);

        if (isset($validated['name'])) {
            $user->name = $validated['name'];
        }

        if (isset($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $user->save();

        return response()->json([
            'message' => 'Perfil atualizado com sucesso.',
            'user' => $user->fresh(),
        ]);
    }

    public function publicSettings(): JsonResponse
    {
        return response()->json([
            'currency_name' => SystemSetting::getValue('currency_name', 'CheckersCoins'),
            'coins_per_euro' => SystemSetting::getValue('coins_per_euro', 10),
            'platform_fee_rate' => SystemSetting::getValue('platform_fee_rate', 0.10),
            'default_competitive_entry_fee' => SystemSetting::getValue('default_competitive_entry_fee', 10.0),
            'default_tournament_entry_fee' => SystemSetting::getValue('default_tournament_entry_fee', 20.0),
            'maintenance_mode' => SystemSetting::getValue('maintenance_mode', false),
        ]);
    }
}
