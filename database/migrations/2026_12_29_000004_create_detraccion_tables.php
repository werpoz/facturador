<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SUNAT catalogue 54: the same for every company, maintained by the platform
        Schema::create('detraccion_codigos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 3)->unique();
            $table->string('descripcion');
            $table->decimal('porcentaje', 6, 3);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // Starting values from unofficial sources: to be confirmed by the accountant
        DB::table('detraccion_codigos')->insert(array_map(
            fn (array $row) => ['codigo' => $row[0], 'descripcion' => $row[1], 'porcentaje' => $row[2], 'created_at' => now(), 'updated_at' => now()],
            [
                ['019', 'Arrendamiento de bienes', '10'],
                ['022', 'Otros servicios empresariales', '12'],
                ['037', 'Demás servicios gravados con el IGV', '12'],
            ],
        ));

        Schema::table('empresas', function (Blueprint $table) {
            $table->string('cuenta_detraccion', 30)->nullable();
        });

        Schema::table('productos', function (Blueprint $table) {
            $table->string('detraccion_codigo', 3)->nullable();
        });

        Schema::table('comprobantes', function (Blueprint $table) {
            $table->boolean('sujeto_detraccion')->default(false);
            $table->string('detraccion_omitida_motivo')->nullable();
            $table->string('detraccion_codigo', 3)->nullable();
            $table->decimal('detraccion_porcentaje', 6, 3)->nullable();
            $table->string('detraccion_cuenta', 30)->nullable();
            // Always soles, whole: what the client deposits at Banco de la Nación
            $table->decimal('detraccion_monto', 14, 2)->default(0);
            // The same deduction in the document currency: total minus this is what the issuer collects
            $table->decimal('detraccion_retenido', 14, 2)->default(0);
            $table->decimal('tipo_cambio', 8, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropColumn([
                'sujeto_detraccion', 'detraccion_omitida_motivo', 'detraccion_codigo', 'detraccion_porcentaje',
                'detraccion_cuenta', 'detraccion_monto', 'detraccion_retenido', 'tipo_cambio',
            ]);
        });
        Schema::table('productos', fn (Blueprint $table) => $table->dropColumn('detraccion_codigo'));
        Schema::table('empresas', fn (Blueprint $table) => $table->dropColumn('cuenta_detraccion'));
        Schema::dropIfExists('detraccion_codigos');
    }
};
