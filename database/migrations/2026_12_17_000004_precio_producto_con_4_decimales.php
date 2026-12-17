<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** El precio base (sin IGV) admite 4 decimales: así "100.00 con IGV" se guarda como 84.7458 y vuelve a 100.00 sin perder centavos. */
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->decimal('precio_unitario', 14, 4)->change();
        });
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->decimal('precio_unitario', 14, 2)->change();
        });
    }
};
