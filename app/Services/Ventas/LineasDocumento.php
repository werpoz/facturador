<?php

namespace App\Services\Ventas;

use App\Enums\Permiso;
use App\Enums\TipoAfectacionIgv;
use App\Enums\UnidadMedida;
use App\Models\CotizacionItem;
use App\Models\Empresa;
use App\Services\Facturacion\CalculadoraTotales;
use App\Support\Permisos;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Line rules shared by quotes and orders. */
class LineasDocumento
{
    public function __construct(private CalculadoraTotales $calculadora) {}

    /**
     * Validates each line and computes its amounts on the server. Without permission to manage
     * products, prices come from the catalog or from the agreed lines (a still-valid quote).
     *
     * @param  Collection<int, CotizacionItem>|null  $acordados
     */
    public function armar(Empresa $empresa, array $items, ?Collection $acordados = null): array
    {
        $precioLibre = Permisos::puede(Permiso::GestionarProductos, $empresa);
        $productos = $empresa->productos()->whereIn('id', array_filter(array_column($items, 'producto_id')))->get()->keyBy('id');

        return collect(array_values($items))->map(function (array $item, int $orden) use ($precioLibre, $productos, $acordados) {
            $codigo = $item['codigo'] ?? null;
            $productoId = ((int) ($item['producto_id'] ?? 0)) ?: null;
            $producto = $productos->get($productoId);
            $this->exigir(! $productoId || $producto !== null, 'items', 'Uno de los productos no existe.');

            $descripcion = trim((string) ($item['descripcion'] ?? ''));
            $this->exigir($descripcion !== '', 'items', 'Cada ítem necesita una descripción.');

            $unidad = $item['unidad_medida'] ?? UnidadMedida::Unidad;
            $unidad = $unidad instanceof UnidadMedida ? $unidad : UnidadMedida::from($unidad);
            $afectacion = $item['tipo_afectacion_igv'] ?? TipoAfectacionIgv::Gravado;
            $afectacion = $afectacion instanceof TipoAfectacionIgv ? $afectacion : TipoAfectacionIgv::from($afectacion);

            $cantidad = $this->numero($item['cantidad'] ?? 0);
            $precio = $this->numero($item['precio_unitario'] ?? 0);

            $this->exigir(BigDecimal::of($cantidad)->isGreaterThan(0), 'items', "La cantidad de \"{$descripcion}\" debe ser mayor a cero.");
            $this->exigir(
                $unidad->permiteFracciones() || BigDecimal::of($cantidad)->isEqualTo(BigDecimal::of($cantidad)->toScale(0, RoundingMode::Down)),
                'items',
                "\"{$descripcion}\" se vende por {$unidad->getLabel()}: la cantidad debe ser un número entero.",
            );
            $this->exigir(BigDecimal::of($precio)->isGreaterThan(0), 'items', "\"{$descripcion}\" tiene precio cero.");

            $delOrigen = $acordados !== null
                && $acordados->contains(fn ($i) => $i->mismoPrecio($productoId, $descripcion, $unidad, $precio, $afectacion));

            if (! $precioLibre && ! $delOrigen) {
                $this->exigir(
                    $producto !== null && $producto->activo
                        && $producto->unidad_medida === $unidad
                        && $producto->tipo_afectacion_igv === $afectacion
                        && BigDecimal::of($producto->precioConIgv())->isEqualTo($precio),
                    'items',
                    "El precio o la unidad de \"{$descripcion}\" no coincide con el catálogo. Tu usuario no puede modificarlo.",
                );
                // Same rule as invoices: the catalog decides the wording
                [$descripcion, $codigo] = [$producto->descripcion, $producto->codigo];
            }

            return [
                'producto_id' => $productoId,
                'codigo' => $codigo ?? $producto?->codigo,
                'descripcion' => $descripcion,
                'unidad_medida' => $unidad,
                'tipo_afectacion_igv' => $afectacion,
                'cantidad' => $cantidad,
                'orden' => $orden,
            ] + $this->calculadora->calcularItem($cantidad, $precio, $afectacion);
        })->all();
    }

    private function numero(mixed $valor): string
    {
        $v = str_replace(',', '.', trim((string) $valor));

        return is_numeric($v) ? $v : '0';
    }

    private function exigir(bool $condicion, string $campo, string $mensaje): void
    {
        if (! $condicion) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }
    }
}
