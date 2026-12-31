<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ExigirDoisFatores
{
    public function handle(Request $request, Closure $next)
    {
        $u = $request->user();
        if (! $u->ativo) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/entrar')->withErrors(['email' => 'Este acesso foi desativado.']);
        }
        if (! $u->totp_confirmado_em) {
            return redirect('/2fa/configurar');
        }
        if ($request->session()->get('2fa_ok') !== $u->id) {
            return redirect('/2fa');
        }
        if ($u->trocar_senha && ! $request->is('conta', 'conta/*')) {
            return redirect('/conta')->with('aviso', 'Crie uma senha sua para continuar.');
        }

        return $next($request);
    }
}
