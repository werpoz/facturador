@if ($pagos->isEmpty())
    <p>Aún no hay pagos registrados.</p>
@else
    <table style="width: 100%; text-align: left;">
        <thead>
            <tr><th>Fecha</th><th>Monto</th><th>Meses</th><th>Nota</th></tr>
        </thead>
        <tbody>
            @foreach ($pagos as $pago)
                <tr @style(['text-decoration: line-through; opacity: .6' => $pago->anulado_at])>
                    <td>{{ $pago->fecha->format('d/m/Y') }}</td>
                    <td>S/ {{ number_format((float) $pago->monto, 2) }}</td>
                    <td>{{ $pago->meses }}</td>
                    <td>{{ $pago->anulado_at ? 'Anulado: '.$pago->anulado_motivo : $pago->nota }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
