<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\MatchEconomyController;
use App\Http\Controllers\TournamentController;
use App\Http\Controllers\WalletController;
use App\Http\Middleware\AuthorizeGameServerOrAdmin;
use App\Http\Middleware\EnsureNotBlocked;
use App\Http\Middleware\IsAdmin;
use Illuminate\Support\Facades\Route;

// Rotas Públicas (Anónimos e Jogadores)
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::get('/settings', [AuthController::class, 'publicSettings']);
Route::get('/rankings', [MatchEconomyController::class, 'rankings']);
Route::get('/tournaments', [TournamentController::class, 'index']);
Route::get('/tournaments/{tournament}', [TournamentController::class, 'show']);
Route::get('/games', [GameController::class, 'index']);
Route::get('/games/{game}', [GameController::class, 'show']);

// Rotas para o Servidor WebSocket (Node.js/Socket.IO) ou Administradores
Route::middleware([AuthorizeGameServerOrAdmin::class])->group(function () {
    Route::post('/matches/entry', [MatchEconomyController::class, 'chargeEntry']);
    Route::post('/matches/settle', [MatchEconomyController::class, 'settleMatch']);
    Route::post('/tournaments/{tournament}/matches/result', [TournamentController::class, 'recordMatchResult']);

    Route::prefix('internal')->group(function () {
        Route::post('/games', [GameController::class, 'serverStore']);
        Route::patch('/games/{game}', [GameController::class, 'serverUpdate']);
        Route::post('/games/{game}/finish', [GameController::class, 'serverFinish']);
    });
});

// Rotas Autenticadas (Jogadores ativos)
Route::middleware(['auth:sanctum', EnsureNotBlocked::class])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'profile']);
    Route::put('/user', [AuthController::class, 'updateProfile']);

    // Carteira e Pagamentos
    Route::get('/wallet', [WalletController::class, 'myWallet']);
    Route::post('/wallet/deposit', [WalletController::class, 'deposit']);
    Route::post('/wallet/withdraw', [WalletController::class, 'withdraw']);

    // Jogos (Jogador)
    Route::get('/my-games', [GameController::class, 'myHistory']);
    Route::post('/games', [GameController::class, 'store']);
    Route::post('/games/{game}/join', [GameController::class, 'join']);
    Route::post('/games/{game}/play', [GameController::class, 'play']);
    Route::post('/games/{game}/resign', [GameController::class, 'resign']);
    Route::post('/games/{game}/cancel', [GameController::class, 'cancel']);

    // Torneios (Inscrição de Jogadores)
    Route::post('/tournaments/{tournament}/join', [TournamentController::class, 'join']);

    // Administração & Moderação
    Route::middleware([IsAdmin::class])->prefix('admin')->group(function () {
        Route::get('/users', [AdminController::class, 'listUsers']);
        Route::post('/users', [AdminController::class, 'createUser']);
        Route::get('/users/{id}', [AdminController::class, 'showUser']);
        Route::patch('/users/{id}/block', [AdminController::class, 'blockUser']);
        Route::patch('/users/{id}/unblock', [AdminController::class, 'unblockUser']);
        Route::patch('/users/{id}/role', [AdminController::class, 'updateUserRole']);
        Route::delete('/users/{id}', [AdminController::class, 'deleteUser']);

        Route::get('/games', [AdminController::class, 'listGames']);
        Route::post('/games/{game}/cancel', [AdminController::class, 'cancelGame']);

        Route::get('/settings', [AdminController::class, 'getSettings']);
        Route::put('/settings', [AdminController::class, 'updateSettings']);

        Route::get('/audit', [AdminController::class, 'auditLedger']);
        Route::get('/audit-logs', [AdminController::class, 'auditLogs']);
        Route::get('/metrics', [AdminController::class, 'getMetrics']);

        Route::post('/tournaments', [TournamentController::class, 'store']);
        Route::post('/tournaments/{tournament}/cancel', [TournamentController::class, 'cancel']);
    });
});
