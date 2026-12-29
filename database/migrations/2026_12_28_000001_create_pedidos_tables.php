<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->boolean('reservar_stock_pedidos')->default(false)->after('bloquear_venta_sin_stock');
        });

        // An order is a commitment to sell: it may reserve stock, but never writes the kardex.
        Schema::create('pedidos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->foreignId('cliente_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->date('fecha');
            $table->string('moneda', 3)->default('PEN');
            foreach (['op_gravadas', 'op_exoneradas', 'op_inafectas', 'op_gratuitas', 'igv_gratuitas', 'igv', 'total'] as $monto) {
                $table->decimal($monto, 14, 2)->default(0);
            }
            $table->string('estado')->default('pendiente');
            // Company setting at the moment the order was taken
            $table->boolean('reserva_stock')->default(false);
            $table->foreignId('cotizacion_id')->nullable()->constrained('cotizaciones')->nullOnDelete();
            // Set once converted; deleting that draft frees the order again
            $table->foreignId('comprobante_id')->nullable()->unique()->constrained('comprobantes')->nullOnDelete();
            $table->string('observaciones', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['empresa_id', 'numero']);
            $table->index(['empresa_id', 'estado']);
        });

        Schema::create('pedido_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_id')->constrained('pedidos')->cascadeOnDelete();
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
        Schema::dropIfExists('pedido_items');
        Schema::dropIfExists('pedidos');
        Schema::table('empresas', fn (Blueprint $table) => $table->dropColumn('reservar_stock_pedidos'));
    }
};
