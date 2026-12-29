<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Payments can now be recorded after the sale: when it was paid, its operation number and voiding.
        Schema::table('pagos', function (Blueprint $table) {
            $table->date('fecha')->nullable()->after('monto'); // null on point of sale payments: created_at
            $table->string('referencia')->nullable()->after('fecha');
            $table->timestamp('anulado_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pagos', function (Blueprint $table) {
            $table->dropColumn(['fecha', 'referencia', 'anulado_at']);
        });
    }
};
