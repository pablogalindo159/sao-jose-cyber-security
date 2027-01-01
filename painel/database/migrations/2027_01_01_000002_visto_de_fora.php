<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enderecos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained()->cascadeOnDelete();
            $t->foreignId('maquina_id')->nullable()->constrained('maquinas')->cascadeOnDelete();
            $t->string('nome', 100);
            $t->string('endereco', 190)->nullable();
            $t->json('portas_ok')->nullable();
            $t->json('dados')->nullable();
            $t->string('erro', 250)->nullable();
            $t->timestamp('testado_em')->nullable();
            $t->timestamps();
        });
        Schema::create('dominios', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained()->cascadeOnDelete();
            $t->string('dominio', 190);
            $t->string('site', 190)->nullable();
            $t->boolean('email')->default(false);
            $t->string('seletor', 63)->nullable();
            $t->json('dados')->nullable();
            $t->unsignedTinyInteger('falhas')->default(0);
            $t->timestamp('site_em')->nullable();
            $t->timestamp('testado_em')->nullable();
            $t->timestamps();
            $t->unique(['cliente_id', 'dominio']);
        });
        Schema::table('clientes', function (Blueprint $t) {
            $t->boolean('acesso_avisar')->default(true);
            $t->string('acesso_ini', 5)->default('06:00');
            $t->string('acesso_fim', 5)->default('22:00');
            $t->boolean('acesso_fds')->default(true);
            $t->json('acesso_livres')->nullable();
        });
        Schema::table('maquinas', function (Blueprint $t) {
            $t->json('nobreak')->nullable();
            $t->json('nobreak_estado')->nullable();
            $t->timestamp('nobreak_em')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enderecos');
        Schema::dropIfExists('dominios');
        Schema::table('clientes', fn (Blueprint $t) => $t->dropColumn(['acesso_avisar', 'acesso_ini', 'acesso_fim', 'acesso_fds', 'acesso_livres']));
        Schema::table('maquinas', fn (Blueprint $t) => $t->dropColumn(['nobreak', 'nobreak_estado', 'nobreak_em']));
    }
};
