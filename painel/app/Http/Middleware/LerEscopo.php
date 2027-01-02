<?php

namespace App\Http\Middleware;

use App\Services\Escopo;
use App\Services\Panorama;
use Closure;
use Illuminate\Http\Request;

class LerEscopo
{
    public function handle(Request $r, Closure $next)
    {
        app()->instance(Escopo::class, Escopo::ler($r));
        app()->instance(Panorama::class, new Panorama);

        return $next($r);
    }
}
