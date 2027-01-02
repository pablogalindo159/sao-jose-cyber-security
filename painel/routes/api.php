<?php

use App\Http\Controllers\AgenteController;
use App\Http\Controllers\ArquivoController;
use App\Http\Controllers\BloqueioController;
use App\Http\Controllers\DiretoController;
use App\Http\Controllers\IntegracaoController;
use Illuminate\Support\Facades\Route;

Route::post('ativar', [AgenteController::class, 'ativar'])->middleware('throttle:ativacao');

// Lista de sites para o roteador do cliente: o endereço secreto é a autorização.
Route::get('bloqueio/{token}.txt', [BloqueioController::class, 'paraRoteador'])->where('token', '[a-f0-9]{48}')->middleware('throttle:30,1');

// Modo direto: o próprio roteador envia. A chave só serve para gravar os dados daquele equipamento.
Route::middleware('throttle:agente')->prefix('direto')->group(function () {
    Route::get('instalar', [DiretoController::class, 'instalar']);
    Route::post('/', [DiretoController::class, 'receber']);
    Route::post('copia-sistema/{parte}/{fim}', [DiretoController::class, 'sistema'])->whereNumber('parte')->whereIn('fim', ['0', '1']);
    Route::post('copia/{parte}/{fim}', [DiretoController::class, 'copia'])->whereNumber('parte')->whereIn('fim', ['0', '1']);
});

Route::middleware(['throttle:agente', 'agente'])->group(function () {
    Route::post('status', [AgenteController::class, 'status']);
    Route::post('resultado', [AgenteController::class, 'resultado']);
    Route::post('inventario', [AgenteController::class, 'inventario']);
    Route::post('dns/config', [BloqueioController::class, 'configuracao']);
    Route::get('dns/listas/{hash}', [BloqueioController::class, 'lista'])->where('hash', '[a-f0-9]{64}');
    Route::post('dns/registros', [BloqueioController::class, 'registros']);
    Route::get('copia/{arquivo}', [AgenteController::class, 'copia']);
    Route::post('arquivos', [ArquivoController::class, 'receber']);
    Route::post('desativar', [AgenteController::class, 'desativar']);
});

Route::prefix('integracao')->middleware(['throttle:120,1', 'integracao'])->group(function () {
    Route::put('clientes/{codigo}', [IntegracaoController::class, 'salvarCliente']);
    Route::get('clientes/{codigo}/uso', [IntegracaoController::class, 'uso']);
    Route::get('incidentes', [IntegracaoController::class, 'incidentes']);
    Route::post('incidentes', [IntegracaoController::class, 'abrir']);
    Route::put('incidentes/{incidente}/os', [IntegracaoController::class, 'vincularOs']);
});
