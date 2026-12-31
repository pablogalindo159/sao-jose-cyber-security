<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispositivos', function (Blueprint $t) {
            // Velocidade contratada, em Mbps.
            $t->unsignedInteger('link_down')->nullable();
            $t->unsignedInteger('link_up')->nullable();
            // Trocar a interface zera a análise: o tráfego anterior era de outra porta.
            $t->timestamp('link_desde')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dispositivos', fn (Blueprint $t) => $t->dropColumn(['link_down', 'link_up', 'link_desde']));
    }
};
