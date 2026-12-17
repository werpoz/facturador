<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->string('codigo_barras', 50)->nullable()->after('codigo');
            $table->string('ubicacion', 50)->nullable()->after('stock_minimo'); // Texto libre: A2-N3-P2
            $table->index(['empresa_id', 'codigo_barras']);
        });
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'codigo_barras']);
            $table->dropColumn(['codigo_barras', 'ubicacion']);
        });
    }
};
