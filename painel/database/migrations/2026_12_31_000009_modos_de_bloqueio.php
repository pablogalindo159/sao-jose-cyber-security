<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dns_servidores', function (Blueprint $t) {
            $t->string('modo', 12)->default('porteiro');
            // Endereço secreto de onde o roteador baixa a lista.
            $t->string('token', 64)->nullable()->unique();
            $t->timestamp('lido_em')->nullable();
            $t->foreignId('unidade_id')->nullable()->constrained('unidades')->nullOnDelete();
        });
        Schema::table('dns_servidores', fn (Blueprint $t) => $t->unsignedBigInteger('maquina_id')->nullable()->change());
        Schema::table('maquinas', function (Blueprint $t) {
            $t->foreignId('dns_grupo_id')->nullable()->constrained('dns_grupos')->nullOnDelete();
            $t->json('dns_estado')->nullable();
            $t->timestamp('dns_estado_em')->nullable();
        });
    }

    public function down(): void
    {
        Illuminate\Support\Facades\DB::table('dns_servidores')->whereNull('maquina_id')->delete();
        Schema::table('maquinas', function (Blueprint $t) {
            $t->dropConstrainedForeignId('dns_grupo_id');
            $t->dropColumn(['dns_estado', 'dns_estado_em']);
        });
        Schema::table('dns_servidores', fn (Blueprint $t) => $t->unsignedBigInteger('maquina_id')->nullable(false)->change());
        Schema::table('dns_servidores', function (Blueprint $t) {
            $t->dropConstrainedForeignId('unidade_id');
            $t->dropUnique(['token']);
            $t->dropColumn(['modo', 'token', 'lido_em']);
        });
    }
};
