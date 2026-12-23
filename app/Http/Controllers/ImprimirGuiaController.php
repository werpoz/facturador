<?php

namespace App\Http\Controllers;

use App\Enums\EstadoComprobante;
use App\Models\GuiaRemision;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

class ImprimirGuiaController extends Controller
{
    public function __invoke(Request $request, GuiaRemision $guia)
    {
        $user = $request->user();

        if (! $user) {
            return redirect(Filament::getPanel('admin')->getLoginUrl());
        }

        abort_unless($user->canAccessTenant($guia->empresa), 403);

        $guia->load(['empresa', 'items', 'serieRelacion.sucursal', 'comprobante']);

        return view('guias.imprimir', ['g' => $guia, 'advertencia' => self::advertencia($guia)]);
    }

    /** Solo una guía ACEPTADA por SUNAT ampara el traslado: cualquier otra se imprime con una marca visible. */
    public static function advertencia(GuiaRemision $g): ?string
    {
        return match (true) {
            $g->correlativo === null => 'BORRADOR · AÚN NO EMITIDA · SIN VALOR TRIBUTARIO',
            ($g->empresa->usaSimulador() || in_array($g->pse_entorno ?? $g->empresa->pse_entorno, ['simulado', 'beta'], true)) && ! in_array($g->estado, [EstadoComprobante::Rechazado], true) => 'DOCUMENTO DE PRUEBA · SIN VALOR TRIBUTARIO',
            in_array($g->estado, [EstadoComprobante::Aceptado, EstadoComprobante::Observado], true) => null,
            $g->estado === EstadoComprobante::Rechazado => 'RECHAZADA POR SUNAT · NO AMPARA EL TRASLADO',
            default => 'PENDIENTE DE ENVÍO A SUNAT · AÚN NO AMPARA EL TRASLADO',
        };
    }
}
