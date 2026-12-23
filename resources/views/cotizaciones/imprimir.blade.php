@php
    $s = $c->moneda->simbolo();
    $f = fn ($v) => number_format((float) $v, 2);
    $local = $c->sucursal?->direccion ? $c->sucursal : $c->empresa;
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $c->codigo }}</title>
    @include('partials.estilos-hoja')
</head>
<body class="{{ $formato }}">
<div class="acciones">
    <button onclick="window.print()">Imprimir o guardar PDF</button>
    <a href="?formato=a4">Formato A4</a>
    <a href="?formato=ticket">Ticket 80 mm</a>
</div>

<div class="hoja">
    @if ($advertencia)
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
            <div>COTIZACIÓN</div>
            <div>{{ $c->codigo }}</div>
        </div>
    </div>

    <div class="datos">
        <strong>{{ $c->cliente->tipo_documento->getLabel() }}:</strong> <span>{{ $c->cliente->numero_documento }}</span>
        <strong>Cliente:</strong> <span>{{ $c->cliente->razon_social }}</span>
        @if ($c->cliente->direccion)<strong>Dirección:</strong> <span>{{ $c->cliente->direccion }}</span>@endif
        <strong>Fecha:</strong> <span>{{ $c->fecha->format('d/m/Y') }}</span>
        <strong>Válida hasta:</strong> <span>{{ $c->valida_hasta->format('d/m/Y') }}</span>
        <strong>Moneda:</strong> <span>{{ $c->moneda->getLabel() }}</span>
        @if ($c->user)<strong>Atendido por:</strong> <span>{{ $c->user->name }}</span>@endif
        @if ($c->basadaEn)<strong>Basada en:</strong> <span>{{ $c->basadaEn->codigo }}</span>@endif
    </div>

    <table>
        <thead>
        <tr>
            <th class="num">Cant.</th>
            @if ($formato === 'a4')<th>Unid.</th>@endif
            <th>Descripción</th>
            <th class="num">P. unit.<br><small>con IGV</small></th>
            <th class="num">Importe</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($c->items as $i)
            <tr>
                <td class="num">{{ rtrim(rtrim(number_format((float) $i->cantidad, 4, '.', ''), '0'), '.') }}</td>
                @if ($formato === 'a4')<td>{{ $i->unidad_medida->value }}</td>@endif
                <td>{{ $i->descripcion }}@if ($i->tipo_afectacion_igv->esGratuito()) <em>(gratuito)</em>@endif</td>
                <td class="num">{{ $i->tipo_afectacion_igv->esGratuito() ? $f(0) : $f($i->precio_unitario) }}</td>
                <td class="num">{{ $f($i->total) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <div class="pie">
        <div></div>
        <table class="totales">
            <tr><td>Op. gravadas</td><td class="num">{{ $s }} {{ $f($c->op_gravadas) }}</td></tr>
            @if ($c->op_exoneradas > 0)<tr><td>Op. exoneradas</td><td class="num">{{ $s }} {{ $f($c->op_exoneradas) }}</td></tr>@endif
            @if ($c->op_inafectas > 0)<tr><td>Op. inafectas</td><td class="num">{{ $s }} {{ $f($c->op_inafectas) }}</td></tr>@endif
            <tr><td>IGV</td><td class="num">{{ $s }} {{ $f($c->igv) }}</td></tr>
            <tr class="total"><td>TOTAL</td><td class="num">{{ $s }} {{ $f($c->total) }}</td></tr>
        </table>
    </div>

    <div class="letras">{{ $letras }}</div>
    @if ($c->observaciones)<div class="legal">Condiciones: {{ $c->observaciones }}</div>@endif
    <div class="legal">Este documento es una cotización y no es un comprobante de pago.</div>
</div>
</body>
</html>
