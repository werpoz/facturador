<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->boolean('es_anticipo')->default(false);
            $table->foreignId('pedido_anticipo_id')->nullable()->constrained('pedidos')->nullOnDelete();
            // Already subtracted from total: what the advances covered, tax included
            $table->decimal('total_anticipos', 14, 2)->default(0);
        });

        // An advance counts as used only while the document that deducts it is issued and standing
        Schema::create('anticipo_aplicaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comprobante_id')->constrained('comprobantes')->cascadeOnDelete();
            $table->foreignId('anticipo_id')->constrained('comprobantes')->cascadeOnDelete();
            $table->string('tipo_afectacion_igv', 2);
            $table->decimal('valor', 14, 2);
            $table->decimal('igv', 14, 2);
            $table->decimal('total', 14, 2);
            $table->timestamps();

            $table->unique(['comprobante_id', 'anticipo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('anticipo_aplicaciones');
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pedido_anticipo_id');
            $table->dropColumn(['es_anticipo', 'total_anticipos']);
        });
    }
};
