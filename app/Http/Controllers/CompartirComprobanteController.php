<?php

namespace App\Http\Controllers;

use App\Models\Comprobante;
use App\Services\Comprobantes\CompartirComprobante;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** The customer's view of one document, reached through a signed link (see CompartirComprobante). */
class CompartirComprobanteController extends Controller
{
    public function __invoke(Request $request, Comprobante $comprobante, CompartirComprobante $compartir)
    {
        abort_if($comprobante->correlativo === null, 404);

        $expira = Carbon::createFromTimestamp((int) $request->query('expires'));

        return ImprimirComprobanteController::vista($request, $comprobante, [
            'a4' => $compartir->enlace($comprobante, 'a4', $expira),
            'ticket' => $compartir->enlace($comprobante, 'ticket', $expira),
        ]);
    }
}
