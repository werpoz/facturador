<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            // Un rechazado corregido apunta desde su copia: así el original deja de contar como pendiente.
            $table->foreignId('reemplaza_a_id')->nullable()->constrained('comprobantes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reemplaza_a_id');
        });
    }
};
