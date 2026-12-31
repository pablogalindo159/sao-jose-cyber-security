<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vpn_sessoes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dispositivo_id')->constrained()->cascadeOnDelete();
            $t->string('servidor', 100);
            $t->string('tipo', 12);
            $t->string('usuario', 100);
            $t->string('ip', 45)->nullable();
            $t->string('ip_vpn', 45)->nullable();
            $t->timestamp('inicio')->index();
            $t->timestamp('visto_em');
            $t->timestamp('fim')->nullable();
            $t->unsignedBigInteger('rx')->default(0);
            $t->unsignedBigInteger('tx')->default(0);
            $t->index(['dispositivo_id', 'fim']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vpn_sessoes');
    }
};
