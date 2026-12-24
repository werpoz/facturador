@if ($documentos->isEmpty())
    <p>No hay documentos rechazados ni trabados.</p>
@else
    <table style="width: 100%; text-align: left;">
        <thead>
            <tr><th>Fecha</th><th>Documento</th><th>Estado</th><th>Respuesta</th></tr>
        </thead>
        <tbody>
            @foreach ($documentos as $documento)
                <tr>
                    <td>{{ $documento->emitido_at?->format('d/m/Y') }}</td>
                    <td>{{ $documento->numero_completo }}</td>
                    <td>{{ $documento->estado->getLabel() }}</td>
                    <td>{{ $documento->sunat_mensaje }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
