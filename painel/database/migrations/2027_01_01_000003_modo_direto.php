<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispositivos', function (Blueprint $t) {
            $t->string('direto_hash', 64)->nullable()->unique();
            $t->timestamp('direto_desde')->nullable();
            $t->timestamp('direto_em')->nullable();
            $t->string('direto_ip', 45)->nullable();
            $t->json('direto_cont')->nullable();
            $t->timestamp('dados_app_em')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dispositivos', fn (Blueprint $t) => $t->dropUnique(['direto_hash']));
        Schema::table('dispositivos', fn (Blueprint $t) => $t->dropColumn(['direto_hash', 'direto_desde', 'direto_em', 'direto_ip', 'direto_cont', 'dados_app_em']));
    }
};
