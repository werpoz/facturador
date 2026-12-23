<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A quote is an offer: it never reaches SUNAT, stock or the cash register.
        Schema::create('cotizaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->foreignId('cliente_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->date('fecha');
            $table->date('valida_hasta');
            $table->string('moneda', 3)->default('PEN');
            foreach (['op_gravadas', 'op_exoneradas', 'op_inafectas', 'op_gratuitas', 'igv_gratuitas', 'igv', 'total'] as $monto) {
                $table->decimal($monto, 14, 2)->default(0);
            }
            $table->string('estado')->default('pendiente');
            $table->foreignId('basada_en_id')->nullable()->constrained('cotizaciones')->nullOnDelete();
            // Set once converted; deleting that draft frees the quote again
            $table->foreignId('comprobante_id')->nullable()->unique()->constrained('comprobantes')->nullOnDelete();
            $table->string('observaciones', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['empresa_id', 'numero']);
            $table->index(['empresa_id', 'fecha']);
        });

        Schema::create('cotizacion_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cotizacion_id')->constrained('cotizaciones')->cascadeOnDelete();
            $table->foreignId('producto_id')->nullable()->constrained()->nullOnDelete();
            $table->string('codigo', 30)->nullable();
            $table->string('descripcion');
            $table->string('unidad_medida', 3)->default('NIU');
            $table->decimal('cantidad', 14, 4);
            $table->decimal('precio_unitario', 14, 4);
            $table->decimal('valor_unitario', 20, 10);
            $table->decimal('valor_referencial', 20, 10)->nullable();
            $table->string('tipo_afectacion_igv', 2)->default('10');
            $table->decimal('valor_venta', 14, 2);
            $table->decimal('igv', 14, 2);
            $table->decimal('total', 14, 2);
            $table->unsignedSmallInteger('orden')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cotizacion_items');
        Schema::dropIfExists('cotizaciones');
    }
};
