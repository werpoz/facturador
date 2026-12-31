<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoComprobante;
use App\Enums\MotivoNotaCredito;
use App\Enums\Permiso;
use App\Enums\TipoAfectacionIgv;
use App\Enums\TipoComprobante;
use App\Enums\TipoDocumentoIdentidad;
use App\Events\ComprobanteAceptado;
use App\Exceptions\DocumentoNoVerificable;
use App\Jobs\EnviarComprobanteJob;
use App\Models\Bitacora;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\Cuota;
use App\Models\Empresa;
use App\Models\GuiaRemision;
use App\Models\LogEnvio;
use App\Models\Pago;
use App\Models\Producto;
use App\Models\Venta;
use App\Services\Inventario\StockService;
use App\Services\Plataforma\ControlPlan;
use App\Services\Ventas\AnticipoService;
use App\Services\Ventas\VentaService;
use App\Support\Permisos;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmisionService
{
    /** Intentos automáticos de envío antes de pedir que una persona lo revise (6 por tanda de la cola × 2). */
    public const MAX_INTENTOS = 12;

    public function __construct(private CalculadoraTotales $calculadora) {}

    /** Recalcula en el servidor los montos de cada ítem y del comprobante (nunca confiar en el navegador). */
    public function recalcular(Comprobante $comprobante): Comprobante
    {
        return DB::transaction(function () use ($comprobante) {
            $items = [];

            foreach ($comprobante->items()->get() as $item) {
                $calculo = $this->calculadora->calcularItem(
                    $item->cantidad,
                    $item->precio_unitario,
                    $item->tipo_afectacion_igv,
                );
                $item->update($calculo);
                $items[] = ['tipo_afectacion_igv' => $item->tipo_afectacion_igv] + $calculo;
            }

            app(AnticipoService::class)->sincronizar($comprobante);
            $comprobante->update($this->descontarAnticipos($comprobante, $this->calculadora->calcularTotales($items)));
            $comprobante->update(app(DetraccionService::class)->calcular($comprobante, $comprobante->items()->get()));
            $this->ordenarCuotas($comprobante);

            return $comprobante->refresh();
        });
    }

    /**
     * The advances come off the taxable base, the IGV and the total: what is left is what the client pays.
     *
     * @param  array<string, string>  $totales
     * @return array<string, string>
     */
    private function descontarAnticipos(Comprobante $comprobante, array $totales): array
    {
        $aplicados = $comprobante->anticiposAplicados()->get();
        $resta = fn (string $monto, BigDecimal $menos) => (string) BigDecimal::of($monto)->minus($menos)->toScale(2);
        $suma = fn ($filas, string $campo) => $filas->reduce(fn (BigDecimal $s, $a) => $s->plus($a->{$campo}), BigDecimal::zero());

        foreach ($aplicados->groupBy(fn ($a) => $a->tipo_afectacion_igv->value) as $tipo => $filas) {
            $campo = match (TipoAfectacionIgv::from((string) $tipo)) {
                TipoAfectacionIgv::Gravado => 'op_gravadas',
                TipoAfectacionIgv::Exonerado => 'op_exoneradas',
                default => 'op_inafectas',
            };
            $totales[$campo] = $resta($totales[$campo], $suma($filas, 'valor'));
        }
        $totales['igv'] = $resta($totales['igv'], $suma($aplicados, 'igv'));
        $totales['total'] = $resta($totales['total'], $suma($aplicados, 'total'));
        $totales['total_anticipos'] = (string) $suma($aplicados, 'total')->toScale(2);

        return $totales;
    }

    /** Instalments only exist on credit sales, and the last one is the due date of the document. */
    private function ordenarCuotas(Comprobante $comprobante): void
    {
        if ($comprobante->forma_pago !== 'Credito' || $comprobante->tipo_comprobante->esNota()) {
            $comprobante->cuotas()->get()->each->delete();

            return;
        }

        if ($ultima = $comprobante->cuotas()->reorder()->orderByDesc('fecha')->first()) {
            $comprobante->update(['fecha_vencimiento' => $ultima->fecha]);
        }
    }

    /** Valida reglas SUNAT, asigna correlativo y manda el comprobante a la cola de envío. */
    public function emitir(Comprobante $comprobante): Comprobante
    {
        // Quién puede emitir qué (las notas de crédito/débito son la vía típica de fraude)
        $permiso = $comprobante->tipo_comprobante->esNota() ? Permiso::EmitirNotas : Permiso::EmitirVentas;
        $mensaje = $comprobante->tipo_comprobante->esNota()
            ? 'Solo un administrador puede emitir notas de crédito o débito (anulaciones, devoluciones y descuentos).'
            : 'Tu usuario no tiene permiso para emitir comprobantes.';

        // Retrying a numbered document is allowed even when the subscription is read-only
        if ($comprobante->correlativo === null) {
            Permisos::exigir($permiso, $comprobante->empresa, $mensaje);
        } elseif (! Permisos::puedePorRol($permiso, $comprobante->empresa)) {
            throw ValidationException::withMessages(['permiso' => $mensaje]);
        }

        // Todo ocurre con la fila del comprobante BLOQUEADA y leída de nuevo de la base:
        //  - dos clics (o dos usuarios) no pueden emitir el mismo borrador dos veces;
        //  - nadie puede editarlo entre la validación y la numeración;
        //  - si la base reintenta por un bloqueo, cada intento parte de datos frescos
        //    (nunca reutiliza un número de un intento anterior que se deshizo).
        $anticipos = app(AnticipoService::class);
        $pedidos = $anticipos->pedidosImplicados($comprobante);

        $emitido = DB::transaction(function () use ($comprobante, $anticipos, $pedidos) {
            app(ControlPlan::class)->bloquear($comprobante->empresa_id); // primero: ver ControlPlan::bloquear
            $anticipos->bloquearPedidos($pedidos); // enseguida, por la misma razón

            /** @var Comprobante $c */
            $c = Comprobante::query()->lockForUpdate()->findOrFail($comprobante->id);

            if (! $c->estado->puedeEnviarse()) {
                throw ValidationException::withMessages([
                    'estado' => "El comprobante está en estado {$c->estado->getLabel()} y no puede enviarse.",
                ]);
            }

            // Notas: se bloquea también el comprobante que modifican, para que dos notas
            // simultáneas no acrediten (ni devuelvan mercadería) más de lo que corresponde.
            if ($c->comprobante_referencia_id) {
                Comprobante::query()->lockForUpdate()->find($c->comprobante_referencia_id);
            }

            $primeraVez = $c->correlativo === null;

            // Un "Reintentar" manual da otra tanda completa de intentos
            if (! $primeraVez) {
                $c->forceFill(['intentos_envio' => 0, 'revision_at' => null]);
            }

            if ($primeraVez) {
                // A credit note voids or reduces a sale: never held back by the subscription
                if ($c->tipo_comprobante !== TipoComprobante::NotaCredito) {
                    app(ControlPlan::class)->exigirPuedeEmitir($c->empresa);
                }
                $this->recalcular($c); // en un reintento ya está congelado: no se recalcula
            }
            $this->validar($c);
            $this->validarConexion($c);

            if ($primeraVez) {
                $cliente = $c->cliente;
                $c->forceFill([
                    'correlativo' => $c->serieRelacion->siguienteCorrelativo(),
                    'emitido_at' => now(),
                    // Se fija AHORA con qué proveedor se emitió; no cambia aunque la empresa cambie después
                    'simulado' => $c->empresa->usaSimulador(),
                    'pse_entorno' => $c->empresa->entornoDeEmision(),
                    'cliente_tipo_documento' => $cliente->tipo_documento,
                    'cliente_numero_documento' => $cliente->numero_documento,
                    'cliente_razon_social' => $cliente->razon_social,
                    'cliente_direccion' => $cliente->direccion,
                ]);
            }

            $c->estado = EstadoComprobante::Pendiente;
            $c->save();

            if ($primeraVez) {
                $this->registrarCobroAlContado($c);
            }

            return $c;
        }, attempts: 3);

        ControlPlan::olvidar();

        Bitacora::registrar('emitió', 'Emitió '.$emitido->etiquetaBitacora().' por '.$emitido->total, $emitido);

        EnviarComprobanteJob::dispatch($emitido->id)->afterCommit();

        return $comprobante->refresh();
    }

    /**
     * A cash document that says how it was paid puts that money in the cash register.
     * The point of sale leaves medio_pago empty: it records its own payment with the change given.
     */
    private function registrarCobroAlContado(Comprobante $c): void
    {
        if ($c->tipo_comprobante->esNota()) {
            return;
        }
        $contado = $c->forma_pago === 'Contado';
        $anterior = null;

        // The corrected copy of a rejected document takes over its automatic payment: the amount, the
        // method or the payment terms may have changed. Collections recorded by hand are never touched.
        if ($c->reemplaza_a_id) {
            if ($contado && $c->medio_pago === null) {
                return;
            }
            $automaticos = $c->venta->pagos()->whereNull('anulado_at')->whereNull('fecha');
            $anterior = (clone $automaticos)->oldest('id')->first();
            $automaticos->update(['anulado_at' => now()]);
        }

        if (! $contado || $c->medio_pago === null) {
            return;
        }
        $pendiente = BigDecimal::of($c->netoACobrar())->minus($c->venta->pagos()->whereNull('anulado_at')->get()
            ->reduce(fn (BigDecimal $suma, Pago $pago) => $suma->plus($pago->monto), BigDecimal::zero()));
        if (! $pendiente->isPositive()) {
            return;
        }

        $pago = $c->venta->pagos()->make([
            'empresa_id' => $c->empresa_id,
            'medio' => $c->medio_pago,
            'monto' => (string) $pendiente->toScale(2),
            // The money was received by whoever collected it first, on that day
            'user_id' => $anterior?->user_id ?? auth()->id(),
        ]);
        if ($anterior) {
            $pago->created_at = $anterior->created_at;
        }
        $pago->save();
    }

    /**
     * Ejecuta el envío real (lo llama el Job). Devuelve null si no había nada que enviar.
     *
     * El resultado y TODOS sus efectos (devolver stock si lo rechazan, actualizar la venta)
     * se guardan en una sola transacción: o queda todo, o no queda nada y se reintenta.
     */
    public function enviar(Comprobante $comprobante): ?RespuestaPse
    {
        $comprobante->refresh();

        if (! in_array($comprobante->estado, [EstadoComprobante::Pendiente, EstadoComprobante::Error], true)) {
            return null; // ya tiene un resultado definitivo: no se reenvía
        }

        // Un comprobante numerado con el simulador jamás se envía a un PSE real, y al revés
        if ($comprobante->simulado !== $comprobante->empresa->usaSimulador()) {
            $this->pedirRevision($comprobante, $comprobante->simulado
                ? 'Se numeró con el simulador y la empresa ya usa un proveedor real. Emite un comprobante nuevo.'
                : 'Se numeró con un proveedor real y la empresa está en modo simulador. Vuelve a configurar el proveedor y pulsa Reintentar.');

            return null;
        }

        if ($motivo = $comprobante->empresa->cambioDeEntorno($comprobante->pse_entorno)) {
            $this->pedirRevision($comprobante, $motivo);

            return null;
        }

        // Ya agotó los intentos automáticos: no se insiste hasta que una persona lo revise
        if ($comprobante->revision_at !== null) {
            return null;
        }

        $provider = $this->provider($comprobante->empresa);
        $comprobante->increment('intentos_envio');

        try {
            $respuesta = $provider->enviar($comprobante);
        } catch (\Throwable $e) {
            DB::transaction(function () use ($comprobante, $provider, $e) {
                LogEnvio::create([
                    'comprobante_id' => $comprobante->id,
                    'accion' => 'enviar',
                    'proveedor' => $provider->nombre(),
                    'response' => ['error' => mb_substr($e->getMessage(), 0, 2000)],
                    'exitoso' => false,
                ]);
                $comprobante->update([
                    'estado' => EstadoComprobante::Error,
                    'sunat_mensaje' => mb_substr('Error de comunicación: '.$e->getMessage(), 0, 1000),
                ]);
            });

            // Reintentar no arregla un número que el proveedor tiene con otro contenido: va directo a revisión
            if ($e instanceof DocumentoNoVerificable) {
                $this->pedirRevision($comprobante->refresh(), $e->getMessage());
            } elseif ($comprobante->refresh()->intentos_envio >= self::MAX_INTENTOS) {
                $this->pedirRevision($comprobante, "Falló {$comprobante->intentos_envio} veces: ".mb_substr($e->getMessage(), 0, 300));
            }

            throw $e;
        }

        DB::transaction(function () use ($comprobante, $provider, $respuesta) {
            LogEnvio::create([
                'comprobante_id' => $comprobante->id,
                'accion' => 'enviar',
                'proveedor' => $provider->nombre(),
                'http_status' => $respuesta->httpStatus,
                'request' => $respuesta->request,
                'response' => $respuesta->response,
                'exitoso' => $respuesta->exitoso(),
            ]);

            $comprobante->update([
                'estado' => $respuesta->estado,
                'sunat_codigo' => $respuesta->codigo,
                'sunat_mensaje' => $respuesta->mensaje,
                'hash' => $respuesta->hash,
                'enlace_pdf' => $respuesta->enlacePdf,
                'enlace_xml' => $respuesta->enlaceXml,
                'enlace_cdr' => $respuesta->enlaceCdr,
                'enviado_at' => now(),
            ]);
        });

        if ($respuesta->exitoso()) {
            ComprobanteAceptado::dispatch($comprobante);
        }

        if ($respuesta->estado === EstadoComprobante::Rechazado) {
            AvisoComprobante::enviar(
                $comprobante->refresh(),
                "{$comprobante->numero}: SUNAT lo rechazó",
                ($respuesta->mensaje ?: 'Sin detalle.').' Corrígelo con «Corregir y volver a emitir».',
            );
        }

        return $respuesta;
    }

    /** Deja de reintentar solo: queda en Error con el motivo a la vista y se avisa una única vez. */
    private function pedirRevision(Comprobante $comprobante, string $motivo): void
    {
        if ($comprobante->revision_at !== null) {
            return;
        }

        $comprobante->update([
            'estado' => EstadoComprobante::Error,
            'sunat_mensaje' => mb_substr('Requiere revisión: '.$motivo, 0, 1000),
            'revision_at' => now(),
        ]);

        AvisoComprobante::enviar($comprobante, "{$comprobante->numero}: requiere revisión", $motivo.' Revísalo y pulsa «Reintentar».');
    }

    public function provider(Empresa $empresa): PseProvider
    {
        $nombre = $empresa->pse_proveedor ?: config('facturacion.proveedor_defecto');
        $clase = config("facturacion.proveedores.{$nombre}")
            ?? throw new \InvalidArgumentException("Proveedor PSE desconocido: {$nombre}");

        return app($clase);
    }

    /**
     * Protecciones sobre el proveedor de pruebas ("simulado"), que NO envía nada a SUNAT:
     *  - no se puede usar en un servidor de producción;
     *  - no se puede mezclar con comprobantes reales: antes de emitir de verdad
     *    hay que borrar los datos de prueba (así la numeración real empieza limpia).
     */
    public function validarConexion(Comprobante $c): void
    {
        $empresa = $c->empresa;

        if ($empresa->usaSimulador()) {
            if (! config('facturacion.permitir_simulador')) {
                throw ValidationException::withMessages([
                    'pse' => 'La empresa no tiene configurada la conexión con el PSE. Configúrala en "Datos de la empresa" antes de emitir.',
                ]);
            }

            return;
        }

        if ($this->pruebasImpidenEmitir($empresa)) {
            throw ValidationException::withMessages([
                'pse' => 'Esta empresa todavía tiene comprobantes de prueba. Bórralos en "Datos de la empresa" antes de emitir comprobantes reales.',
            ]);
        }
    }

    /** Simulated documents never mix with a real provider; demo ones must go before production. */
    public function pruebasImpidenEmitir(Empresa $empresa): bool
    {
        $entornos = $empresa->entornoDeEmision() === 'produccion' ? ['simulado', 'beta'] : ['simulado'];

        return $this->dePrueba(Comprobante::query(), $empresa, $entornos)->exists()
            || $this->dePrueba(GuiaRemision::query(), $empresa, $entornos)->exists();
    }

    public function tieneDatosDePrueba(Empresa $empresa): bool
    {
        return $this->dePrueba(Comprobante::query(), $empresa)->exists()
            || $this->dePrueba(GuiaRemision::query(), $empresa)->exists();
    }

    /** Documents numbered with the simulator or in the PSE demo environment. */
    private function dePrueba(Builder $query, Empresa $empresa, array $entornos = ['simulado', 'beta']): Builder
    {
        return $query->where('empresa_id', $empresa->id)->where(function (Builder $q) use ($entornos) {
            $q->whereIn('pse_entorno', $entornos);
            if ($q->getModel() instanceof Comprobante) {
                $q->orWhere('simulado', true);
            }
        });
    }

    /**
     * Elimina todo lo emitido con el simulador o en modo demo y devuelve cada serie al último número REAL.
     * Es la única operación que puede borrar comprobantes con número, y queda en la bitácora.
     */
    public function borrarDatosDePrueba(Empresa $empresa): int
    {
        Permisos::exigir(Permiso::GestionarEmpresa, $empresa);

        return DB::transaction(function () use ($empresa) {
            $cantidad = Comprobante::sinProteccion(function () use ($empresa) {
                $simulados = $this->dePrueba(Comprobante::query(), $empresa);
                $ids = $simulados->pluck('id');

                // Notas reales nunca pueden colgar de un comprobante de prueba, pero por seguridad:
                Comprobante::query()->whereIn('comprobante_referencia_id', $ids)->whereNotIn('id', $ids)
                    ->update(['comprobante_referencia_id' => null]);

                // Lo que las pruebas "vendieron" vuelve al inventario
                app(StockService::class)->olvidarComprobantes($ids);

                $ventas = Comprobante::query()->whereIn('id', $ids)->pluck('venta_id')->filter()->unique();
                Comprobante::query()->whereIn('id', $ids)->delete(); // los ítems y logs caen en cascada

                foreach (Venta::query()->whereIn('id', $ventas)->get() as $venta) {
                    app(VentaService::class)->recalcular($venta);
                }

                return $ids->count();
            });

            // Mass delete on purpose: the model forbids deleting a numbered guide one by one
            $cantidad += $this->dePrueba(GuiaRemision::query(), $empresa)->delete();

            foreach ($empresa->series as $serie) {
                $modelo = $serie->tipo_comprobante === TipoComprobante::Guia ? GuiaRemision::class : Comprobante::class;
                $ultimoReal = (int) $modelo::query()->where('serie_id', $serie->id)->max('correlativo');
                $serie->forceFill(['correlativo' => $ultimoReal])->saveQuietly();
            }

            Bitacora::registrar('eliminó', "Borró {$cantidad} documentos de prueba y reinició la numeración", $empresa);

            return $cantidad;
        });
    }

    /** Reglas de negocio y de SUNAT que se revisan antes de enviar. */
    public function validar(Comprobante $c): void
    {
        $c->loadMissing(['empresa', 'cliente', 'items', 'serieRelacion', 'referencia']);
        $errores = [];
        $tipo = $c->tipo_comprobante;

        // ── Pertenencia: todo debe ser de la misma empresa ──
        if ($c->cliente->empresa_id !== $c->empresa_id) {
            $errores['cliente_id'] = 'El cliente no pertenece a esta empresa.';
        }
        if ($c->serieRelacion->empresa_id !== $c->empresa_id) {
            $errores['serie_id'] = 'La serie no pertenece a esta empresa.';
        }
        if ($c->referencia && $c->referencia->empresa_id !== $c->empresa_id) {
            $errores['comprobante_referencia_id'] = 'El comprobante de referencia no pertenece a esta empresa.';
        }

        // ── Régimen tributario: el Nuevo RUS solo emite boletas (y notas de boletas) ──
        if (! $c->empresa->permiteFacturas()
            && ($tipo === TipoComprobante::Factura || str_starts_with($c->serie, 'F'))) {
            $errores['tipo_comprobante'] = 'Tu empresa está en el Nuevo RUS: solo puede emitir boletas de venta, no facturas.';
        }

        // ── Serie ──
        if ($c->serieRelacion->tipo_comprobante !== $tipo) {
            $errores['serie_id'] = 'La serie no corresponde al tipo de comprobante.';
        } elseif (! $c->serieRelacion->activo && ! $c->correlativo) {
            $errores['serie_id'] = "La serie {$c->serie} está desactivada.";
        }

        // ── Fechas ──
        $dias = (int) config('facturacion.dias_maximos_envio', 3);
        if ($c->fecha_emision->isAfter(today())) {
            $errores['fecha_emision'] = 'La fecha de emisión no puede ser futura.';
        } elseif (! $c->correlativo && $c->fecha_emision->lt(today()->subDays($dias))) {
            // Solo para borradores: si se guardó hace días hay que actualizar la fecha antes de emitir
            $errores['fecha_emision'] = "La fecha de emisión no puede tener más de {$dias} días de antigüedad. Actualízala antes de emitir.";
        }

        // Only for new documents: issued ones with a single due date can still be resent
        if ($c->forma_pago === 'Credito' && ! $tipo->esNota() && $c->correlativo === null && $c->cuotas->isEmpty()) {
            $errores['cuotas'] = 'Las ventas al crédito requieren al menos una cuota con importe y fecha.';
        } elseif ($c->forma_pago === 'Credito' && ! $tipo->esNota()) {
            if (! $c->fecha_vencimiento) {
                $errores['fecha_vencimiento'] = 'Las ventas al crédito requieren fecha de vencimiento.';
            } elseif (! $c->fecha_vencimiento->isAfter($c->fecha_emision)) {
                $errores['fecha_vencimiento'] = 'La fecha de vencimiento debe ser posterior a la de emisión.';
            }
        }

        if ($c->forma_pago === 'Credito' && ! $tipo->esNota() && $c->cuotas->isNotEmpty()) {
            $suma = $c->cuotas->reduce(fn (BigDecimal $total, Cuota $cuota) => $total->plus($cuota->monto), BigDecimal::zero());

            if ($c->cuotas->contains(fn (Cuota $cuota) => BigDecimal::of($cuota->monto)->isLessThanOrEqualTo(0))) {
                $errores['cuotas'] = 'Cada cuota debe tener un importe mayor a cero.';
            } elseif ($c->cuotas->contains(fn (Cuota $cuota) => ! $cuota->fecha->isAfter($c->fecha_emision))) {
                $errores['cuotas'] = 'Cada cuota debe vencer después de la fecha de emisión.';
            } elseif (! $suma->isEqualTo($c->netoACobrar())) {
                $errores['cuotas'] = $c->sujeto_detraccion
                    ? "Las cuotas suman {$suma->toScale(2)} y el neto a pagar (total menos detracción) es {$c->netoACobrar()}."
                    : "Las cuotas suman {$suma->toScale(2)} y el total es {$c->total}.";
            }
        }

        // Only when numbering it: afterwards the advances are frozen with the document
        if (! $c->correlativo && ! $tipo->esNota()) {
            $errores += app(AnticipoService::class)->errores($c);
            $errores += app(DetraccionService::class)->errores($c);
        }

        // ── Ítems ──
        if ($c->items->isEmpty()) {
            $errores['items'] = 'El comprobante debe tener al menos un ítem.';
        }
        foreach ($c->items as $item) {
            if (BigDecimal::of($item->cantidad)->isLessThanOrEqualTo(0)) {
                $errores['items'] = "La cantidad de \"{$item->descripcion}\" debe ser mayor a cero.";
            } elseif (! $item->tipo_afectacion_igv->esGratuito() && BigDecimal::of($item->precio_unitario)->isLessThanOrEqualTo(0)) {
                $errores['items'] = "\"{$item->descripcion}\" tiene precio cero. Si es un regalo, márcalo como Gratuito.";
            }
        }

        // ── Cantidades enteras en lo que se vende por unidad ──
        // (0.01 laptops a S/ 2,499 saldrían en S/ 24.99: una forma de vender por debajo del precio)
        foreach ($c->items as $item) {
            $cantidad = BigDecimal::of($item->cantidad);
            if (! $item->unidad_medida->permiteFracciones() && ! $cantidad->isEqualTo($cantidad->toScale(0, RoundingMode::Down))) {
                $errores['items'] = "\"{$item->descripcion}\" se vende por {$item->unidad_medida->getLabel()}: la cantidad debe ser un número entero.";
            }
        }

        // ── Quien no puede gestionar productos tampoco puede alterar precios al facturar ──
        // (An advance is a free amount, already limited by its order)
        if (! $c->correlativo && ! $tipo->esNota() && ! $c->es_anticipo && ! Permisos::puede(Permiso::GestionarProductos, $c->empresa)) {
            if ($problema = $this->itemsFueraDeCatalogo($c)) {
                $errores['items'] = $problema;
            }
        }

        // ── Stock (solo si la empresa decidió no vender sin existencias) ──
        if (! $c->correlativo && $c->empresa->bloquear_venta_sin_stock) {
            if ($faltan = app(StockService::class)->faltantes($c)) {
                $errores['items'] = implode(' ', $faltan);
            }
        }

        // ── Cliente según tipo de comprobante ──
        $doc = $c->cliente->tipo_documento;
        $esDeFactura = $tipo === TipoComprobante::Factura
            || ($tipo->esNota() && str_starts_with($c->serie, 'F'));

        if ($esDeFactura && $doc !== TipoDocumentoIdentidad::Ruc) {
            $errores['cliente_id'] = $tipo === TipoComprobante::Factura
                ? 'Una factura solo puede emitirse a un cliente con RUC.'
                : 'Una nota de una factura solo puede emitirse a un cliente con RUC.';
        }

        if ($tipo === TipoComprobante::Boleta
            && $doc === TipoDocumentoIdentidad::SinDocumento
            && BigDecimal::of($c->total)->isGreaterThan(config('facturacion.boleta_monto_identificacion'))) {
            $errores['cliente_id'] = 'Las boletas mayores a S/ 700 deben identificar al cliente (DNI u otro documento).';
        }

        // ── Notas de crédito / débito ──
        if ($tipo->esNota()) {
            $ref = $c->referencia;

            if (! $ref) {
                $errores['comprobante_referencia_id'] = 'La nota debe referenciar un comprobante.';
            } elseif (! in_array($ref->tipo_comprobante, [TipoComprobante::Factura, TipoComprobante::Boleta], true)) {
                $errores['comprobante_referencia_id'] = 'Solo se pueden emitir notas sobre facturas o boletas.';
            } elseif (! in_array($ref->estado, [EstadoComprobante::Aceptado, EstadoComprobante::Observado], true)) {
                $errores['comprobante_referencia_id'] = 'El comprobante de referencia debe estar aceptado por SUNAT.';
            } elseif (app(BajaService::class)->bajaActiva($ref)) {
                // Anular por baja y por nota a la vez dejaría el documento anulado dos veces
                $errores['comprobante_referencia_id'] = 'El comprobante de referencia tiene una comunicación de baja en curso: espera su resultado antes de emitir una nota.';
            } else {
                if ($ref->serie[0] !== $c->serie[0]) {
                    $errores['serie_id'] = 'La serie de la nota debe empezar con la misma letra que el comprobante de referencia ('.$ref->serie[0].').';
                }
                if ($ref->cliente_id !== $c->cliente_id) {
                    $errores['cliente_id'] = 'La nota debe emitirse al mismo cliente del comprobante de referencia.';
                }
                if ($ref->moneda !== $c->moneda) {
                    $errores['moneda'] = 'La nota debe estar en la misma moneda que el comprobante de referencia.';
                }
                if ($ref->es_anticipo && $final = app(AnticipoService::class)->usadoEn($ref)) {
                    $errores['comprobante_referencia_id'] = "Este anticipo ya se descontó en {$final->numero}: anula primero ese comprobante con su nota de crédito.";
                }
                if ($tipo === TipoComprobante::NotaCredito) {
                    $saldo = $this->saldoAcreditable($ref, excluir: $c);
                    if (BigDecimal::of($c->total)->isGreaterThan($saldo)) {
                        $errores['total'] = "El total de la nota ({$c->total}) supera el saldo que se puede acreditar de {$ref->numero} ({$saldo}).";
                    }

                    // Devolución o anulación: no se puede devolver más unidades de las que se vendieron
                    if (in_array($c->motivo_codigo, StockService::MOTIVOS_QUE_DEVUELVEN, true)
                        && ($exceso = $this->excesoDeDevolucion($c, $ref))) {
                        $errores['items'] = $exceso;
                    }
                }
            }

            if (! $c->motivo_codigo) {
                $errores['motivo_codigo'] = 'Indica el motivo de la nota.';
            } elseif ($c->correlativo === null && $tipo === TipoComprobante::NotaCredito
                && MotivoNotaCredito::tryFrom($c->motivo_codigo)?->disponible() === false) {
                $errores['motivo_codigo'] = 'Este motivo todavía no está disponible: rebajaría la venta por el importe de la nota.';
            }
            if (blank($c->motivo_descripcion)) {
                $errores['motivo_descripcion'] = 'Escribe el sustento de la nota.';
            }
        }

        // ── Total ──
        if (BigDecimal::of($c->total)->isLessThanOrEqualTo(0) && BigDecimal::of($c->op_gratuitas)->isZero()) {
            $errores['total'] = 'El total del comprobante debe ser mayor a cero.';
        }

        if ($errores) {
            throw ValidationException::withMessages($errores);
        }
    }

    /**
     * En una devolución, cada línea debe corresponder a un producto del comprobante original, y lo devuelto
     * (sumando las otras notas vigentes) no puede superar lo vendido. Se controla por CANTIDAD, no solo por monto:
     * si no, una nota de S/ 5 con 500 unidades a S/ 0.01 "devolvería" mercadería que nunca salió.
     */
    private function excesoDeDevolucion(Comprobante $nota, Comprobante $ref): ?string
    {
        $porProducto = fn ($items) => $items->groupBy(fn ($i) => $i->producto_id ?? 'txt:'.mb_strtolower(trim($i->descripcion)))
            ->map(fn ($grupo) => $grupo->reduce(fn (BigDecimal $s, $i) => $s->plus($i->cantidad), BigDecimal::zero()));

        $vendido = $porProducto($ref->items);

        $otrasNotas = Comprobante::query()
            ->where('comprobante_referencia_id', $ref->id)
            ->where('tipo_comprobante', TipoComprobante::NotaCredito)
            ->whereIn('motivo_codigo', StockService::MOTIVOS_QUE_DEVUELVEN)
            ->whereIn('estado', [EstadoComprobante::Pendiente, EstadoComprobante::Aceptado, EstadoComprobante::Observado, EstadoComprobante::Error])
            ->whereKeyNot($nota->id)
            ->pluck('id');
        $yaDevuelto = $porProducto(ComprobanteItem::query()->whereIn('comprobante_id', $otrasNotas)->get());

        foreach ($porProducto($nota->items) as $clave => $cantidad) {
            $descripcion = $nota->items->first(fn ($i) => ($i->producto_id ?? 'txt:'.mb_strtolower(trim($i->descripcion))) === $clave)->descripcion;

            if (! isset($vendido[$clave])) {
                return "\"{$descripcion}\" no está en {$ref->numero}: solo se puede devolver lo que se vendió en ese comprobante.";
            }

            $disponible = $vendido[$clave]->minus($yaDevuelto[$clave] ?? BigDecimal::zero());
            if ($cantidad->isGreaterThan($disponible)) {
                return "De \"{$descripcion}\" se vendieron ".StockService::fmt($vendido[$clave]).' y quedan '.StockService::fmt($disponible).' por devolver; la nota pide '.StockService::fmt($cantidad).'.';
            }
        }

        return null;
    }

    /** Para usuarios sin permiso de gestionar productos: cada ítem debe ser del catálogo, a su precio y con su afectación. */
    private function itemsFueraDeCatalogo(Comprobante $c): ?string
    {
        $productos = Producto::query()->where('empresa_id', $c->empresa_id)
            ->whereIn('id', $c->items->pluck('producto_id')->filter())->get()->keyBy('id');

        // A document born from a quote or an order keeps the agreed prices
        $cotizados = $c->cotizacion?->items ?? $c->pedido?->items ?? collect();

        foreach ($c->items as $item) {
            if ($cotizados->contains(fn ($q) => $q->mismoPrecio($item->producto_id, $item->descripcion, $item->unidad_medida, (string) $item->precio_unitario, $item->tipo_afectacion_igv))) {
                continue;
            }

            $p = $item->producto_id ? $productos->get($item->producto_id) : null;

            if (! $p) {
                return "\"{$item->descripcion}\" no es un producto del catálogo. Tu usuario solo puede vender productos registrados.";
            }
            if (! BigDecimal::of($item->precio_unitario)->isEqualTo($p->precioConIgv()) || $item->tipo_afectacion_igv !== $p->tipo_afectacion_igv) {
                return "El precio o el IGV de \"{$p->descripcion}\" no coincide con el catálogo (S/ {$p->precioConIgv()} con IGV). Tu usuario no puede modificarlo.";
            }
        }

        return null;
    }

    /**
     * Cuánto se puede acreditar todavía sobre un comprobante:
     * su total menos las notas de crédito ya emitidas o en proceso (no rechazadas).
     */
    public function saldoAcreditable(Comprobante $referencia, ?Comprobante $excluir = null): BigDecimal
    {
        $acreditado = Comprobante::query()
            ->where('comprobante_referencia_id', $referencia->id)
            ->where('tipo_comprobante', TipoComprobante::NotaCredito)
            ->whereIn('estado', [EstadoComprobante::Pendiente, EstadoComprobante::Aceptado, EstadoComprobante::Observado, EstadoComprobante::Error])
            ->when($excluir?->id, fn ($q, $id) => $q->whereKeyNot($id))
            ->sum('total');

        return BigDecimal::of($referencia->total)->minus(BigDecimal::of((string) $acreditado))->toScale(2);
    }

    /** Crea un borrador nuevo copiando un comprobante (útil cuando SUNAT rechazó el original). */
    public function duplicar(Comprobante $original, ?int $userId = null): Comprobante
    {
        Permisos::exigir($original->tipo_comprobante->esNota() ? Permiso::EmitirNotas : Permiso::EmitirVentas, $original->empresa);

        return DB::transaction(function () use ($original, $userId) {
            // With the original locked, two clicks cannot both create a copy (and sell twice)
            Comprobante::query()->lockForUpdate()->findOrFail($original->id);
            if ($original->reemplazo()->exists()) {
                throw ValidationException::withMessages(['reemplazo' => "{$original->numero} ya tiene una copia corregida."]);
            }

            $copia = $original->replicate([
                'correlativo', 'estado', 'sunat_codigo', 'sunat_mensaje', 'hash',
                'enlace_pdf', 'enlace_xml', 'enlace_cdr', 'intentos_envio', 'enviado_at', 'clave_venta',
                // The rate belongs to the issue date, and the copy gets a new one
                'tipo_cambio',
            ]);
            $copia->fill([
                'estado' => EstadoComprobante::Borrador,
                'fecha_emision' => today(),
                'intentos_envio' => 0,
                'user_id' => $userId,
                'reemplaza_a_id' => $original->id,
            ]);
            // A point of sale document keeps its payment method only on the payment itself
            if ($copia->forma_pago === 'Contado' && $copia->medio_pago === null) {
                $copia->medio_pago = $original->venta?->pagos()->whereNull('anulado_at')->whereNull('fecha')->first()?->medio;
            }
            $copia->save();

            foreach ($original->items as $item) {
                $copia->items()->create($item->replicate(['comprobante_id'])->toArray());
            }

            foreach ($original->cuotas as $cuota) {
                $copia->cuotas()->create($cuota->only(['monto', 'fecha']));
            }

            // The corrected copy now answers for the order, which stays reserved until it is issued
            $original->pedido?->update(['comprobante_id' => $copia->id]);

            return $this->recalcular($copia);
        });
    }
}
