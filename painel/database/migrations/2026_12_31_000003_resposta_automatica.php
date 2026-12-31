<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Nulo = desligada. Cada cliente é ligado à parte.
        Schema::table('clientes', fn (Blueprint $t) => $t->json('protecao')->nullable());
        Schema::table('maquinas', function (Blueprint $t) {
            $t->json('pastas_protegidas')->nullable();
            $t->boolean('nunca_isolar')->default(false);
            $t->json('protecao_estado')->nullable();
        });
        Schema::table('incidentes', fn (Blueprint $t) => $t->timestamp('ia_decidiu_em')->nullable());
        Schema::create('protecoes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained()->cascadeOnDelete();
            $t->foreignId('maquina_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('dispositivo_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('incidente_id')->nullable()->constrained('incidentes')->nullOnDelete();
            $t->string('tipo', 20); // isolar, bloquear_ip, corrigir
            $t->string('valor', 60)->default('');
            $t->string('motivo', 500);
            $t->string('origem', 10); // app, regra, ia, tecnico
            $t->string('estado', 12)->default('aplicando')->index();
            $t->string('erro', 250)->nullable();
            $t->string('anterior', 250)->nullable();
            $t->foreignId('comando_id')->nullable();
            $t->foreignId('decidido_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decidido_em')->nullable();
            $t->timestamp('expira_em')->nullable();
            $t->timestamps();
        });
        Schema::create('analises_config', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dispositivo_id')->unique()->constrained()->cascadeOnDelete();
            $t->foreignId('copia_id')->nullable();
            $t->unsignedTinyInteger('nota');
            $t->json('achados');
            $t->text('ia')->nullable();
            $t->timestamp('ia_em')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analises_config');
        Schema::dropIfExists('protecoes');
        Schema::table('incidentes', fn (Blueprint $t) => $t->dropColumn('ia_decidiu_em'));
        Schema::table('maquinas', fn (Blueprint $t) => $t->dropColumn(['pastas_protegidas', 'nunca_isolar', 'protecao_estado']));
        Schema::table('clientes', fn (Blueprint $t) => $t->dropColumn('protecao'));
    }
};
