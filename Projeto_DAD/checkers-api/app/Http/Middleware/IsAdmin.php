<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        // Verifica se o utilizador está autenticado, não está bloqueado e é 'admin'
        if ($request->user() && !$request->user()->isBlocked() && $request->user()->isAdmin()) {
            return $next($request);
        }

        return response()->json(['message' => 'Acesso negado. Apenas administradores.'], 403);
    }
}