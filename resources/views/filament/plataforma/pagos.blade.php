@if ($pagos->isEmpty())
    <p>Aún no hay pagos registrados.</p>
@else
    <table style="width: 100%; text-align: left;">
        <thead>
            <tr><th>Fecha</th><th>Monto</th><th>Meses</th><th>Nota</th></tr>
        </thead>
        <tbody>
            @foreach ($pagos as $pago)
                <tr>
                    <td>{{ $pago->fecha->format('d/m/Y') }}</td>
                    <td>S/ {{ number_format((float) $pago->monto, 2) }}</td>
                    <td>{{ $pago->meses }}</td>
                    <td>{{ $pago->nota }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
