<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Alerta do local inteiro não tem equipamento: sem isto, não daria para saber de qual filial é.
        Schema::table('incidentes', function (Blueprint $t) {
            $t->foreignId('unidade_id')->nullable()->constrained('unidades')->nullOnDelete();
        });
        Schema::table('dispositivos', function (Blueprint $t) {
            $t->json('link_vel')->nullable();
        });
        Schema::create('trafego_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dispositivo_id')->constrained('dispositivos')->cascadeOnDelete();
            $t->string('link', 60);
            $t->timestamp('inicio')->index();
            $t->double('rx')->default(0);
            $t->double('tx')->default(0);
            $t->unsignedInteger('amostras')->default(0);
            $t->unique(['dispositivo_id', 'link', 'inicio']);
        });
        Schema::create('tvs', function (Blueprint $t) {
            $t->id();
            $t->string('nome', 100);
            $t->string('chave_hash', 64)->unique();
            // Apagar o cliente apaga o link: se só ficasse vazio, a TV passaria a mostrar todos.
            $t->foreignId('cliente_id')->nullable()->constrained('clientes')->cascadeOnDelete();
            $t->foreignId('unidade_id')->nullable()->constrained('unidades')->cascadeOnDelete();
            $t->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('visto_em')->nullable();
            $t->string('visto_ip', 45)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tvs');
        Schema::dropIfExists('trafego_links');
        Schema::table('dispositivos', fn (Blueprint $t) => $t->dropColumn('link_vel'));
        Schema::table('incidentes', fn (Blueprint $t) => $t->dropConstrainedForeignId('unidade_id'));
    }
};
