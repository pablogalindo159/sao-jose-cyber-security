<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispositivos', function (Blueprint $t) {
            $t->string('ip', 190)->change();
            $t->string('integracao', 20)->nullable();
            $t->unsignedInteger('int_porta')->nullable();
            $t->boolean('int_tls')->default(false);
            $t->text('int_usuario')->nullable();
            $t->text('int_senha')->nullable();
            $t->string('cert_fixado', 64)->nullable();
            $t->boolean('permite_acoes')->default(false);
            $t->string('interface_principal', 100)->nullable();
            $t->json('dados')->nullable();
            $t->timestamp('dados_em')->nullable();
            $t->string('erro_integracao', 250)->nullable();
            $t->timestamp('foto_em')->nullable();
        });
        Schema::table('maquinas', function (Blueprint $t) {
            $t->json('servicos_vigiados')->nullable();
            $t->json('servicos')->nullable();
            $t->json('vms')->nullable();
            $t->float('temperatura')->nullable();
            $t->string('rustdesk_id', 40)->nullable();
        });
        Schema::table('clientes', fn (Blueprint $t) => $t->timestamp('rede_desde')->nullable());

        Schema::create('trafego', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dispositivo_id')->constrained('dispositivos')->cascadeOnDelete();
            $t->timestamp('inicio')->index();
            $t->double('rx')->default(0);
            $t->double('tx')->default(0);
            $t->unsignedInteger('amostras')->default(0);
            $t->unique(['dispositivo_id', 'inicio']);
        });
        Schema::create('eventos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained('clientes')->cascadeOnDelete();
            $t->foreignId('maquina_id')->nullable()->constrained('maquinas')->cascadeOnDelete();
            $t->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->cascadeOnDelete();
            $t->string('tipo', 30)->index();
            $t->string('usuario', 100)->nullable();
            $t->string('ip', 45)->nullable()->index();
            $t->string('detalhe', 250)->nullable();
            $t->unsignedInteger('quantidade')->default(1);
            $t->timestamp('ocorrido_em')->index();
        });
        Schema::create('vizinhos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained('clientes')->cascadeOnDelete();
            $t->string('mac', 17);
            $t->string('ip', 45)->nullable();
            $t->string('nome', 120)->nullable();
            $t->boolean('conhecido')->default(false);
            $t->timestamp('primeiro_em');
            $t->timestamp('visto_em');
            $t->unique(['cliente_id', 'mac']);
        });
        Schema::create('comandos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maquina_id')->constrained('maquinas')->cascadeOnDelete();
            $t->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('tipo', 40);
            $t->text('parametros')->nullable();
            $t->string('estado', 15)->default('pendente')->index();
            $t->string('resultado', 250)->nullable();
            $t->timestamps();
        });
        Schema::create('acessos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maquina_id')->constrained('maquinas')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('comando_id')->nullable()->constrained('comandos')->nullOnDelete();
            $t->timestamp('inicio');
            $t->timestamp('fim')->nullable();
            $t->unsignedInteger('minutos')->nullable();
        });

        Schema::table('incidentes', function (Blueprint $t) {
            $t->foreignId('cliente_id')->nullable()->constrained('clientes')->cascadeOnDelete();
            $t->string('categoria', 20)->default('monitoramento');
            $t->text('descricao')->nullable();
            $t->timestamp('prazo_em')->nullable();
        });
        foreach (['maquinas' => 'maquina_id', 'dispositivos' => 'dispositivo_id'] as $tab => $col) {
            DB::statement("update incidentes set cliente_id = (select cliente_id from $tab where $tab.id = incidentes.$col) where $col is not null");
        }
        Schema::create('incidente_itens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('incidente_id')->constrained('incidentes')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('tipo', 15)->default('comentario');
            $t->text('texto')->nullable();
            $t->string('arquivo', 100)->nullable();
            $t->string('arquivo_nome', 200)->nullable();
            $t->unsignedInteger('minutos')->default(0);
            $t->string('modalidade', 10)->nullable();
            $t->timestamps();
        });
        Schema::create('avisos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('incidente_id')->nullable()->constrained('incidentes')->cascadeOnDelete();
            $t->string('canal', 10);
            $t->string('destino', 150);
            $t->text('texto');
            $t->string('estado', 10)->default('pendente')->index();
            $t->unsignedTinyInteger('tentativas')->default(0);
            $t->string('erro', 250)->nullable();
            $t->timestamps();
        });
        Schema::create('ajustes', function (Blueprint $t) {
            $t->string('chave', 60)->primary();
            $t->text('valor')->nullable();
        });
        Schema::create('analises', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('titulo', 200);
            $t->text('texto');
            $t->timestamps();
        });

        Schema::create('planos', function (Blueprint $t) {
            $t->id();
            $t->string('nome', 120);
            $t->decimal('valor', 10, 2)->default(0);
            $t->unsignedInteger('horas_remoto')->default(0);
            $t->unsignedInteger('visitas')->default(0);
            $t->text('servicos')->nullable();
            $t->boolean('ativo')->default(true);
            $t->timestamps();
        });
        Schema::create('contratos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $t->foreignId('plano_id')->nullable()->constrained('planos')->nullOnDelete();
            $t->decimal('valor', 10, 2);
            $t->unsignedInteger('horas_remoto')->default(0);
            $t->unsignedInteger('visitas')->default(0);
            $t->text('servicos')->nullable();
            $t->date('inicio');
            $t->date('fim')->nullable();
            $t->unsignedTinyInteger('dia_vencimento')->default(10);
            // Desligado por padrão: a cobrança oficial é do infosjp-novo.
            $t->boolean('gerar_mensalidade')->default(false);
            $t->boolean('ativo')->default(true);
            $t->timestamps();
        });
        Schema::create('mensalidades', function (Blueprint $t) {
            $t->id();
            $t->foreignId('contrato_id')->constrained('contratos')->cascadeOnDelete();
            $t->string('referencia', 7);
            $t->decimal('valor', 10, 2);
            $t->date('vence_em');
            $t->date('paga_em')->nullable();
            $t->timestamps();
            $t->unique(['contrato_id', 'referencia']);
        });
    }

    public function down(): void
    {
        foreach (['mensalidades', 'contratos', 'planos', 'analises', 'ajustes', 'avisos', 'incidente_itens', 'acessos', 'comandos', 'vizinhos', 'eventos', 'trafego'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
