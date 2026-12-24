<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            // Idempotency key of the point of sale; null for documents issued elsewhere
            $table->uuid('clave_venta')->nullable();
            $table->unique(['empresa_id', 'clave_venta']);
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropUnique(['empresa_id', 'clave_venta']);
            $table->dropColumn('clave_venta');
        });
    }
};
