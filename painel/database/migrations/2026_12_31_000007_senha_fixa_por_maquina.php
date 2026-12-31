<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maquinas', function (Blueprint $t) {
            $t->text('senha_fixa')->nullable(); // criptografada pelo modelo
            $t->timestamp('senha_fixa_em')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('maquinas', fn (Blueprint $t) => $t->dropColumn(['senha_fixa', 'senha_fixa_em']));
    }
};
