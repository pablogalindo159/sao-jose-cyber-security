<?php

use App\Http\Middleware\AutenticarAgente;
use App\Http\Middleware\CabecalhosDeSeguranca;
use App\Http\Middleware\ExigirDoisFatores;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['agente' => AutenticarAgente::class, 'integracao' => \App\Http\Middleware\AutenticarIntegracao::class, '2fa' => ExigirDoisFatores::class, 'escopo' => \App\Http\Middleware\LerEscopo::class]);
        $middleware->web(append: [CabecalhosDeSeguranca::class]);
        $middleware->redirectGuestsTo('/entrar');
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->dontFlash(['password', 'password_confirmation', 'senha_atual', 'codigo']);
    })->create();
