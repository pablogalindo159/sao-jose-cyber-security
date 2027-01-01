<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atualizacoes_windows', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maquina_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('que', 10);
            $t->boolean('reiniciar')->default(false);
            $t->boolean('semanal')->default(false);
            $t->timestamp('quando')->index();
            $t->timestamp('limite');
            $t->string('estado', 12)->default('agendada')->index();
            $t->json('dados')->nullable();
            $t->timestamp('visto_em')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atualizacoes_windows');
    }
};
