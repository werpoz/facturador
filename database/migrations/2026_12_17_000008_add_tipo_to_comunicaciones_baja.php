<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comunicaciones_baja', function (Blueprint $table) {
            // baja = comunicación de baja (RA, facturas) · resumen = resumen diario con la boleta anulada (RC)
            $table->string('tipo', 10)->default('baja')->after('empresa_id');
        });
    }

    public function down(): void
    {
        Schema::table('comunicaciones_baja', fn (Blueprint $table) => $table->dropColumn('tipo'));
    }
};
