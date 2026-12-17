@php
    $e = $g->empresa;
    $local = $g->serieRelacion?->sucursal?->direccion ? $g->serieRelacion->sucursal : $e;
    $cant = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
    $privado = $g->modalidad === \App\Enums\ModalidadTraslado::Privado;
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $g->numero }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; color: #111; margin: 0; background: #e5e7eb; font-size: 12px; }
        .hoja { background: #fff; margin: 16px auto; padding: 28px; width: 210mm; min-height: 297mm; position: relative; overflow: hidden; }
        .cabecera { display: flex; justify-content: space-between; gap: 16px; align-items: flex-start; }
        .emisor h1 { font-size: 16px; margin: 0 0 4px; }
        .caja { border: 2px solid #111; border-radius: 6px; padding: 10px 16px; text-align: center; min-width: 250px; }
        .caja div { font-weight: bold; margin: 3px 0; }
        .bloque { margin: 14px 0; border: 1px solid #ccc; border-radius: 6px; padding: 10px; }
        .bloque h2 { font-size: 12px; margin: 0 0 6px; text-transform: uppercase; letter-spacing: .4px; }
        .datos { display: grid; grid-template-columns: 150px 1fr; gap: 3px 8px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #111; color: #fff; padding: 6px; text-align: left; font-size: 11px; }
        td { padding: 5px 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .num { text-align: right; white-space: nowrap; }
        .legal { font-size: 10px; color: #444; margin-top: 12px; }
        .acciones { text-align: center; padding: 12px; }
        .acciones button { padding: 8px 14px; border-radius: 6px; border: 1px solid #111; background: #111; color: #fff; cursor: pointer; font-size: 13px; }
        .advertencia { border: 3px solid #c00; color: #c00; font-weight: bold; text-align: center; padding: 8px; margin-bottom: 14px; font-size: 14px; letter-spacing: .5px; }
        .marca { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; pointer-events: none; z-index: 5; }
        .marca span { transform: rotate(-32deg); font-size: 64px; font-weight: 900; color: rgba(204, 0, 0, .13); white-space: nowrap; text-align: center; line-height: 1.1; }
        @media print {
            body { background: #fff; }
            .acciones { display: none; }
            .hoja { margin: 0; width: auto; min-height: auto; padding: 0; }
            @page { size: A4; margin: 10mm; }
        }
    </style>
</head>
<body>
<div class="acciones"><button onclick="window.print()">Imprimir</button></div>

<div class="hoja">
    @if ($advertencia)
        <div class="marca"><span>SIN VALOR<br>TRIBUTARIO</span></div>
        <div class="advertencia">{{ $advertencia }}</div>
    @endif

    <div class="cabecera">
        <div class="emisor">
            @if ($e->logo)
                <img src="{{ Storage::disk('public')->url($e->logo) }}" alt="" style="max-height:70px;max-width:200px">
            @endif
            <h1>{{ $e->nombre_comercial ?: $e->razon_social }}</h1>
            @if ($e->nombre_comercial)<div>{{ $e->razon_social }}</div>@endif
            <div>{{ $local->direccion }}</div>
            <div>{{ collect([$local->distrito, $local->provincia, $local->departamento])->filter()->join(' - ') }}</div>
        </div>
        <div class="caja">
            <div>RUC {{ $e->ruc }}</div>
            <div>GUÍA DE REMISIÓN ELECTRÓNICA REMITENTE</div>
            <div>{{ $g->numero }}</div>
        </div>
    </div>

    <div class="bloque">
        <h2>Datos del traslado</h2>
        <div class="datos">
            <strong>Fecha de emisión:</strong> <span>{{ $g->fecha_emision->format('d/m/Y') }}</span>
            <strong>Inicio del traslado:</strong> <span>{{ $g->fecha_inicio_traslado->format('d/m/Y') }}</span>
            <strong>Motivo:</strong> <span>{{ $g->motivo->getLabel() }}@if ($g->motivo_descripcion): {{ $g->motivo_descripcion }}@endif</span>
            <strong>Modalidad:</strong> <span>{{ $privado ? 'Transporte privado' : 'Transporte público' }}</span>
            <strong>Peso bruto total:</strong> <span>{{ $cant($g->peso_bruto) }} {{ $g->unidad_peso === 'KGM' ? 'kg' : $g->unidad_peso }}</span>
            @if ($g->comprobante)<strong>Comprobante:</strong> <span>{{ $g->comprobante->numero }}</span>@endif
        </div>
    </div>

    <div class="bloque">
        <h2>Destinatario</h2>
        <div class="datos">
            <strong>Documento:</strong> <span>{{ $g->destinatario_numero_documento }}</span>
            <strong>Nombre o razón social:</strong> <span>{{ $g->destinatario_razon_social }}</span>
        </div>
    </div>

    <div class="bloque">
        <h2>Transporte</h2>
        <div class="datos">
            @if ($privado)
                <strong>Vehículo (placa):</strong> <span>{{ $g->vehiculo_placa }}</span>
                <strong>Conductor:</strong> <span>{{ trim($g->conductor_nombres.' '.$g->conductor_apellidos) }}</span>
                <strong>Documento:</strong> <span>{{ $g->conductor_numero_documento }}</span>
                <strong>Licencia:</strong> <span>{{ $g->conductor_licencia }}</span>
            @else
                <strong>Transportista:</strong> <span>{{ $g->transportista_razon_social }}</span>
                <strong>RUC:</strong> <span>{{ $g->transportista_ruc }}</span>
            @endif
        </div>
    </div>

    <div class="bloque">
        <h2>Partida y llegada</h2>
        <div class="datos">
            <strong>Punto de partida:</strong> <span>{{ $g->partida_direccion }} (ubigeo {{ $g->partida_ubigeo }})</span>
            <strong>Punto de llegada:</strong> <span>{{ $g->llegada_direccion }} (ubigeo {{ $g->llegada_ubigeo }})</span>
        </div>
    </div>

    <table>
        <thead>
        <tr><th>Código</th><th>Descripción</th><th>Unidad</th><th class="num">Cantidad</th></tr>
        </thead>
        <tbody>
        @foreach ($g->items as $i)
            <tr>
                <td>{{ $i->codigo }}</td>
                <td>{{ $i->descripcion }}</td>
                <td>{{ $i->unidad_medida }}</td>
                <td class="num">{{ $cant($i->cantidad) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    @if ($advertencia)
        <div class="legal"><strong>{{ $advertencia }}.</strong> Este documento no ampara el traslado de los bienes.</div>
    @else
        <div class="legal">
            Representación impresa de la guía de remisión electrónica remitente. Puede ser consultada en el portal de SUNAT.
            @if ($g->hash)<br>Hash: {{ $g->hash }}@endif
        </div>
    @endif
</div>
</body>
</html>
