<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Data em que a empresa avisou a equipe por escrito. Sem ela, só bloqueios são registrados.
        Schema::table('clientes', fn (Blueprint $t) => $t->date('dns_aviso_em')->nullable());
        Schema::create('dns_servidores', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained()->cascadeOnDelete();
            $t->foreignId('maquina_id')->unique()->constrained()->cascadeOnDelete();
            $t->boolean('ativo')->default(true);
            $t->json('acima')->nullable();
            $t->json('internos')->nullable();
            $t->json('estado')->nullable();
            $t->timestamp('estado_em')->nullable();
            $t->unsignedTinyInteger('falhas')->default(0);
            $t->timestamps();
        });
        Schema::create('dns_grupos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('servidor_id')->constrained('dns_servidores')->cascadeOnDelete();
            $t->string('nome', 60);
            $t->json('faixas');
            $t->json('categorias');
            $t->json('bloqueados');
            $t->json('permitidos');
            $t->json('livre')->nullable();
            $t->string('registro', 10)->default('bloqueios');
            $t->timestamps();
        });
        Schema::create('dns_aparelhos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('servidor_id')->constrained('dns_servidores')->cascadeOnDelete();
            $t->string('ip', 45);
            $t->string('nome', 80);
            $t->unique(['servidor_id', 'ip']);
        });
        Schema::create('dns_acessos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('servidor_id')->constrained('dns_servidores')->cascadeOnDelete();
            $t->dateTime('hora');
            $t->string('ip', 45);
            $t->string('dominio', 190);
            $t->string('categoria', 20)->default('');
            $t->unsignedInteger('total')->default(0);
            $t->unique(['servidor_id', 'hora', 'ip', 'dominio', 'categoria']);
            $t->index('hora');
        });
        Schema::create('dns_listas', function (Blueprint $t) {
            $t->string('categoria', 20)->primary();
            $t->string('hash', 64)->nullable();
            $t->unsignedInteger('total')->default(0);
            $t->timestamp('atualizada_em')->nullable();
            $t->timestamp('tentada_em')->nullable();
            $t->string('erro', 250)->nullable();
        });
    }

    public function down(): void
    {
        foreach (['dns_listas', 'dns_acessos', 'dns_aparelhos', 'dns_grupos', 'dns_servidores'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('clientes', fn (Blueprint $t) => $t->dropColumn('dns_aviso_em'));
    }
};
