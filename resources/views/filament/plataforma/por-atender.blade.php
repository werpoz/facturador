<x-filament-widgets::widget>
    <x-filament::section heading="Para atender hoy">
        @if ($clientes->isEmpty())
            <p>Nada pendiente: ningún cliente está vencido, por vencer, cerca del tope ni sin suscripción.</p>
        @else
            <table style="width: 100%; text-align: left;">
                <thead>
                    <tr><th>Empresa</th><th>Motivo</th><th>Documentos</th><th>Vence</th></tr>
                </thead>
                <tbody>
                    @foreach ($clientes as $cliente)
                        <tr>
                            <td><x-filament::link :href="$url($cliente['id'])">{{ $cliente['empresa'] }}</x-filament::link></td>
                            <td>{{ $cliente['motivo'] }}</td>
                            <td>{{ $cliente['consumo'] }}</td>
                            <td>{{ $cliente['vence']?->format('d/m/Y') ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
