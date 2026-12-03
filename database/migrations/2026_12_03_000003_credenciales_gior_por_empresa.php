<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gior no entrega un token fijo: entrega a cada cuenta un usuario y una contraseña, con los que se
 * pide un token que vence a los 2 minutos. El antiguo "pse_token" nunca sirvió para Gior y se elimina.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('pse_usuario', 100)->nullable()->after('pse_entorno');
            $table->text('pse_password')->nullable()->after('pse_usuario'); // cifrada por el modelo
        });
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('pse_token');
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->text('pse_token')->nullable()->after('pse_entorno');
        });
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['pse_usuario', 'pse_password']);
        });
    }
};
