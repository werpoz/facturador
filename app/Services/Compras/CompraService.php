<?php

namespace App\Services\Compras;

use App\Enums\EstadoCompra;
use App\Enums\FormaPagoCompra;
use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Enums\TipoAfectacionIgv;
use App\Enums\TipoDocumentoCompra;
use App\Enums\TipoMovimientoStock;
use App\Models\Bitacora;
use App\Models\Compra;
use App\Models\Empresa;
use App\Models\PagoCompra;
use App\Models\Producto;
use App\Services\Facturacion\CalculadoraTotales;
use App\Services\Inventario\StockService;
use App\Support\Permisos;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;

/**
 * Compras a proveedores. Reglas que garantiza:
 * - Todo o nada: si algo falla no queda compra, ni ítems, ni stock sumado, ni pago.
 * - Los montos se calculan aquí (mismo criterio que las ventas: el costo se ingresa con IGV).
 * - Contado nace pagada; crédito queda en cuentas por pagar con su vencimiento.
 */
class CompraService
{
    /** Afectaciones que puede traer una compra (las gratuitas no generan deuda ni costo) */
    private const AFECTACIONES = ['10', '20', '30'];

    public function __construct(
        private readonly StockService $stock,
        private readonly CalculadoraTotales $calculadora,
    ) {}

    /** @param array<string, mixed> $datos */
    public function registrar(Empresa $empresa, array $datos): Compra
    {
        Permisos::exigir(Permiso::GestionarCompras, $empresa, 'No tienes permiso para registrar compras.');

        $datos = $this->validar($empresa, $datos);

        $guardar = function () use ($empresa, $datos) {
            if ($this->documentoYaRegistrado($empresa, $datos)) {
                throw ValidationException::withMessages(['numero' => 'Este documento del proveedor ya está registrado.']);
            }

            // Bloquear los productos primero y en orden: si no, la llave foránea de los ítems toma un bloqueo
            // compartido y dos compras simultáneas se traban entre sí al sumar el stock (MySQL)
            $productos = Producto::query()->whereIn('id', array_column($datos['items'], 'producto_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $items = array_map(function (array $item) use ($productos) {
                $calculo = $this->calculadora->calcularItem($item['cantidad'], $item['costo_unitario'], $item['tipo_afectacion_igv']);

                return [
                    'producto_id' => (int) $item['producto_id'],
                    'descripcion' => $productos[$item['producto_id']]->descripcion,
                    'cantidad' => (string) BigDecimal::of($item['cantidad'])->toScale(4, RoundingMode::HalfUp),
                    'costo_unitario' => $calculo['precio_unitario'],
                    'valor_unitario' => $calculo['valor_unitario'],
                    'tipo_afectacion_igv' => $item['tipo_afectacion_igv'],
                    'valor_compra' => $calculo['valor_venta'],
                    'igv' => $calculo['igv'],
                    'total' => $calculo['total'],
                    // lo que pide calcularTotales()
                    'valor_venta' => $calculo['valor_venta'],
                ];
            }, $datos['items']);

            $totales = $this->calculadora->calcularTotales($items);
            $contado = $datos['forma_pago'] === FormaPagoCompra::Contado->value;
            $gratis = BigDecimal::of($totales['total'])->isZero(); // bonificación: no genera deuda ni pago
            $sinDeuda = $contado || $gratis;

            $compra = $empresa->compras()->create([
                'proveedor_id' => $datos['proveedor_id'],
                'tipo_documento' => $datos['tipo_documento'],
                'serie' => $datos['serie'],
                'numero' => $datos['numero'],
                'fecha_emision' => $datos['fecha_emision'],
                'forma_pago' => $datos['forma_pago'],
                'fecha_vencimiento' => $contado ? null : $datos['fecha_vencimiento'],
                'op_gravadas' => $totales['op_gravadas'],
                'op_exoneradas' => $totales['op_exoneradas'],
                'op_inafectas' => $totales['op_inafectas'],
                'igv' => $totales['igv'],
                'total' => $totales['total'],
                'pagado' => $contado ? $totales['total'] : '0',
                'saldo' => $sinDeuda ? '0' : $totales['total'],
                'estado' => $sinDeuda ? EstadoCompra::Pagada : EstadoCompra::Pendiente,
                'observaciones' => $datos['observaciones'] ?? null,
                'user_id' => auth()->id(),
            ]);

            foreach ($items as $item) {
                unset($item['valor_venta']);
                $compra->items()->create($item);
            }

            if ($contado && ! $gratis) {
                $compra->pagos()->create([
                    'empresa_id' => $empresa->id,
                    'fecha' => $datos['fecha_emision'],
                    'medio' => $datos['medio_pago'],
                    'monto' => $totales['total'],
                    'referencia' => $datos['referencia_pago'] ?? null,
                    'user_id' => auth()->id(),
                ]);
            }

            $this->sumarStock($compra, $productos);

            Bitacora::registrar('registró', 'Registró '.$compra->etiquetaBitacora().' por S/ '.$compra->total, $compra);

            return $compra->load('items');
        };

        try {
            return DB::transaction($guardar, attempts: 3);
        } catch (UniqueConstraintViolationException) { // otra persona registró el mismo documento a la vez
            throw ValidationException::withMessages(['numero' => 'Este documento del proveedor ya está registrado.']);
        }
    }

    /**
     * Registra un pago al proveedor por una compra a crédito y actualiza lo que falta pagar.
     *
     * @param  array{fecha?:mixed, medio?:mixed, monto?:mixed, referencia?:?string}  $datos
     */
    public function registrarPago(Compra $compra, array $datos): Compra
    {
        Permisos::exigir(Permiso::GestionarCompras, $compra->empresa, 'No tienes permiso para registrar pagos a proveedores.');

        if (($datos['medio'] ?? null) instanceof \BackedEnum) {
            $datos['medio'] = $datos['medio']->value;
        }

        $datos['monto'] = self::comoTexto($datos['monto'] ?? null);

        $validator = Validator::make($datos, [
            'fecha' => ['required', 'date', 'after_or_equal:'.$compra->fecha_emision->toDateString(), 'before_or_equal:today'],
            'medio' => ['required', new Enum(MedioPago::class)],
            'monto' => ['required', 'numeric', 'gt:0'],
            'referencia' => ['nullable', 'string', 'max:255'],
        ], [
            'fecha.after_or_equal' => 'El pago no puede ser anterior a la fecha de la compra.',
            'fecha.before_or_equal' => 'La fecha del pago no puede ser futura.',
            'monto.gt' => 'El monto debe ser mayor a cero.',
        ]);
        $validator->validate();

        return DB::transaction(function () use ($compra, $datos) {
            $compra = Compra::query()->lockForUpdate()->findOrFail($compra->id);

            if (! in_array($compra->estado, EstadoCompra::conSaldo(), true)) {
                throw ValidationException::withMessages(['compra' => $compra->estado === EstadoCompra::Anulada
                    ? 'La compra está anulada.'
                    : 'La compra no tiene saldo pendiente.']);
            }

            $monto = BigDecimal::of($datos['monto'])->toScale(2, RoundingMode::HalfUp);
            $saldo = BigDecimal::of($compra->saldo);
            if (! $monto->isPositive()) { // 0.001 pasa "gt:0" pero se registraría como 0.00
                throw ValidationException::withMessages(['monto' => 'El monto debe ser de al menos S/ 0.01.']);
            }
            if ($monto->isGreaterThan($saldo)) {
                throw ValidationException::withMessages(['monto' => "El pago supera lo que falta pagar (S/ {$saldo})."]);
            }

            $pago = $compra->pagos()->create([
                'empresa_id' => $compra->empresa_id,
                'fecha' => $datos['fecha'],
                'medio' => $datos['medio'],
                'monto' => (string) $monto,
                'referencia' => $datos['referencia'] ?? null,
                'user_id' => auth()->id(),
            ]);

            $nuevoSaldo = $saldo->minus($monto);
            $compra->update([
                'pagado' => (string) BigDecimal::of($compra->pagado)->plus($monto),
                'saldo' => (string) $nuevoSaldo,
                'estado' => $nuevoSaldo->isZero() ? EstadoCompra::Pagada : EstadoCompra::Parcial,
            ]);

            Bitacora::registrar('pagó', "Pagó S/ {$monto} ({$pago->medio->getLabel()}) de la ".$compra->etiquetaBitacora(), $compra);

            return $compra;
        }, attempts: 3);
    }

    /** Voids a mistyped payment of a credit purchase: the amount is owed to the supplier again. */
    public function anularPago(PagoCompra $pago): void
    {
        Permisos::exigir(Permiso::GestionarCompras, $pago->empresa, 'No tienes permiso para anular pagos a proveedores.');

        DB::transaction(function () use ($pago) {
            $compra = Compra::query()->lockForUpdate()->findOrFail($pago->compra_id);
            $pago = PagoCompra::query()->findOrFail($pago->id);

            if ($pago->anulado_at !== null) {
                throw ValidationException::withMessages(['pago' => 'El pago ya está anulado.']);
            }
            if ($compra->forma_pago !== FormaPagoCompra::Credito) {
                throw ValidationException::withMessages(['pago' => 'El pago de una compra al contado solo se anula junto con la compra.']);
            }

            $pago->update(['anulado_at' => now()]);
            $pagado = BigDecimal::of($compra->pagado)->minus($pago->monto);
            $compra->update([
                'pagado' => (string) $pagado->toScale(2),
                'saldo' => (string) BigDecimal::of($compra->saldo)->plus($pago->monto)->toScale(2),
                'estado' => $pagado->isZero() ? EstadoCompra::Pendiente : EstadoCompra::Parcial,
            ]);

            Bitacora::registrar('anuló', "Anuló un pago de S/ {$pago->monto} de la ".$compra->etiquetaBitacora(), $compra);
        }, attempts: 3);
    }

    /**
     * Anula una compra registrada por error: retira del stock lo que sumó y deja de ser deuda.
     * Solo sin pagos hechos después (los de una compra al contado se anulan con ella).
     */
    public function anular(Compra $compra, string $motivo): Compra
    {
        Permisos::exigir(Permiso::GestionarCompras, $compra->empresa, 'No tienes permiso para anular compras.');

        if (trim($motivo) === '') {
            throw ValidationException::withMessages(['motivo' => 'Indica por qué se anula la compra.']);
        }

        return DB::transaction(function () use ($compra, $motivo) {
            $compra = Compra::query()->lockForUpdate()->findOrFail($compra->id);

            if ($compra->estado === EstadoCompra::Anulada) {
                throw ValidationException::withMessages(['compra' => 'La compra ya está anulada.']);
            }
            if ($compra->forma_pago === FormaPagoCompra::Credito && $compra->pagos()->whereNull('anulado_at')->exists()) {
                throw ValidationException::withMessages(['compra' => 'La compra ya tiene pagos registrados al proveedor; no se puede anular.']);
            }

            // Retirar exactamente lo que esta compra sumó (neto de su kardex), en orden de producto para evitar bloqueos cruzados
            $netos = $compra->movimientosStock()
                ->selectRaw('producto_id, sum(cantidad) as neto')
                ->groupBy('producto_id')
                ->orderBy('producto_id')
                ->pluck('neto', 'producto_id');

            foreach ($netos as $productoId => $neto) {
                $neto = BigDecimal::of((string) $neto)->toScale(4, RoundingMode::HalfUp); // SQLite suma en float
                if ($neto->isPositive()) {
                    $this->stock->mover((int) $productoId, $neto->negated(), TipoMovimientoStock::AnulacionCompra,
                        motivo: "Se anuló la compra {$compra->documento}", exigirDisponible: true, compra: $compra);
                }
            }

            $compra->pagos()->whereNull('anulado_at')->update(['anulado_at' => now()]);
            $compra->update([
                'estado' => EstadoCompra::Anulada,
                'vigente' => null,
                'pagado' => '0',
                'saldo' => '0',
                'anulada_at' => now(),
                'motivo_anulacion' => mb_substr(trim($motivo), 0, 255),
            ]);

            Bitacora::registrar('anuló', 'Anuló '.$compra->etiquetaBitacora().': '.trim($motivo), $compra);

            return $compra;
        }, attempts: 3);
    }

    /**
     * Los campos numéricos del panel llegan como float y BigDecimal los recortaría (33.3 → 33):
     * se convierten a texto antes de calcular.
     */
    private static function comoTexto(mixed $valor): mixed
    {
        return is_float($valor) ? (string) $valor : $valor;
    }

    /** @param Collection<int, Producto> $productos */
    private function sumarStock(Compra $compra, $productos): void
    {
        $porProducto = [];
        foreach ($compra->items as $item) {
            if ($productos[$item->producto_id]->controla_stock) {
                $porProducto[$item->producto_id] = ($porProducto[$item->producto_id] ?? BigDecimal::zero())
                    ->plus(BigDecimal::of($item->cantidad));
            }
        }
        ksort($porProducto); // mismo orden que las ventas: evita bloqueos cruzados

        foreach ($porProducto as $productoId => $cantidad) {
            $this->stock->mover($productoId, $cantidad, TipoMovimientoStock::Compra,
                motivo: "Compra {$compra->documento}", compra: $compra);
        }
    }

    private function documentoYaRegistrado(Empresa $empresa, array $datos): bool
    {
        return $empresa->compras()
            ->where('proveedor_id', $datos['proveedor_id'])
            ->where('tipo_documento', $datos['tipo_documento'])
            ->where('serie', $datos['serie'])
            ->where('numero', $datos['numero'])
            ->where('vigente', true)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function validar(Empresa $empresa, array $datos): array
    {
        // El formulario entrega enums; la API, strings
        foreach (['tipo_documento', 'forma_pago', 'medio_pago'] as $campo) {
            if (($datos[$campo] ?? null) instanceof \BackedEnum) {
                $datos[$campo] = $datos[$campo]->value;
            }
        }
        $datos['serie'] = mb_strtoupper(trim((string) ($datos['serie'] ?? '')));
        // "00000123" y "123" son el mismo número de documento
        $numero = trim((string) ($datos['numero'] ?? ''));
        $datos['numero'] = ctype_digit($numero) ? (ltrim($numero, '0') ?: '0') : $numero;
        $datos['items'] = array_map(function ($item) {
            $afectacion = $item['tipo_afectacion_igv'] ?? null;
            $item['tipo_afectacion_igv'] = $afectacion instanceof TipoAfectacionIgv ? $afectacion->value : (string) $afectacion;
            foreach (['cantidad', 'costo_unitario'] as $campo) {
                $item[$campo] = self::comoTexto($item[$campo] ?? null);
            }

            return $item;
        }, array_values($datos['items'] ?? []));

        $credito = ($datos['forma_pago'] ?? null) === FormaPagoCompra::Credito->value;

        $validator = Validator::make($datos, [
            'proveedor_id' => ['required', 'integer', Rule::exists('proveedores', 'id')->where('empresa_id', $empresa->id)],
            'tipo_documento' => ['required', new Enum(TipoDocumentoCompra::class)],
            'serie' => ['required', 'alpha_num', 'max:4'],
            'numero' => ['required', 'digits_between:1,8'],
            'fecha_emision' => ['required', 'date', 'before_or_equal:today'],
            'forma_pago' => ['required', new Enum(FormaPagoCompra::class)],
            'fecha_vencimiento' => $credito ? ['required', 'date', 'after_or_equal:fecha_emision'] : ['nullable'],
            'medio_pago' => $credito ? ['nullable'] : ['required', new Enum(MedioPago::class)],
            'referencia_pago' => ['nullable', 'string', 'max:255'],
            'observaciones' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.producto_id' => ['required', 'integer', Rule::exists('productos', 'id')->where('empresa_id', $empresa->id)],
            'items.*.cantidad' => ['required', 'numeric', 'min:0.0001', 'max:9999999999'],
            'items.*.costo_unitario' => ['required', 'numeric', 'gte:0', 'max:9999999999'],
            'items.*.tipo_afectacion_igv' => ['required', Rule::in(self::AFECTACIONES)],
        ], [
            'fecha_vencimiento.required' => 'Una compra a crédito necesita fecha de vencimiento.',
            'fecha_vencimiento.after_or_equal' => 'El vencimiento no puede ser anterior a la fecha del documento.',
            'medio_pago.required' => 'Indica cómo se pagó la compra al contado.',
            'items.required' => 'Agrega al menos un producto.',
            'items.min' => 'Agrega al menos un producto.',
            'fecha_emision.before_or_equal' => 'La fecha del documento no puede ser futura.',
        ]);

        if ($validator->fails()) {
            // Los errores de cada línea se reportan juntos en "items"
            $errores = [];
            foreach ($validator->errors()->messages() as $campo => $mensajes) {
                $clave = str_starts_with($campo, 'items.') ? 'items' : $campo;
                $errores[$clave] = array_merge($errores[$clave] ?? [], $mensajes);
            }
            throw ValidationException::withMessages($errores);
        }

        return $datos;
    }
}
