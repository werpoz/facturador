<?php

namespace App\Http\Controllers;

use App\Models\Bitacora;
use App\Models\Comprobante;
use App\Services\Facturacion\Providers\GiorProvider;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Descarga el XML firmado o el CDR de SUNAT de un comprobante, solo para quien pertenece a su empresa. */
class DescargarCpeController extends Controller
{
    public function __invoke(Request $request, Comprobante $comprobante, string $tipo)
    {
        $user = $request->user();

        if (! $user) {
            return redirect(Filament::getPanel('admin')->getLoginUrl());
        }

        abort_unless($user->canAccessTenant($comprobante->empresa), 403);

        $ruta = GiorProvider::ruta($comprobante, $tipo);
        abort_unless(Storage::disk('local')->exists($ruta), 404, 'Este comprobante no tiene ese archivo.');

        Bitacora::registrar('descargó', 'Descargó el '.strtoupper($tipo).' de '.$comprobante->etiquetaBitacora(), $comprobante);

        return Storage::disk('local')->download($ruta, basename($ruta), ['Content-Type' => 'application/xml']);
    }
}
