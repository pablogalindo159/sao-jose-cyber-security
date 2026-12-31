<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('papel', 20)->default('visualizador');
            $t->boolean('ativo')->default(true);
            $t->boolean('trocar_senha')->default(false);
            $t->text('totp_segredo')->nullable();
            $t->timestamp('totp_confirmado_em')->nullable();
            $t->unsignedBigInteger('totp_ultimo_passo')->nullable();
            $t->json('codigos_recuperacao')->nullable();
        });

        Schema::create('clientes', function (Blueprint $t) {
            $t->id();
            $t->string('nome', 150);
            $t->string('documento', 20)->nullable();
            $t->string('telefone', 30)->nullable();
            $t->string('email', 150)->nullable();
            // Código do cliente no infosjp-novo, usado na integração comercial.
            $t->string('codigo_externo', 50)->nullable()->unique();
            $t->date('autorizado_em')->nullable();
            $t->text('observacoes')->nullable();
            $t->boolean('ativo')->default(true);
            $t->timestamps();
        });

        Schema::create('unidades', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $t->string('nome', 120);
            $t->string('endereco', 200)->nullable();
            $t->timestamps();
        });

        Schema::create('codigos_ativacao', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $t->foreignId('unidade_id')->nullable()->constrained('unidades')->nullOnDelete();
            $t->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->char('hash', 64)->unique();
            $t->string('final', 4);
            $t->unsignedInteger('limite_usos')->default(1);
            $t->unsignedInteger('usos')->default(0);
            $t->timestamp('expira_em');
            $t->timestamp('revogado_em')->nullable();
            $t->timestamps();
        });

        Schema::create('maquinas', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $t->foreignId('unidade_id')->nullable()->constrained('unidades')->nullOnDelete();
            $t->char('identificador', 64);
            $t->char('token_hash', 64)->nullable()->unique();
            $t->string('nome', 120);
            $t->string('apelido', 120)->nullable();
            $t->string('tipo', 20)->default('estacao');
            $t->string('sistema', 20);
            $t->string('sistema_versao', 150)->nullable();
            $t->string('versao_app', 30)->nullable();
            $t->string('ip_publico', 45)->nullable();
            $t->boolean('avisar_offline')->default(false);
            $t->timestamp('visto_em')->nullable()->index();
            $t->timestamp('desvinculada_em')->nullable();
            $t->json('atual')->nullable();
            $t->json('seguranca')->nullable();
            $t->json('contadores')->nullable();
            $t->json('inventario')->nullable();
            $t->timestamp('inventario_em')->nullable();
            $t->timestamps();
            $t->unique(['cliente_id', 'identificador']);
        });

        Schema::create('metricas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maquina_id')->constrained('maquinas')->cascadeOnDelete();
            $t->float('cpu');
            $t->float('memoria');
            $t->float('disco');
            $t->timestamp('registrado_em')->index();
            $t->index(['maquina_id', 'registrado_em']);
        });

        Schema::create('incidentes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maquina_id')->constrained('maquinas')->cascadeOnDelete();
            $t->string('tipo', 30);
            $t->string('severidade', 20);
            $t->string('titulo', 200);
            // Preenchida só enquanto aberto: impede dois incidentes iguais ao mesmo tempo.
            $t->string('chave_aberta', 80)->nullable()->unique();
            $t->timestamp('aberto_em')->index();
            $t->timestamp('assumido_em')->nullable();
            $t->foreignId('assumido_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('resolvido_em')->nullable();
            $t->text('nota')->nullable();
            $t->timestamps();
        });

        Schema::create('auditoria', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('autor', 150);
            $t->string('acao', 80)->index();
            $t->string('alvo', 200)->nullable();
            $t->json('detalhes')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('criado_em')->index();
        });
    }

    public function down(): void
    {
        foreach (['auditoria', 'incidentes', 'metricas', 'maquinas', 'codigos_ativacao', 'unidades', 'clientes'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn([
            'papel', 'ativo', 'trocar_senha', 'totp_segredo', 'totp_confirmado_em', 'totp_ultimo_passo', 'codigos_recuperacao',
        ]));
    }
};
