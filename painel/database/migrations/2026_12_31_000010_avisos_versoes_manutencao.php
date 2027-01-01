<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('avisos', function (Blueprint $t) {
            $t->timestamp('tentar_em')->nullable();
            // Já foi repassado para o outro canal.
            $t->boolean('reserva')->default(false);
        });
        Schema::table('maquinas', function (Blueprint $t) {
            $t->boolean('piloto')->default(false);
            $t->string('recusou_versao', 30)->nullable();
        });
        Schema::create('manutencoes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained()->cascadeOnDelete();
            $t->foreignId('unidade_id')->nullable()->constrained('unidades')->cascadeOnDelete();
            $t->foreignId('maquina_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('motivo', 150)->nullable();
            $t->timestamp('ate')->index();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manutencoes');
        Schema::table('maquinas', fn (Blueprint $t) => $t->dropColumn(['piloto', 'recusou_versao']));
        Schema::table('avisos', fn (Blueprint $t) => $t->dropColumn(['tentar_em', 'reserva']));
    }
};
