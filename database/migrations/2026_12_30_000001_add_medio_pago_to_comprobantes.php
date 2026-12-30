<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How a cash document was paid. Empty on credit documents, notes and everything issued before. */
    public function up(): void
    {
        Schema::table('comprobantes', fn (Blueprint $table) => $table->string('medio_pago', 20)->nullable()->after('forma_pago'));
    }

    public function down(): void
    {
        Schema::table('comprobantes', fn (Blueprint $table) => $table->dropColumn('medio_pago'));
    }
};
