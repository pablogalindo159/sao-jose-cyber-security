<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maquinas', fn (Blueprint $t) => $t->boolean('sem_backup')->default(false)); // decidido: não precisa de backup
        Schema::create('backups', function (Blueprint $t) {
            $t->id();
            $t->string('externo', 100)->unique();
            $t->string('empresa_id', 50)->nullable();
            $t->string('empresa', 200)->nullable();
            $t->string('nome', 200);
            $t->string('situacao', 20)->nullable();
            $t->string('resultado', 12)->default('nunca'); // ok, falhou, andamento, cancelado, nunca, outro
            $t->string('motivo', 250)->nullable();
            $t->timestamp('ultimo')->nullable();
            $t->timestamp('ultimo_ok')->nullable();
            $t->timestamp('proximo')->nullable();
            $t->foreignId('cliente_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('maquina_id')->nullable()->constrained()->nullOnDelete();
            $t->boolean('manual')->default(false); // vínculo escolhido por alguém: não mexer
            $t->boolean('ignorar')->default(false);
            $t->timestamp('sumiu_em')->nullable();
            $t->timestamps();
        });
        Schema::create('backup_execucoes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('backup_id')->constrained('backups')->cascadeOnDelete();
            $t->timestamp('em')->index();
            $t->boolean('ok');
            $t->unique(['backup_id', 'em', 'ok']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_execucoes');
        Schema::dropIfExists('backups');
        Schema::table('maquinas', fn (Blueprint $t) => $t->dropColumn('sem_backup'));
    }
};
