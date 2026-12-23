<?php

namespace App\Http\Controllers;

use App\Enums\EstadoCotizacion;
use App\Models\Cotizacion;
use App\Support\NumeroALetras;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

class ImprimirCotizacionController extends Controller
{
    public function __invoke(Request $request, Cotizacion $cotizacion)
    {
        $user = $request->user();

        if (! $user) {
            return redirect(Filament::getPanel('admin')->getLoginUrl());
        }

        abort_unless($user->canAccessTenant($cotizacion->empresa), 403);

        $cotizacion->load(['empresa', 'cliente', 'items', 'sucursal', 'basadaEn', 'user']);

        return view('cotizaciones.imprimir', [
            'c' => $cotizacion,
            'advertencia' => match ($cotizacion->situacion()) {
                EstadoCotizacion::Vencida => 'COTIZACIÓN VENCIDA',
                EstadoCotizacion::Rechazada => 'COTIZACIÓN RECHAZADA',
                EstadoCotizacion::Reemplazada => 'REEMPLAZADA POR UNA NUEVA VERSIÓN',
                default => null,
            },
            'letras' => NumeroALetras::convertir($cotizacion->total, $cotizacion->moneda->value),
            'formato' => $request->query('formato') === 'ticket' ? 'ticket' : 'a4',
        ]);
    }
}
