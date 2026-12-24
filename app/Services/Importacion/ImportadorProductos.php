<?php

namespace App\Services\Importacion;

use App\Enums\Permiso;
use App\Enums\TipoAfectacionIgv;
use App\Enums\UnidadMedida;
use App\Models\Empresa;
use App\Models\Producto;

class ImportadorProductos extends Importador
{
    protected function permiso(): Permiso
    {
        return Permiso::GestionarProductos;
    }

    protected function obligatorias(): array
    {
        return ['descripcion', 'precio_venta'];
    }

    public function plantilla(): array
    {
        return [
            'cabecera' => ['codigo', 'codigo_barras', 'descripcion', 'precio_venta', 'afectacion', 'unidad', 'stock', 'stock_minimo'],
            'ejemplo' => ['P001', '', 'Cuaderno A4 (borra esta fila)', '11.80', 'gravado', 'NIU', '25', '5'],
        ];
    }

    protected function existentes(Empresa $empresa): array
    {
        return $empresa->productos()->get(['codigo', 'descripcion'])
            ->map(fn (Producto $p) => $this->clave($p->codigo, $p->descripcion))->all();
    }

    private function clave(?string $codigo, string $descripcion): string
    {
        return filled($codigo) ? 'c:'.mb_strtolower($codigo) : 'd:'.mb_strtolower($descripcion);
    }

    protected function preparar(array $fila, array &$errores): ?array
    {
        $descripcion = $this->largo($fila, 'descripcion', 255, $errores);
        if ($descripcion === null) {
            $errores[] = 'Falta la descripción.';
        }
        $codigo = $this->largo($fila, 'codigo', 30, $errores);
        $barras = $this->largo($fila, 'codigo_barras', 50, $errores);

        $precio = $this->numero($fila['precio_venta'] ?? '');
        if ($precio === null) {
            $errores[] = 'precio_venta debe ser un número (lo que paga el cliente).';
        }

        $afectacion = match (mb_strtolower($fila['afectacion'] ?? '')) {
            '', 'gravado', '10' => TipoAfectacionIgv::Gravado,
            'exonerado', '20' => TipoAfectacionIgv::Exonerado,
            'inafecto', '30' => TipoAfectacionIgv::Inafecto,
            default => null,
        };
        if ($afectacion === null) {
            $errores[] = 'afectacion debe ser gravado, exonerado o inafecto.';
        }

        $unidad = UnidadMedida::tryFrom(mb_strtoupper(($fila['unidad'] ?? '') ?: UnidadMedida::Unidad->value));
        if ($unidad === null) {
            $errores[] = 'unidad no reconocida (NIU, ZZ, KGM, LTR, MTR, BX, DZN, GLL, HUR).';
        }

        $stocks = [];
        foreach (['stock', 'stock_minimo'] as $campo) {
            if (($fila[$campo] ?? '') !== '' && ($stocks[$campo] = $this->numero($fila[$campo])) === null) {
                $errores[] = "{$campo} debe ser un número.";
            }
        }

        if ($errores) {
            return null;
        }

        return [$this->clave($codigo, $descripcion), [
            'codigo' => $codigo,
            'codigo_barras' => $barras,
            'descripcion' => $descripcion,
            'precio_unitario' => Producto::quitarIgv($precio, $afectacion),
            'tipo_afectacion_igv' => $afectacion,
            'unidad_medida' => $unidad,
            'activo' => true,
            'controla_stock' => isset($stocks['stock']), // no stock given: not tracked
            'stock' => $stocks['stock'] ?? 0,
            'stock_minimo' => $stocks['stock_minimo'] ?? null,
        ]];
    }

    protected function crear(Empresa $empresa, array $datos): void
    {
        $empresa->productos()->create($datos);
    }
}
