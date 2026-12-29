<?php

namespace App\Services\Pedidos;

use App\Enums\EstadoPedido;
use App\Enums\Moneda;
use App\Enums\Permiso;
use App\Enums\TipoComprobante;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\Empresa;
use App\Models\Pedido;
use App\Models\Producto;
use App\Services\Facturacion\CalculadoraTotales;
use App\Services\Facturacion\EmisionService;
use App\Services\Inventario\Reservas;
use App\Services\Inventario\StockService;
use App\Services\Ventas\AnticipoService;
use App\Services\Ventas\BorradorComprobante;
use App\Services\Ventas\LineasDocumento;
use App\Support\Permisos;
use App\Support\Secuencia;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PedidoService
{
    public function __construct(
        private CalculadoraTotales $calculadora,
        private LineasDocumento $armador,
        private BorradorComprobante $borrador,
        private Reservas $reservas,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  cliente_id, sucursal_id, moneda, observaciones
     * @param  array<int, array<string, mixed>>  $items
     */
    public function crear(Empresa $empresa, array $datos, array $items): Pedido
    {
        Permisos::exigir(Permiso::EmitirVentas, $empresa);

        $this->exigir($items !== [], 'items', 'Agrega al menos un ítem.');
        $this->exigir($empresa->clientes()->whereKey($datos['cliente_id'] ?? 0)->exists(), 'cliente_id', 'Selecciona un cliente.');

        $sucursalId = $datos['sucursal_id'] ?? null;
        $this->exigir(! $sucursalId || $empresa->sucursales()->whereKey($sucursalId)->exists(), 'sucursal_id', 'La sucursal no existe.');

        $lineas = $this->armador->armar($empresa, $items);

        return DB::transaction(fn () => $this->guardar($empresa, [
            'sucursal_id' => $sucursalId,
            'cliente_id' => $datos['cliente_id'],
            'moneda' => $datos['moneda'] ?? 'PEN',
            'observaciones' => $datos['observaciones'] ?? null,
        ], $lineas), attempts: 3);
    }

    /** The order takes the quoted lines as they are. */
    public function desdeCotizacion(Cotizacion $cotizacion): Pedido
    {
        $empresa = $cotizacion->empresa;
        Permisos::exigir(Permiso::EmitirVentas, $empresa);

        return DB::transaction(function () use ($empresa, $cotizacion) {
            $cot = Cotizacion::query()->lockForUpdate()->findOrFail($cotizacion->id);
            $this->exigir($cot->convertible(), 'cotizacion', "La {$cot->codigo} ya no se puede convertir.");
            $this->exigir(
                ! $cot->vencida() || Permisos::puede(Permiso::GestionarProductos, $empresa),
                'cotizacion',
                "La {$cot->codigo} está vencida: genera una nueva o pide a un administrador que la convierta.",
            );

            $lineas = $cot->items->map(fn ($item) => collect($item->getAttributes())->except(['id', 'cotizacion_id'])->all())->all();

            return $this->guardar($empresa, [
                'sucursal_id' => $cot->sucursal_id,
                'cliente_id' => $cot->cliente_id,
                'moneda' => $cot->moneda,
                'observaciones' => $cot->observaciones,
                'cotizacion_id' => $cot->id,
            ] + $cot->only(['op_gravadas', 'op_exoneradas', 'op_inafectas', 'op_gratuitas', 'igv_gratuitas', 'igv', 'total']), $lineas);
        }, attempts: 3);
    }

    /** Turns the whole order into a draft invoice or receipt, keeping its prices. */
    public function convertir(Pedido $pedido, TipoComprobante $tipo, int $serieId): Comprobante
    {
        $empresa = $pedido->empresa;
        Permisos::exigir(Permiso::EmitirVentas, $empresa);

        $serie = $this->borrador->serie($empresa, $tipo, $serieId);

        return DB::transaction(function () use ($empresa, $pedido, $serie) {
            $p = Pedido::query()->lockForUpdate()->findOrFail($pedido->id);
            $this->exigir($p->convertible(), 'pedido', "El {$p->codigo} ya no se puede convertir.");
            app(AnticipoService::class)->exigirTipo($p, $serie->tipo_comprobante);

            $comprobante = $this->borrador->crear($empresa, $p->cliente_id, $p->moneda, $serie, $p->items);
            $p->update(['comprobante_id' => $comprobante->id]);

            // Now that the order points to the draft, its advances can be deducted
            return app(EmisionService::class)->recalcular($comprobante);
        });
    }

    /** Releases whatever the order had set aside. */
    public function anular(Pedido $pedido): void
    {
        Permisos::exigir(Permiso::EmitirVentas, $pedido->empresa);

        DB::transaction(function () use ($pedido) {
            $p = Pedido::query()->lockForUpdate()->findOrFail($pedido->id);
            $this->exigir(! app(AnticipoService::class)->sostienePedido($p), 'pedido',
                'El pedido tiene anticipos vigentes: emite su nota de crédito (o elimina el borrador) antes de anularlo.');
            $this->exigir($p->anulable(), 'pedido', 'Solo se anula un pedido pendiente. Si tiene un borrador, elimínalo primero.');
            $p->update(['estado' => EstadoPedido::Anulado]);
        });
    }

    private function guardar(Empresa $empresa, array $datos, array $lineas): Pedido
    {
        $reserva = (bool) $empresa->fresh()->reservar_stock_pedidos;

        if ($reserva && $empresa->bloquear_venta_sin_stock) {
            $this->exigirDisponible($empresa, $lineas);
        }

        $datos['moneda'] = $datos['moneda'] instanceof Moneda ? $datos['moneda'] : Moneda::from($datos['moneda']);

        $pedido = Pedido::create($datos + [
            'empresa_id' => $empresa->id,
            'numero' => Secuencia::siguiente($empresa->id, 'pedido'),
            'fecha' => today(),
            'estado' => EstadoPedido::Pendiente,
            'reserva_stock' => $reserva,
            'user_id' => auth()->id(),
        ] + (isset($datos['total']) ? [] : $this->calculadora->calcularTotales($lineas)));

        $pedido->items()->createMany($lineas);

        return $pedido;
    }

    private function exigirDisponible(Empresa $empresa, array $lineas): void
    {
        $pedido = [];
        foreach ($lineas as $linea) {
            if ($id = $linea['producto_id']) {
                $pedido[$id] = ($pedido[$id] ?? BigDecimal::zero())->plus((string) $linea['cantidad']);
            }
        }

        // Locked in id order, like sales, so two orders cannot take the same units
        $productos = Producto::query()->where('empresa_id', $empresa->id)->whereIn('id', array_keys($pedido))
            ->where('controla_stock', true)->orderBy('id')->lockForUpdate()->get();
        $reservado = $this->reservas->cantidades($productos->modelKeys(), bloquear: true);

        $faltan = [];
        foreach ($productos as $p) {
            $disponible = BigDecimal::of($p->stock)->minus($reservado[$p->id] ?? 0);
            if ($pedido[$p->id]->isGreaterThan($disponible)) {
                $faltan[] = "No hay stock suficiente de \"{$p->descripcion}\": pides ".StockService::fmt($pedido[$p->id]).' y quedan '.StockService::fmt($disponible).'.';
            }
        }

        $this->exigir($faltan === [], 'items', implode(' ', $faltan));
    }

    private function exigir(bool $condicion, string $campo, string $mensaje): void
    {
        if (! $condicion) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }
    }
}
