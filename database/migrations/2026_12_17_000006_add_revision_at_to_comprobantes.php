<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            // Cuándo se dejó de reintentar solo porque necesita que una persona lo revise
            $table->timestamp('revision_at')->nullable()->after('alertado_at');
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', fn (Blueprint $table) => $table->dropColumn('revision_at'));
    }
};
