<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos_suscripcion', function (Blueprint $table) {
            $table->date('vence_anterior')->nullable(); // expiry before this payment extended it
            $table->timestamp('anulado_at')->nullable();
            $table->string('anulado_motivo')->nullable();
        });

        Schema::table('suscripciones', function (Blueprint $table) {
            $table->string('aviso_cobro')->nullable(); // last billing reminder sent: "expiry:stage"
        });
    }

    public function down(): void
    {
        Schema::table('pagos_suscripcion', function (Blueprint $table) {
            $table->dropColumn(['vence_anterior', 'anulado_at', 'anulado_motivo']);
        });

        Schema::table('suscripciones', function (Blueprint $table) {
            $table->dropColumn('aviso_cobro');
        });
    }
};
