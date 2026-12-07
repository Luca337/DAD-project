<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureNotBlocked
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->isBlocked()) {
            $user->currentAccessToken()?->delete();

            return response()->json([
                'message' => 'A tua conta encontra-se bloqueada. Contacta um administrador.',
            ], 403);
        }

        return $next($request);
    }
}
