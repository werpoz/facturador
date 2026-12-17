<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guias_remision', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('serie_id')->constrained('series');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('comprobante_id')->nullable()->constrained('comprobantes')->nullOnDelete();

            $table->string('serie', 4);
            $table->unsignedInteger('correlativo')->nullable();
            $table->date('fecha_emision');
            $table->date('fecha_inicio_traslado');
            $table->string('estado', 20)->default('borrador');

            $table->string('motivo', 2);
            $table->string('motivo_descripcion')->nullable();
            $table->string('modalidad', 2);
            $table->decimal('peso_bruto', 12, 3);
            $table->string('unidad_peso', 3)->default('KGM');

            $table->string('destinatario_tipo_documento', 1);
            $table->string('destinatario_numero_documento', 15);
            $table->string('destinatario_razon_social');

            // Transporte público: quién lleva los bienes
            $table->string('transportista_ruc', 11)->nullable();
            $table->string('transportista_razon_social')->nullable();
            // Transporte privado: vehículo y conductor propios
            $table->string('vehiculo_placa', 10)->nullable();
            $table->string('conductor_tipo_documento', 1)->nullable();
            $table->string('conductor_numero_documento', 15)->nullable();
            $table->string('conductor_nombres')->nullable();
            $table->string('conductor_apellidos')->nullable();
            $table->string('conductor_licencia', 20)->nullable();

            $table->string('partida_ubigeo', 6);
            $table->string('partida_direccion');
            $table->string('llegada_ubigeo', 6);
            $table->string('llegada_direccion');

            // Resultado del envío (igual que en los comprobantes)
            $table->string('sunat_codigo')->nullable();
            $table->text('sunat_mensaje')->nullable();
            $table->string('hash')->nullable();
            $table->unsignedInteger('intentos_envio')->default(0);
            $table->timestamp('enviado_at')->nullable();
            $table->timestamp('alertado_at')->nullable();
            $table->timestamp('revision_at')->nullable();
            $table->timestamp('emitido_at')->nullable();
            $table->timestamps();

            $table->unique(['serie_id', 'correlativo']);
            $table->index(['empresa_id', 'estado']);
        });

        Schema::create('guia_remision_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('guia_remision_id')->constrained('guias_remision')->cascadeOnDelete();
            $table->foreignId('producto_id')->nullable()->constrained('productos')->nullOnDelete();
            $table->string('codigo')->nullable();
            $table->string('descripcion');
            $table->string('unidad_medida', 3)->default('NIU');
            $table->decimal('cantidad', 12, 3);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guia_remision_items');
        Schema::dropIfExists('guias_remision');
    }
};
