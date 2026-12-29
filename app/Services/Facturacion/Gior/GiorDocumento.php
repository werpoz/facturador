<?php

namespace App\Services\Facturacion\Gior;

use App\Enums\ModalidadTraslado;
use App\Enums\TipoAfectacionIgv;
use App\Enums\TipoComprobante;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\ComunicacionBaja;
use App\Models\GuiaRemision;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Arma el JSON de un comprobante tal como lo pide Gior (PSE): sección "Examples" de su documentación.
 * Este es el único lugar que conoce el formato del proveedor; el resto del sistema usa el modelo Comprobante.
 */
class GiorDocumento
{
    /** @var array<string, array{codigo:string, nombre:string, internacional:string}> */
    private const TRIBUTOS = [
        'IGV' => ['codigo' => '1000', 'nombre' => 'IGV', 'internacional' => 'VAT'],
        'EXO' => ['codigo' => '9997', 'nombre' => 'EXO', 'internacional' => 'VAT'],
        'INA' => ['codigo' => '9998', 'nombre' => 'INA', 'internacional' => 'FRE'],
        'GRA' => ['codigo' => '9996', 'nombre' => 'GRA', 'internacional' => 'FRE'],
    ];

    /** Nombre del archivo de una guía: RUC-09-T001-00000001 (con el número de 8 dígitos, como en los comprobantes). */
    public function nombreArchivoGuia(GuiaRemision $g): string
    {
        return implode('-', [$g->empresa->ruc, '09', $g->serie, str_pad((string) (int) $g->correlativo, 8, '0', STR_PAD_LEFT)]);
    }

    /** JSON de la guía de remisión remitente en el formato de Gior (ejemplo "Guia Remitente Simple"). */
    public function construirGuia(GuiaRemision $g): array
    {
        $g->loadMissing(['empresa', 'items']);
        $e = $g->empresa;
        $emitido = $g->emitido_at ?? now();

        $doc = [
            'numeracion' => $g->serie.'-'.str_pad((string) (int) $g->correlativo, 8, '0', STR_PAD_LEFT),
            'fecha_emision' => $g->fecha_emision->format('Y-m-d'),
            'hora_emision' => $emitido->format('H:i:s'),
            'numero_ruc_remitente' => $e->ruc,
            'denominacion_remitente' => $e->razon_social,
            'direccion_remitente' => $e->direccion,
            'urbanizacion_remitente' => '-',
            'provincia_remitente' => $e->provincia,
            'ubigeo_remitente' => $e->ubigeo,
            'departamento_remitente' => $e->departamento,
            'distrito_remitente' => $e->distrito,
            'tipo_documento_identidad_destinatario' => $g->destinatario_tipo_documento,
            'numero_documento_identidad_destinatario' => $g->destinatario_numero_documento,
            'denominacion_destinatario' => $g->destinatario_razon_social,
            'motivo_traslado' => $g->motivo->value,
            'peso_bruto_total_carga' => number_format((float) $g->peso_bruto, 3, '.', ''),
            'unidad_medida_peso_bruto_total_carga' => $g->unidad_peso,
            'modalidad_traslado' => $g->modalidad->value,
            'fecha_inicio_traslado' => $g->fecha_inicio_traslado->format('Y-m-d'),
            'ubigeo_punto_partida' => $g->partida_ubigeo,
            'direccion_punto_partida' => $g->partida_direccion,
            'ubigeo_punto_llegada' => $g->llegada_ubigeo,
            'direccion_punto_llegada' => $g->llegada_direccion,
        ];

        if ($g->motivo->pideDescripcion()) {
            $doc['descripcion_motivo_traslado'] = $g->motivo_descripcion;
        }

        if ($g->modalidad === ModalidadTraslado::Privado) {
            $doc += [
                'numero_placa_vehiculo_principal' => $g->vehiculo_placa,
                'tipo_documento_identidad_conductor_principal' => $g->conductor_tipo_documento,
                'numero_documento_identidad_conductor_principal' => $g->conductor_numero_documento,
                'nombres_conductor_principal' => $g->conductor_nombres,
                'apellidos_conductor_principal' => $g->conductor_apellidos,
                'numero_licencia_conducir_conductor_principal' => $g->conductor_licencia,
            ];
        } else {
            $doc += [
                'numero_ruc_transportista' => $g->transportista_ruc,
                'denominacion_transportista' => $g->transportista_razon_social,
            ];
        }

        $doc['items'] = $g->items->map(fn ($i) => array_filter([
            'cantidad' => rtrim(rtrim(number_format((float) $i->cantidad, 3, '.', ''), '0'), '.'),
            'unidad_medida' => $i->unidad_medida,
            'descripcion' => $i->descripcion,
            'codigo' => $i->codigo,
        ], fn ($v) => $v !== null && $v !== ''))->values()->all();

        return $doc;
    }

    /** Nombre del archivo de una comunicación de baja: RUC-RA-AAAAMMDD-NNNNN. */
    public function nombreArchivoBaja(ComunicacionBaja $b): string
    {
        return $b->empresa->ruc.'-'.$b->identificador;
    }

    /** JSON de la comunicación de baja (facturas) o del resumen de anulación (boletas) en el formato de Gior. */
    public function construirBaja(ComunicacionBaja $b): array
    {
        $c = $b->comprobante;

        if ($b->esResumen()) {
            return $this->construirResumenAnulacion($b);
        }

        return [
            'identificador_comunicacion' => $b->identificador,
            'fecha_emision_documentos_dados_baja' => $c->fecha_emision->format('Y-m-d'),
            'numero_ruc_emisor' => $b->empresa->ruc,
            'denominacion_emisor' => $b->empresa->razon_social,
            'documentos_dados_baja' => [[
                'codigo_tipo_documento' => $c->tipo_comprobante->value,
                'serie_documento' => $c->serie,
                'numero_correlativo_documento' => str_pad((string) (int) $c->correlativo, 8, '0', STR_PAD_LEFT),
                'motivo_baja' => $b->motivo,
            ]],
        ];
    }

    /**
     * Resumen diario que contiene únicamente la boleta anulada (codigo_operacion 3 = anular), no las del día.
     * Gior no documenta ese campo: se comprobó en su demo, que acepta el resumen y deja la boleta "dada de baja".
     */
    private function construirResumenAnulacion(ComunicacionBaja $b): array
    {
        $c = $b->comprobante;

        $bases = ['01' => $c->op_gravadas, '02' => $c->op_exoneradas, '03' => $c->op_inafectas, '05' => $c->op_gratuitas];
        $totales = [];
        foreach ($bases as $codigo => $base) {
            if (BigDecimal::of($base)->isGreaterThan(0)) {
                $totales[] = ['total_valor_venta' => $this->monto($base), 'codigo_tipo_valor_venta' => $codigo];
            }
        }

        $tributos = [];
        foreach (['IGV' => [$c->op_gravadas, $c->igv], 'EXO' => [$c->op_exoneradas, '0'], 'INA' => [$c->op_inafectas, '0'], 'GRA' => [$c->op_gratuitas, $c->igv_gratuitas]] as $clave => [$base, $monto]) {
            if (BigDecimal::of($base)->isGreaterThan(0)) {
                $t = self::TRIBUTOS[$clave];
                $tributos[] = [
                    'total_tributo' => $this->monto($monto), 'codigo_tributo' => $t['codigo'],
                    'nombre_tributo' => $t['nombre'], 'codigo_internacional_tributo' => $t['internacional'],
                ];
            }
        }

        return [
            'identificador_resumen' => $b->identificador,
            'fecha_emision_documentos' => $c->fecha_emision->format('Y-m-d'),
            'numero_ruc_emisor' => $b->empresa->ruc,
            'denominacion_emisor' => $b->empresa->razon_social,
            'documentos' => [[
                'numeracion_documento' => $c->serie.'-'.str_pad((string) (int) $c->correlativo, 8, '0', STR_PAD_LEFT),
                'codigo_tipo_documento' => $c->tipo_comprobante->value,
                'numero_documento_identidad_adquirente' => $c->cliente_numero_documento,
                'tipo_documento_identidad_adquirente' => $c->cliente_tipo_documento->value,
                'codigo_operacion' => '3',
                'total' => $this->monto($c->total),
                'moneda' => $c->moneda->value,
                'totales' => $totales,
                'tributos' => $tributos,
            ]],
        ];
    }

    /**
     * Nombre del archivo según SUNAT, sin extensión: RUC-TIPO-SERIE-NUMERO. El número lleva 8 dígitos porque
     * Gior verifica que coincida con el del XML ("B001-00000001"); sin ceros el envío se rechaza (error 1036).
     */
    public function nombreArchivo(Comprobante $c): string
    {
        return implode('-', [$c->empresa->ruc, $c->tipo_comprobante->value, $c->serie, str_pad((string) (int) $c->correlativo, 8, '0', STR_PAD_LEFT)]);
    }

    public function construir(Comprobante $c): array
    {
        $c->loadMissing(['empresa', 'cliente', 'items', 'anticiposAplicados.anticipo', 'referencia', 'serieRelacion.sucursal']);

        $esNota = $c->tipo_comprobante->esNota();
        $cliente = $c->datosCliente();

        $documento = [
            'numeracion' => $c->numero,
            'fecha_emision' => $c->fecha_emision->format('Y-m-d'),
            'hora_emision' => ($c->emitido_at ?? $c->created_at)?->format('H:i:s'),
            'moneda' => $c->moneda->value,
            ...$this->datosNota($c),
            ...$this->emisor($c),
            'tipo_documento_identidad_adquirente' => $cliente['tipo']->value,
            'numero_documento_identidad_adquirente' => $cliente['numero'],
            'denominacion_adquirente' => $cliente['nombre'],
            'correo_electronico_adquirente' => $c->cliente?->email,
            'direccion_adquirente' => $cliente['direccion'],
            'codigo_pais_adquirente' => 'PE',
            'items' => $c->items->map(fn (ComprobanteItem $i) => $this->item($i, $esNota))->values()->all(),
            'monto_total_tributos' => $this->monto($c->igv),
            'tributos' => $this->tributos($c),
            'total' => $this->monto($c->total),
        ];

        if (! $esNota) {
            // With advances, the sale value and subtotal stay whole; only the base, IGV and total are reduced
            $valorVenta = BigDecimal::of($c->op_gravadas)->plus($c->op_exoneradas)->plus($c->op_inafectas)
                ->plus($c->anticiposAplicados->reduce(fn (BigDecimal $s, $a) => $s->plus($a->valor), BigDecimal::zero()));
            $documento += [
                // Catalogue 51: 0101 internal sale, 1001 subject to detraction
                'tipo_operacion' => $c->sujeto_detraccion ? '1001' : '0101',
                ...$this->detraccion($c),
                'total_valor_venta' => $this->monto($valorVenta),
                'subtotal_venta' => $this->monto(BigDecimal::of($c->total)->plus($c->total_anticipos ?? 0)),
                ...$this->anticipos($c),
            ];

            if ($c->forma_pago === 'Credito' && $c->fecha_vencimiento) {
                $documento['fecha_vencimiento'] = $c->fecha_vencimiento->format('Y-m-d');
                $documento['forma_pago_credito'] = [
                    'monto_neto_pendiente_pago' => $this->monto($c->netoACobrar()),
                    'cuotas' => $c->cronograma()
                        ->map(fn (array $cuota) => ['monto' => $this->monto($cuota['monto']), 'fecha_pago' => $cuota['fecha']->format('Y-m-d')])
                        ->all(),
                ];
            }
        }

        // Lo que no tiene valor se omite: Gior valida los campos que llegan, no los que faltan
        return array_filter($documento, fn ($v) => $v !== null && $v !== '');
    }

    /** Detraction block, in the shape of the provider's example. The amount is always in soles. */
    private function detraccion(Comprobante $c): array
    {
        if (! $c->sujeto_detraccion) {
            return [];
        }

        return [
            'leyendas' => [['codigo' => '2006', 'descripcion' => $c->leyendas()['2006']]],
            'detraccion' => [
                'codigo_bien_o_servicio' => $c->detraccion_codigo,
                'numero_cuenta_banco_nacion' => $c->detraccion_cuenta,
                'medio_pago' => config('facturacion.detraccion_medio_pago'),
                'monto' => $this->monto($c->detraccion_monto),
                'tasa_o_porcentaje' => $this->monto($c->detraccion_porcentaje, 3),
            ],
        ];
    }

    /**
     * Advances deducted on this document (SUNAT catalogue 53: 04 taxed, 05 exempt, 06 unaffected).
     * `monto` carries the tax; the global discount does not.
     */
    private function anticipos(Comprobante $c): array
    {
        if ($c->anticiposAplicados->isEmpty()) {
            return [];
        }

        $descuentos = [];
        foreach ($c->anticiposAplicados->groupBy(fn ($a) => $a->tipo_afectacion_igv->value) as $tipo => $filas) {
            $monto = $filas->reduce(fn (BigDecimal $s, $a) => $s->plus($a->valor), BigDecimal::zero());
            $base = $c->items->filter(fn (ComprobanteItem $i) => $i->tipo_afectacion_igv->value === (string) $tipo)
                ->reduce(fn (BigDecimal $s, ComprobanteItem $i) => $s->plus($i->valor_venta), BigDecimal::zero());

            $descuentos[] = [
                'indicador_cargo_descuento' => false,
                'codigo_cargo_descuento' => ['10' => '04', '20' => '05', '30' => '06'][(string) $tipo],
                'factor_cargo_descuento' => (string) $monto->dividedBy($base, 5, RoundingMode::HalfUp),
                'monto_cargo_descuento' => $this->monto($monto),
                'monto_base_cargo_descuento' => $this->monto($base),
            ];
        }

        return [
            'cargos_descuentos' => $descuentos,
            'anticipos' => $c->anticiposAplicados->map(fn ($a) => [
                'monto' => $this->monto($a->total),
                'fecha_pago' => $a->anticipo->fecha_emision->format('Y-m-d'),
                'numeracion' => $a->anticipo->numero,
                'tipo_documento' => $a->anticipo->tipo_comprobante->value === '01' ? '02' : '03',
                'numero_ruc_emisor' => $c->empresa->ruc,
            ])->all(),
            'total_anticipos' => $this->monto($c->total_anticipos),
        ];
    }

    /** Emisor: los datos de la empresa y el local (sucursal) desde el que se emite. */
    private function emisor(Comprobante $c): array
    {
        $empresa = $c->empresa;
        $sucursal = $c->serieRelacion?->sucursal;
        $local = $sucursal?->direccion ? $sucursal : $empresa;

        return [
            'numero_ruc_emisor' => $empresa->ruc,
            'denominacion_emisor' => $empresa->razon_social,
            'nombre_comercial_emisor' => $empresa->nombre_comercial,
            'direccion_emisor' => $local->direccion,
            'urbanizacion_emisor' => '-',
            'provincia_emisor' => $local->provincia,
            'ubigeo_emisor' => $local->ubigeo,
            'departamento_emisor' => $local->departamento,
            'distrito_emisor' => $local->distrito,
            'codigo_pais_emisor' => 'PE',
            'codigo_local_anexo_emisor' => $sucursal?->codigo_establecimiento ?? '0000',
        ];
    }

    /** Campos propios de las notas de crédito y débito. */
    private function datosNota(Comprobante $c): array
    {
        if (! $c->tipo_comprobante->esNota()) {
            return [];
        }

        $tipo = $c->tipo_comprobante === TipoComprobante::NotaCredito ? 'credito' : 'debito';

        return [
            "codigo_tipo_nota_{$tipo}" => $c->motivo_codigo,
            "motivo_sustenta_emision_nota_{$tipo}" => $c->motivo_descripcion,
            'documentos_afectados' => [[
                'numeracion' => $c->referencia?->numero,
                'tipo_documento' => $c->referencia?->tipo_comprobante->value,
            ]],
        ];
    }

    private function item(ComprobanteItem $i, bool $esNota): array
    {
        $gratuito = $i->tipo_afectacion_igv->esGratuito();
        $tributo = self::TRIBUTOS[$this->clave($i->tipo_afectacion_igv)];
        $tasa = $i->tipo_afectacion_igv->pagaIgv() ? $this->tasaIgv() : '0.00';

        return [
            'unidad_medida' => $i->unidad_medida->value,
            'cantidad' => (string) $i->cantidad,
            'codigo' => $i->codigo,
            'descripcion' => $i->descripcion,
            // Gratuito: no se cobra (valor 0) y el precio que se informa es el de referencia (código 02)
            'valor_unitario' => $gratuito ? '0.00' : $this->monto($i->valor_unitario, 6),
            // Gratuito: el precio de referencia es SIN IGV (Gior exige valor de venta = cantidad × este precio, y el IGV sale de ahí)
            'precio_venta_unitario' => $this->monto($gratuito ? $i->valor_referencial : $i->precio_unitario, 6),
            'codigo_precio_venta_unitario' => $gratuito ? '02' : '01',
            // En las notas Gior suma el impuesto de la línea sin contar lo gratuito (error 3292 si no es 0.00); en facturas sí cuenta
            'monto_total_tributos' => $esNota && $gratuito ? '0.00' : $this->monto($i->igv),
            'tributos' => [[
                'monto_base' => $this->monto($i->valor_venta),
                'monto_tributo' => $this->monto($i->igv),
                'tasa_tributo' => $tasa,
                'tipo_afectacion_igv' => $i->tipo_afectacion_igv->value,
                'codigo_tributo' => $tributo['codigo'],
                'nombre_tributo' => $tributo['nombre'],
                'codigo_internacional_tributo' => $tributo['internacional'],
            ]],
            'valor_venta' => $this->monto($i->valor_venta),
        ];
    }

    /** Totales por tipo de tributo: solo los que tienen base. */
    private function tributos(Comprobante $c): array
    {
        $filas = [
            'IGV' => [$c->op_gravadas, $c->igv],
            'EXO' => [$c->op_exoneradas, '0'],
            'INA' => [$c->op_inafectas, '0'],
            'GRA' => [$c->op_gratuitas, $c->igv_gratuitas],
        ];

        $tributos = [];
        foreach ($filas as $clave => [$base, $monto]) {
            if (BigDecimal::of($base)->isGreaterThan(0)) {
                $t = self::TRIBUTOS[$clave];
                $tributos[] = [
                    'monto_base' => $this->monto($base),
                    'monto_tributo' => $this->monto($monto),
                    'codigo_tributo' => $t['codigo'],
                    'nombre_tributo' => $t['nombre'],
                    'codigo_internacional_tributo' => $t['internacional'],
                ];
            }
        }

        // Una nota sin importes igual declara su tributo, como en los ejemplos del proveedor
        return $tributos ?: [[
            'monto_base' => '0.00', 'monto_tributo' => '0.00',
            'codigo_tributo' => '1000', 'nombre_tributo' => 'IGV', 'codigo_internacional_tributo' => 'VAT',
        ]];
    }

    private function clave(TipoAfectacionIgv $a): string
    {
        return match ($a) {
            TipoAfectacionIgv::Gravado => 'IGV',
            TipoAfectacionIgv::GravadoGratuito => 'GRA',
            TipoAfectacionIgv::Exonerado => 'EXO',
            TipoAfectacionIgv::Inafecto => 'INA',
        };
    }

    private function tasaIgv(): string
    {
        return (string) BigDecimal::of(config('facturacion.igv', '0.18'))->multipliedBy(100)->toScale(2, RoundingMode::HalfUp);
    }

    private function monto(mixed $valor, int $decimales = 2): string
    {
        return (string) BigDecimal::of((string) ($valor ?? 0))->toScale($decimales, RoundingMode::HalfUp);
    }
}
