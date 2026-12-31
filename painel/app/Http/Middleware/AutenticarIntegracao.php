<?php

namespace App\Http\Middleware;

use App\Models\Ajuste;
use Closure;
use Illuminate\Http\Request;

class AutenticarIntegracao
{
    public function handle(Request $request, Closure $next)
    {
        $h = Ajuste::ler('int_token');
        if (Ajuste::ler('int_ativo') !== '1' || $h === '' || ! hash_equals($h, hash('sha256', (string) $request->bearerToken()))) {
            return response()->json(['message' => 'Não autorizado.'], 401);
        }

        return $next($request);
    }
}
