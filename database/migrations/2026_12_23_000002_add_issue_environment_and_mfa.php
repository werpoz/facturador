<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where a document was numbered: simulado | beta | produccion. Null for older rows.
        foreach (['comprobantes', 'guias_remision'] as $tabla) {
            Schema::table($tabla, fn (Blueprint $table) => $table->string('pse_entorno', 12)->nullable());
        }

        Schema::table('users', function (Blueprint $table) {
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['comprobantes', 'guias_remision'] as $tabla) {
            Schema::table($tabla, fn (Blueprint $table) => $table->dropColumn('pse_entorno'));
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['app_authentication_secret', 'app_authentication_recovery_codes']));
    }
};
