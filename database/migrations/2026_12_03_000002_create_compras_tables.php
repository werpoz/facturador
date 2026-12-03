<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compras', function (Blueprint $table) {
            $table->id();
            // Registros financieros: no desaparecen al borrar la empresa ni el proveedor
            $table->foreignId('empresa_id')->constrained()->restrictOnDelete();
            $table->foreignId('proveedor_id')->constrained('proveedores')->restrictOnDelete();
            $table->string('tipo_documento', 2);   // Catálogo 10 (01 factura, 03 boleta…)
            $table->string('serie', 4);
            $table->string('numero', 8);            // sin ceros a la izquierda: "00000123" y "123" son el mismo
            $table->date('fecha_emision');
            $table->string('forma_pago', 10);
            $table->date('fecha_vencimiento')->nullable();
            $table->decimal('op_gravadas', 14, 2)->default(0);
            $table->decimal('op_exoneradas', 14, 2)->default(0);
            $table->decimal('op_inafectas', 14, 2)->default(0);
            $table->decimal('igv', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('pagado', 14, 2)->default(0);
            $table->decimal('saldo', 14, 2)->default(0);
            $table->string('estado', 10)->index();
            // true mientras está vigente, NULL al anularse: así el índice único deja volver a registrar
            // un documento que se anuló por error (los NULL no chocan en un índice único)
            $table->boolean('vigente')->nullable()->default(true);
            $table->string('observaciones', 500)->nullable();
            $table->timestamp('anulada_at')->nullable();
            $table->string('motivo_anulacion')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['empresa_id', 'proveedor_id', 'tipo_documento', 'serie', 'numero', 'vigente'], 'compras_documento_unico');
            $table->index(['empresa_id', 'fecha_emision']);
        });

        Schema::create('compra_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_id')->constrained()->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained()->restrictOnDelete();
            $table->string('descripcion');
            $table->decimal('cantidad', 14, 4);
            $table->decimal('costo_unitario', 22, 10);   // con IGV, tal como figura en el documento
            $table->decimal('valor_unitario', 22, 10);   // sin IGV
            $table->string('tipo_afectacion_igv', 2);
            $table->decimal('valor_compra', 14, 2);
            $table->decimal('igv', 14, 2);
            $table->decimal('total', 14, 2);
        });

        Schema::create('pagos_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->restrictOnDelete();
            $table->foreignId('compra_id')->constrained()->restrictOnDelete();
            $table->date('fecha');
            $table->string('medio', 20);
            $table->decimal('monto', 14, 2);
            $table->string('referencia')->nullable();    // n.° de operación, voucher…
            $table->timestamp('anulado_at')->nullable(); // solo al anular la compra
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('movimientos_stock', function (Blueprint $table) {
            $table->foreignId('compra_id')->nullable()->after('comprobante_id')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('movimientos_stock', function (Blueprint $table) {
            $table->dropConstrainedForeignId('compra_id');
        });
        Schema::dropIfExists('pagos_compra');
        Schema::dropIfExists('compra_items');
        Schema::dropIfExists('compras');
    }
};
