<?php

namespace App\Http\Middleware;

use App\Models\Maquina;
use Closure;
use Illuminate\Http\Request;

class AutenticarAgente
{
    public function handle(Request $request, Closure $next)
    {
        $token = (string) $request->bearerToken();
        $maquina = strlen($token) === 64
            ? Maquina::with('cliente')->where('token_hash', hash('sha256', $token))->whereNull('desvinculada_em')->first()
            : null;

        if (! $maquina || ! $maquina->cliente->ativo) {
            return response()->json(['message' => 'Máquina não autorizada.'], 401);
        }
        $request->attributes->set('maquina', $maquina);

        return $next($request);
    }
}
