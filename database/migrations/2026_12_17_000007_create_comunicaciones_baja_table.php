<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comunicaciones_baja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('comprobante_id')->constrained('comprobantes')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('identificador', 30);          // RA-20261217-00001
            $table->date('fecha_generacion');
            $table->string('motivo', 250);
            $table->string('estado', 20)->default('pendiente');
            $table->text('sunat_mensaje')->nullable();
            $table->unsignedSmallInteger('intentos')->default(0);
            $table->timestamp('enviado_at')->nullable();  // cuando SUNAT/OSE ya la recibió; falta su respuesta
            $table->timestamps();

            $table->unique(['empresa_id', 'identificador']);
            $table->index(['comprobante_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comunicaciones_baja');
    }
};
