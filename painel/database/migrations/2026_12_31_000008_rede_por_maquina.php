<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bits por segundo, média entre duas leituras.
        Schema::table('metricas', function (Blueprint $t) {
            $t->double('rx')->nullable();
            $t->double('tx')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('metricas', fn (Blueprint $t) => $t->dropColumn(['rx', 'tx']));
    }
};
