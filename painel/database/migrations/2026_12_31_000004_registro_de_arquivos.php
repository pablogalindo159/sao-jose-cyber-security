<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maquinas', function (Blueprint $t) {
            // Nulo = registro desligado.
            $t->json('pastas_registradas')->nullable();
            $t->unsignedInteger('arquivos_limite')->default(50);
            $t->json('arquivos_estado')->nullable();
        });
        Schema::create('arquivos_acoes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maquina_id')->constrained()->cascadeOnDelete();
            $t->timestamp('em');
            $t->string('acao', 10);
            $t->string('caminho', 500);
            $t->string('usuario', 120);
            $t->string('ip', 45)->nullable();
            $t->string('programa', 80)->nullable();
            // O app reenvia depois de uma queda: o mesmo item não entra duas vezes.
            $t->char('marca', 40);
            $t->unique(['maquina_id', 'marca']);
            $t->index(['maquina_id', 'em']);
            $t->index(['maquina_id', 'usuario', 'em']);
            $t->index('em');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('arquivos_acoes');
        Schema::table('maquinas', fn (Blueprint $t) => $t->dropColumn(['pastas_registradas', 'arquivos_limite', 'arquivos_estado']));
    }
};
