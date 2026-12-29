@php
    $s = $c->moneda->simbolo();
    $f = fn ($v) => number_format((float) $v, 2);
    $titulo = mb_strtoupper($c->tipo_comprobante->getLabel()).' ELECTRÓNICA';
    // El local desde el que se emite es el de la serie; sin sucursal con dirección, la fiscal de la empresa
    $local = $c->serieRelacion?->sucursal?->direccion ? $c->serieRelacion->sucursal : $c->empresa;
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $c->numero }}</title>
    @include('partials.estilos-hoja')
</head>
<body class="{{ $formato }}">
@if ($enlaces)
    <div class="acciones">
        <button onclick="window.print()">Imprimir</button>
        <a href="{{ $enlaces['a4'] }}">Formato A4</a>
        <a href="{{ $enlaces['ticket'] }}">Ticket 80 mm</a>
    </div>
@endif

<div class="hoja">
    @if ($advertencia)
        <div class="marca"><span>SIN VALOR<br>TRIBUTARIO</span></div>
        <div class="advertencia">{{ $advertencia }}</div>
    @endif
    <div class="cabecera">
        <div class="emisor">
            @if ($c->empresa->logo)
                <img src="{{ Storage::disk('public')->url($c->empresa->logo) }}" alt="" style="max-height:70px;max-width:200px">
            @endif
            <h1>{{ $c->empresa->nombre_comercial ?: $c->empresa->razon_social }}</h1>
            @if ($c->empresa->nombre_comercial)<div>{{ $c->empresa->razon_social }}</div>@endif
            <div>{{ $local->direccion }}</div>
            <div>{{ collect([$local->distrito, $local->provincia, $local->departamento])->filter()->join(' - ') }}</div>
            @if ($c->empresa->telefono)<div>Tel: {{ $c->empresa->telefono }}</div>@endif
        </div>
        <div class="caja">
            <div>RUC {{ $c->empresa->ruc }}</div>
            <div>{{ $titulo }}</div>
            <div>{{ $c->numero }}</div>
        </div>
    </div>

    <div class="datos">
        <strong>{{ $cli['tipo']->getLabel() }}:</strong> <span>{{ $cli['numero'] }}</span>
        <strong>Cliente:</strong> <span>{{ $cli['nombre'] }}</span>
        @if ($cli['direccion'])<strong>Dirección:</strong> <span>{{ $cli['direccion'] }}</span>@endif
        <strong>Fecha emisión:</strong> <span>{{ $c->fecha_emision->format('d/m/Y') }}</span>
        <strong>Moneda:</strong> <span>{{ $c->moneda->getLabel() }}</span>
        <strong>Condición de pago:</strong> <span>{{ $c->forma_pago === 'Credito' ? 'Crédito' : 'Contado' }}</span>
        @if ($c->fecha_vencimiento)<strong>Vencimiento:</strong> <span>{{ $c->fecha_vencimiento->format('d/m/Y') }}</span>@endif
        @if ($c->referencia)
            <strong>Doc. que modifica:</strong> <span>{{ $c->referencia->numero }}</span>
            <strong>Motivo:</strong> <span>{{ $c->motivo_descripcion }}</span>
        @endif
    </div>

    <table>
        <thead>
        <tr>
            <th class="num">Cant.</th>
            @if ($formato === 'a4')<th>Unid.</th>@endif
            <th>Descripción</th>
            @if ($formato === 'a4')<th class="num">V. unit.<br><small>sin IGV</small></th>@endif
            @if ($formato === 'a4')<th class="num">IGV</th>@endif
            <th class="num">P. unit.<br><small>con IGV</small></th>
            <th class="num">Importe</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($c->items as $i)
            <tr>
                <td class="num">{{ rtrim(rtrim(number_format((float) $i->cantidad, 4, '.', ''), '0'), '.') }}</td>
                @if ($formato === 'a4')<td>{{ $i->unidad_medida->value }}</td>@endif
                <td>
                    {{ $i->descripcion }}@if ($i->tipo_afectacion_igv->esGratuito()) <em>(gratuito)</em>@endif
                    <div class="afectacion">
                        {{ $i->tipo_afectacion_igv->getLabel() }}
                        @if ($formato !== 'a4' && $i->tipo_afectacion_igv->pagaIgv()) · IGV {{ $s }} {{ $f($i->igv) }}@endif
                    </div>
                </td>
                @if ($formato === 'a4')
                    <td class="num">{{ $f($i->valor_unitario) }}</td>
                    <td class="num">{{ $f($i->igv) }}</td>
                @endif
                <td class="num">{{ $i->tipo_afectacion_igv->esGratuito() ? $f(0) : $f($i->precio_unitario) }}</td>
                <td class="num">{{ $i->tipo_afectacion_igv->esGratuito() ? $f(0) : $f($i->total) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <div class="pie">
        <div>
            @if ($qrSvg)
                <div id="qr">{!! $qrSvg !!}</div>
                @if ($c->hash)<div class="legal">Hash: {{ $c->hash }}</div>@endif
            @endif
        </div>
        <table class="totales">
            <tr><td>Op. gravadas</td><td class="num">{{ $s }} {{ $f($c->op_gravadas) }}</td></tr>
            @if ($c->op_exoneradas > 0)<tr><td>Op. exoneradas</td><td class="num">{{ $s }} {{ $f($c->op_exoneradas) }}</td></tr>@endif
            @if ($c->op_inafectas > 0)<tr><td>Op. inafectas</td><td class="num">{{ $s }} {{ $f($c->op_inafectas) }}</td></tr>@endif
            @if ($c->op_gratuitas > 0)<tr><td>Op. gratuitas</td><td class="num">{{ $s }} {{ $f($c->op_gratuitas) }}</td></tr>@endif
            <tr><td>IGV</td><td class="num">{{ $s }} {{ $f($c->igv) }}</td></tr>
            @foreach ($c->anticiposAplicados as $a)
                <tr><td>Anticipo {{ $a->anticipo->numero }}<br><small>ya descontado</small></td><td class="num">- {{ $s }} {{ $f($a->total) }}</td></tr>
            @endforeach
            <tr class="total"><td>TOTAL</td><td class="num">{{ $s }} {{ $f($c->total) }}</td></tr>
            @if ($c->sujeto_detraccion)
                <tr><td>Detracción ({{ (float) $c->detraccion_porcentaje }}%)</td><td class="num">- {{ $s }} {{ $f($c->detraccion_retenido) }}</td></tr>
                <tr class="total"><td>NETO A PAGAR</td><td class="num">{{ $s }} {{ $f($c->netoACobrar()) }}</td></tr>
            @endif
        </table>
    </div>

    <div class="letras">{{ $letras }}</div>
    @if ($c->es_anticipo)<div class="letras">PAGO ANTICIPADO</div>@endif
    @if ($c->sujeto_detraccion)
        <div class="letras">
            Operación sujeta a detracción · Código {{ $c->detraccion_codigo }} · {{ (float) $c->detraccion_porcentaje }}% ·
            Depósito: S/ {{ $f($c->detraccion_monto) }} · Cuenta Banco de la Nación: {{ $c->detraccion_cuenta }}
            @if ($c->tipo_cambio && $c->moneda->value !== 'PEN') · Tipo de cambio: {{ $c->tipo_cambio }} @endif
        </div>
    @endif
    @if ($c->cronograma()->isNotEmpty())
        <table>
            <thead><tr><th>Cuota</th><th>Vence</th><th class="num">Importe</th></tr></thead>
            <tbody>
            @foreach ($c->cronograma() as $cuota)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $cuota['fecha']->format('d/m/Y') }}</td>
                    <td class="num">{{ $s }} {{ $f($cuota['monto']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @php
        // Payments belong to the sale: they are shown on its current invoice or receipt only
        $venta = $c->venta_id && $c->venta?->comprobante_principal_id === $c->id ? $c->venta : null;
        $pagos = $venta?->pagosVigentes() ?? collect();
    @endphp
    @if ($pagos->isNotEmpty())
        <table>
            <thead><tr><th>Pagos</th><th>Medio</th><th class="num">Importe</th></tr></thead>
            <tbody>
            @foreach ($pagos as $pago)
                <tr>
                    <td>{{ $pago->fechaPago()->format('d/m/Y') }}</td>
                    <td>{{ $pago->medio->getLabel() }}</td>
                    <td class="num">{{ $s }} {{ $f($pago->monto) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if ($venta?->porCobrar())<div class="letras">Saldo pendiente: {{ $s }} {{ $f((string) $venta->saldo()) }}</div>@endif
    @if ($c->op_gratuitas > 0)<div class="letras">{{ $c->leyendas()['1002'] }}</div>@endif
    @if ($c->observaciones)<div class="legal">Obs.: {{ $c->observaciones }}</div>@endif
    @if ($advertencia)
        <div class="legal"><strong>{{ $advertencia }}.</strong> Este documento no es un comprobante de pago.</div>
    @else
        <div class="legal">
            Representación impresa de la {{ mb_strtolower($titulo) }}.
            Puede ser consultada en el portal de SUNAT.
        </div>
    @endif
</div>
</body>
</html>
