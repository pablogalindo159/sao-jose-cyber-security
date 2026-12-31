<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispositivos', function (Blueprint $t) {
            // Leitura direta por SNMP com um modelo pronto do Zabbix.
            $t->string('zbx_modelo', 120)->nullable();
            $t->text('zbx_comunidade')->nullable();
            $t->string('zbx_erro', 250)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dispositivos', fn (Blueprint $t) => $t->dropColumn(['zbx_modelo', 'zbx_comunidade', 'zbx_erro']));
    }
};
