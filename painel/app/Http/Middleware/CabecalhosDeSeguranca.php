<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class CabecalhosDeSeguranca
{
    public function handle(Request $request, Closure $next)
    {
        $r = $next($request);
        $r->headers->add([
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'",
        ]);
        if ($request->user()) {
            $r->headers->set('Cache-Control', 'no-store, private');
        }
        if ($request->isSecure()) {
            $r->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $r;
    }
}
