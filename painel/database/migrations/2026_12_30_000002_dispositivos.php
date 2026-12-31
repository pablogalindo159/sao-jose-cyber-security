<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades', fn (Blueprint $t) => $t->boolean('central')->default(false));

        Schema::create('dispositivos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $t->foreignId('unidade_id')->nullable()->constrained('unidades')->nullOnDelete();
            // Máquina com o app que faz a verificação.
            $t->foreignId('maquina_id')->nullable()->constrained('maquinas')->nullOnDelete();
            $t->string('nome', 120);
            $t->string('tipo', 20)->index();
            $t->string('ip', 45);
            $t->unsignedInteger('porta')->nullable();
            $t->unsignedInteger('falhas')->default(0);
            $t->unsignedInteger('resposta_ms')->nullable();
            $t->timestamp('verificado_em')->nullable();
            $t->timestamp('respondeu_em')->nullable();
            $t->timestamps();
        });

        // Resumo a cada 10 minutos: base do gráfico e do SLA sem guardar cada teste.
        Schema::create('disponibilidade', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dispositivo_id')->constrained('dispositivos')->cascadeOnDelete();
            $t->timestamp('inicio')->index();
            $t->unsignedInteger('total')->default(0);
            $t->unsignedInteger('ok')->default(0);
            $t->unique(['dispositivo_id', 'inicio']);
        });

        Schema::table('incidentes', function (Blueprint $t) {
            $t->unsignedBigInteger('maquina_id')->nullable()->change();
            $t->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->cascadeOnDelete();
        });
        DB::table('incidentes')->where('severidade', 'critico')->update(['severidade' => 'critica']);
        DB::table('incidentes')->where('severidade', 'atencao')->update(['severidade' => 'media']);
    }

    public function down(): void
    {
        DB::table('incidentes')->whereNull('maquina_id')->delete();
        Schema::table('incidentes', fn (Blueprint $t) => $t->dropConstrainedForeignId('dispositivo_id'));
        Schema::dropIfExists('disponibilidade');
        Schema::dropIfExists('dispositivos');
        Schema::table('unidades', fn (Blueprint $t) => $t->dropColumn('central'));
    }
};
