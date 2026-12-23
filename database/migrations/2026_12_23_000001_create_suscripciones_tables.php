<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planes', function (Blueprint $table) {
            $table->id();
            $table->string('nombre')->unique();
            $table->unsignedInteger('limite_documentos')->nullable(); // null = unlimited
            $table->unsignedInteger('limite_usuarios')->nullable();
            $table->decimal('precio', 10, 2)->default(0);
            $table->decimal('precio_excedente', 10, 4)->default(0); // per extra document
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // Values are copied from the plan so each client can have custom ones
        Schema::create('suscripciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained('planes')->nullOnDelete();
            $table->unsignedInteger('limite_documentos')->nullable();
            $table->unsignedInteger('limite_usuarios')->nullable();
            $table->decimal('precio', 10, 2)->default(0);
            $table->decimal('precio_excedente', 10, 4)->default(0);
            $table->string('al_exceder')->default('bloquear'); // bloquear | cobrar
            $table->date('inicio');
            $table->date('vence');
            $table->timestamps();
        });

        Schema::create('pagos_suscripcion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('suscripcion_id')->constrained('suscripciones')->cascadeOnDelete();
            $table->date('fecha');
            $table->decimal('monto', 10, 2);
            $table->unsignedSmallInteger('meses')->default(0); // 0 = does not extend (e.g. excess)
            $table->string('nota')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos_suscripcion');
        Schema::dropIfExists('suscripciones');
        Schema::dropIfExists('planes');
    }
};
