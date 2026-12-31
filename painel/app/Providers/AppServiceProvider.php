<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Sem isto, atrás do nginx todos pareceriam ter o mesmo IP. O endereço do site nunca vem do cabeçalho.
        if ($p = config('sj.proxies')) {
            TrustProxies::at($p);
            TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        }

        Gate::define('administrar', fn (User $u) => $u->papel === 'admin');
        Gate::define('operar', fn (User $u) => in_array($u->papel, ['admin', 'tecnico'], true));

        Password::defaults(fn () => Password::min(10)->letters()->numbers());
        Paginator::defaultView('partes.paginacao');

        RateLimiter::for('ativacao', fn (Request $r) => [
            Limit::perMinute(10)->by('ativa:'.$r->ip()),
            Limit::perHour(60)->by('ativah:'.$r->ip()),
        ]);
        RateLimiter::for('agente', fn (Request $r) => Limit::perMinute(30)
            ->by('ag:'.hash('sha256', (string) $r->bearerToken()).$r->ip()));
    }
}
