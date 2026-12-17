<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sucursales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('nombre', 100);
            $table->string('codigo_establecimiento', 4)->default('0000'); // Código de establecimiento anexo SUNAT
            $table->string('direccion')->nullable();
            $table->string('ubigeo', 6)->nullable();
            $table->string('departamento')->nullable();
            $table->string('provincia')->nullable();
            $table->string('distrito')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->unique(['empresa_id', 'codigo_establecimiento']);
        });

        Schema::table('series', function (Blueprint $table) {
            $table->foreignId('sucursal_id')->nullable()->after('empresa_id')->constrained('sucursales')->restrictOnDelete();
        });

        // Cada empresa existente recibe su sucursal principal con los datos fiscales que ya tenía
        // y todas sus series quedan amarradas a ella: nada cambia en lo que ya se emite.
        $ahora = now();
        foreach (DB::table('empresas')->get() as $e) {
            $id = DB::table('sucursales')->insertGetId([
                'empresa_id' => $e->id,
                'nombre' => 'Principal',
                'codigo_establecimiento' => '0000',
                'direccion' => $e->direccion,
                'ubigeo' => $e->ubigeo,
                'departamento' => $e->departamento,
                'provincia' => $e->provincia,
                'distrito' => $e->distrito,
                'activo' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
            DB::table('series')->where('empresa_id', $e->id)->update(['sucursal_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::table('series', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sucursal_id');
        });
        Schema::dropIfExists('sucursales');
    }
};
