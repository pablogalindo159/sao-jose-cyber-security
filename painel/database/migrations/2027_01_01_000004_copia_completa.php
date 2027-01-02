<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispositivos', function (Blueprint $t) {
            $t->boolean('copia_completa')->default(false);
            $t->unsignedTinyInteger('direto_min')->default(1);
        });
        Schema::table('copias', function (Blueprint $t) {
            $t->boolean('completa')->default(false);
            $t->longText('sistema')->nullable();
            $t->unsignedInteger('sistema_tam')->nullable();
            $t->timestamp('sistema_em')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dispositivos', fn (Blueprint $t) => $t->dropColumn(['copia_completa', 'direto_min']));
        Schema::table('copias', fn (Blueprint $t) => $t->dropColumn(['completa', 'sistema', 'sistema_tam', 'sistema_em']));
    }
};
