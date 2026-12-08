<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeGameServerOrAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $expectedSecret = (string) config('services.game_server.secret');
        $providedSecret = (string) $request->header('X-Game-Server-Secret', '');

        if ($expectedSecret !== '' && $providedSecret !== '' && hash_equals($expectedSecret, $providedSecret)) {
            return $next($request);
        }

        $user = $request->user('sanctum');

        if ($user) {
            if ($user->isBlocked()) {
                return response()->json(['message' => 'Conta bloqueada.'], 403);
            }

            if ($user->isAdmin()) {
                return $next($request);
            }

            return response()->json(['message' => 'Acesso negado. Apenas servidor de jogo ou administradores.'], 403);
        }

        return response()->json(['message' => 'Não autenticado.'], 401);
    }
}
