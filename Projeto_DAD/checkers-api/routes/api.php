<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\MatchEconomyController;
use App\Http\Controllers\TournamentController;
use App\Http\Controllers\WalletController;
use App\Http\Middleware\IsAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Rotas Públicas
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::get('/rankings', [MatchEconomyController::class, 'rankings']);
Route::get('/tournaments', [TournamentController::class, 'index']);
Route::get('/tournaments/{tournament}', [TournamentController::class, 'show']);

// Rotas de Integração WebSocket / Partidas (aceitam chamadas internas sem token Sanctum)
Route::post('/tournaments/{tournament}/match-result', [TournamentController::class, 'recordMatchResult']);
Route::post('/tournaments/{tournament}/matches/result', [TournamentController::class, 'recordMatchResult']);
Route::post('/matches/entry', [MatchEconomyController::class, 'chargeEntry']);
Route::post('/matches/settle', [MatchEconomyController::class, 'settleMatch']);
Route::post('/games', [GameController::class, 'store']);
Route::post('/games/{id}/play', [GameController::class, 'play']);

// Rotas Autenticadas
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', fn (Request $request) => $request->user());

    // Carteira e Pagamentos
    Route::get('/wallet', [WalletController::class, 'myWallet']);
    Route::post('/wallet/deposit', [WalletController::class, 'deposit']);
    Route::post('/wallet/withdraw', [WalletController::class, 'withdraw']);

    // Histórico de Jogos do Utilizador
    Route::get('/my-games', [GameController::class, 'myHistory']);
    Route::get('/games', [GameController::class, 'index']);

    // Torneios (Inscrição de Jogadores)
    Route::post('/tournaments/{tournament}/join', [TournamentController::class, 'join']);

    
    Route::middleware([IsAdmin::class])->prefix('admin')->group(function () {
        Route::get('/users', [AdminController::class, 'listUsers']);
        Route::get('/users/{id}', [AdminController::class, 'showUser']);
        Route::delete('/users/{id}', [AdminController::class, 'deleteUser']);
        Route::get('/audit', [AdminController::class, 'auditLedger']);
        Route::get('/metrics', [AdminController::class, 'getMetrics']);

        Route::post('/tournaments', [TournamentController::class, 'store']);
        Route::post('/tournaments/{tournament}/cancel', [TournamentController::class, 'cancel']);
    });
});