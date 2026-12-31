<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disponibilidade', function (Blueprint $t) {
            $t->double('soma_ms')->default(0);
            $t->unsignedInteger('com_ms')->default(0);
            $t->unsignedInteger('soma_perda')->default(0);
            $t->unsignedInteger('com_perda')->default(0);
        });
        Schema::table('dispositivos', function (Blueprint $t) {
            $t->unsignedTinyInteger('perda')->nullable();
            $t->unsignedTinyInteger('perdas_seguidas')->default(0);
            $t->json('vigiados')->nullable();
            $t->json('contadores')->nullable();
            $t->unsignedInteger('ssh_porta')->nullable();
            $t->string('ssh_fixado', 64)->nullable();
            $t->boolean('fazer_backup')->default(false);
            $t->timestamp('backup_em')->nullable();
        });
        Schema::table('maquinas', fn (Blueprint $t) => $t->json('vms_vigiadas')->nullable());
        Schema::table('users', fn (Blueprint $t) => $t->string('whatsapp', 20)->nullable());
        Schema::table('clientes', fn (Blueprint $t) => $t->string('relatorio_email', 200)->nullable());
        Schema::table('contratos', fn (Blueprint $t) => $t->date('proximo_reajuste')->nullable());
        Schema::table('incidentes', function (Blueprint $t) {
            $t->timestamp('escalado_em')->nullable();
            $t->string('os_externa', 50)->nullable();
        });
        Schema::create('copias', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dispositivo_id')->constrained('dispositivos')->cascadeOnDelete();
            $t->char('hash', 64);
            $t->longText('conteudo');
            $t->unsignedInteger('tamanho');
            $t->timestamps();
        });
        Schema::create('plantoes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->timestamp('inicio');
            $t->timestamp('fim');
        });
        Schema::create('racks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $t->foreignId('unidade_id')->nullable()->constrained('unidades')->nullOnDelete();
            $t->string('nome', 120);
            $t->unsignedTinyInteger('altura')->default(12);
            $t->string('observacoes', 1000)->nullable();
            $t->timestamps();
        });
        Schema::create('rack_itens', function (Blueprint $t) {
            $t->id();
            $t->uuid('codigo')->unique();
            $t->foreignId('rack_id')->constrained('racks')->cascadeOnDelete();
            $t->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->nullOnDelete();
            $t->foreignId('maquina_id')->nullable()->constrained('maquinas')->nullOnDelete();
            $t->string('nome', 120);
            $t->string('tipo', 20)->default('switch');
            $t->unsignedTinyInteger('posicao');
            $t->unsignedTinyInteger('altura')->default(1);
            $t->unsignedSmallInteger('portas')->default(0);
            // Conteúdo do QR da etiqueta do equipamento no infosjp-novo/MapOS.
            $t->string('etiqueta', 250)->nullable()->index();
            $t->timestamps();
        });
        Schema::create('rack_portas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('rack_itens')->cascadeOnDelete();
            $t->unsignedSmallInteger('numero');
            $t->string('destino', 120)->nullable();
            $t->string('vlan', 30)->nullable();
            $t->string('etiqueta', 250)->nullable()->index();
            $t->string('situacao', 10)->default('uso');
            $t->string('obs', 250)->nullable();
            $t->unique(['item_id', 'numero']);
        });
        Schema::create('envios_externos', function (Blueprint $t) {
            $t->id();
            $t->string('evento', 40);
            $t->json('dados');
            $t->string('estado', 10)->default('pendente')->index();
            $t->unsignedTinyInteger('tentativas')->default(0);
            $t->string('erro', 250)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['envios_externos', 'rack_portas', 'rack_itens', 'racks', 'plantoes', 'copias'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
