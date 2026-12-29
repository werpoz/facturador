<?php

namespace App\Services\Ventas;

use App\Enums\EstadoComprobante;
use App\Enums\MedioPago;
use App\Enums\Moneda;
use App\Enums\TipoComprobante;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\User;
use App\Services\Facturacion\CalculadoraTotales;
use App\Services\Facturacion\EmisionService;
use App\Services\Plataforma\ControlPlan;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Venta del POS en un solo paso: crea el comprobante, lo emite y registra el pago,
 * todo dentro de una transacción. Si algo falla (regla SUNAT, permiso, monto insuficiente)
 * no queda nada a medias: ni borradores sueltos, ni números consumidos, ni pagos huérfanos.
 */
class VentaRapidaService
{
    public function __construct(
        private CalculadoraTotales $calculadora,
        private EmisionService $emision,
    ) {}

    /**
     * @param  array<int, array{producto_id:int, cantidad:string|int|float}>  $carrito
     */
    public function registrar(
        Empresa $empresa,
        TipoComprobante $tipo,
        ?int $clienteId,
        array $carrito,
        MedioPago $medio,
        string|int|float|null $recibido = null,
        ?User $usuario = null,
        ?string $totalEsperado = null,
        ?int $sucursalId = null,
        ?string $claveVenta = null,
    ): Comprobante {
        if ($carrito === []) {
            throw ValidationException::withMessages(['carrito' => 'Agrega al menos un producto.']);
        }
        if ($tipo->esNota()) {
            throw ValidationException::withMessages(['tipo' => 'En el punto de venta solo se emiten boletas y facturas.']);
        }

        $cliente = $clienteId ? $empresa->clientes()->find($clienteId) : null;
        if (! $cliente) {
            throw ValidationException::withMessages(['cliente' => 'Selecciona un cliente.']);
        }

        // Se emite desde la serie de la sucursal elegida; sin elegir, desde la primera serie activa del tipo
        $sucursal = $sucursalId ? $empresa->sucursales()->where('activo', true)->find($sucursalId) : null;
        if ($sucursalId && ! $sucursal) {
            throw ValidationException::withMessages(['sucursal' => 'La sucursal elegida no existe o está desactivada.']);
        }

        $serie = $empresa->series()->where('tipo_comprobante', $tipo)->where('activo', true)
            ->when($sucursal, fn ($q) => $q->where('sucursal_id', $sucursal->id))
            ->orderBy('serie')->first();
        if (! $serie) {
            $donde = $sucursal ? " en la sucursal {$sucursal->nombre}" : '';
            throw ValidationException::withMessages(['serie' => "No hay una serie activa para {$tipo->getLabel()}{$donde}."]);
        }

        // Descripción y PRECIO se toman siempre de la base de datos, nunca del navegador:
        // el vendedor no puede alterar precios desde el punto de venta.
        $productos = $empresa->productos()->where('activo', true)
            ->whereIn('id', array_column($carrito, 'producto_id'))->get()->keyBy('id');

        $items = [];
        foreach (array_values($carrito) as $orden => $linea) {
            $producto = $productos->get($linea['producto_id']);
            if (! $producto) {
                throw ValidationException::withMessages(['carrito' => 'Uno de los productos ya no está disponible. Quítalo y vuelve a intentar.']);
            }

            $cantidad = $this->numero($linea['cantidad']);
            if (BigDecimal::of($cantidad)->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages(['carrito' => "La cantidad de \"{$producto->descripcion}\" debe ser mayor a cero."]);
            }

            $items[] = [
                'producto_id' => $producto->id,
                'codigo' => $producto->codigo,
                'descripcion' => $producto->descripcion,
                'unidad_medida' => $producto->unidad_medida,
                'tipo_afectacion_igv' => $producto->tipo_afectacion_igv,
                'cantidad' => $cantidad,
                'orden' => $orden,
            ] + $this->calculadora->calcularItem($cantidad, $producto->precioConIgv(), $producto->tipo_afectacion_igv);
        }

        $total = BigDecimal::of($this->calculadora->calcularTotales($items)['total']);

        // Si un precio cambió mientras el cajero armaba la venta, no se cobra un monto distinto al que vio
        if ($totalEsperado !== null && ! $total->isEqualTo($this->numero($totalEsperado))) {
            throw ValidationException::withMessages([
                'carrito' => 'Los precios cambiaron mientras armabas la venta. El total ahora es S/ '.$total->toScale(2).'. Revisa y vuelve a cobrar.',
            ]);
        }

        return DB::transaction(function () use ($empresa, $tipo, $cliente, $serie, $items, $medio, $recibido, $usuario, $claveVenta) {
            // Primero la suscripción (ver ControlPlan::bloquear)
            app(ControlPlan::class)->bloquear($empresa->id);

            // Bloqueos de escritura AL INICIO y siempre en el mismo orden (serie, luego productos por id).
            // Sin esto, insertar los ítems toma un bloqueo de lectura sobre el producto y la serie que
            // después hay que convertir en uno de escritura (para descontar stock y asignar el número):
            // dos ventas simultáneas se bloquean entre sí (deadlock). Verificado con MariaDB y 8 procesos.
            Serie::query()->whereKey($serie->id)->lockForUpdate()->first();
            Producto::query()->whereIn('id', array_column($items, 'producto_id'))->orderBy('id')->lockForUpdate()->get(['id']);

            $comprobante = $empresa->comprobantes()->create([
                'cliente_id' => $cliente->id,
                'serie_id' => $serie->id,
                'tipo_comprobante' => $tipo,
                'serie' => $serie->serie,
                'fecha_emision' => today(),
                'moneda' => Moneda::Soles,
                'forma_pago' => 'Contado',
                'estado' => EstadoComprobante::Borrador,
                'user_id' => $usuario?->id,
                'clave_venta' => $claveVenta, // unique: the same sale cannot be saved twice
            ]);
            $comprobante->items()->createMany($items);

            // Aquí se aplican permisos y reglas SUNAT; si fallan, la excepción revierte todo
            $comprobante = $this->emision->emitir($comprobante);

            // On a detracted invoice the client deposits part at Banco de la Nación: only the rest is collected here
            $aCobrar = BigDecimal::of($comprobante->netoACobrar());
            $montoRecibido = null;
            $vuelto = null;
            if ($medio->calculaVuelto()) {
                $montoRecibido = filled($recibido) ? BigDecimal::of($this->numero($recibido)) : $aCobrar;
                if ($montoRecibido->isLessThan($aCobrar)) {
                    throw ValidationException::withMessages(['recibido' => 'El monto recibido es menor al total de la venta.']);
                }
                $vuelto = $montoRecibido->minus($aCobrar);
            }

            $comprobante->venta()->firstOrFail()->pagos()->create([
                'empresa_id' => $empresa->id,
                'medio' => $medio,
                'monto' => (string) $aCobrar->toScale(2),
                'recibido' => $montoRecibido ? (string) $montoRecibido->toScale(2) : null,
                'vuelto' => $vuelto ? (string) $vuelto->toScale(2) : null,
                'user_id' => $usuario?->id,
            ]);

            return $comprobante;
        }, attempts: 3); // si aun así la base detecta un bloqueo, se reintenta sola
    }

    private function numero(mixed $valor): string
    {
        $v = str_replace(',', '.', trim((string) $valor));

        return is_numeric($v) ? $v : '0';
    }
}
