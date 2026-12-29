<?php

namespace App\Http\Controllers;

use App\Enums\EstadoComprobante;
use App\Models\Comprobante;
use App\Support\NumeroALetras;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ImprimirComprobanteController extends Controller
{
    public function __invoke(Request $request, Comprobante $comprobante)
    {
        $user = $request->user();

        if (! $user) {
            return redirect(Filament::getPanel('admin')->getLoginUrl());
        }

        abort_unless($user->canAccessTenant($comprobante->empresa), 403);

        return self::vista($request, $comprobante, ['a4' => '?formato=a4', 'ticket' => '?formato=ticket']);
    }

    /** @param  array{a4: string, ticket: string}  $enlaces  links of the format switch */
    public static function vista(Request $request, Comprobante $comprobante, array $enlaces): View
    {
        $comprobante->load(['empresa', 'cliente', 'items', 'cuotas', 'anticiposAplicados.anticipo', 'referencia', 'serieRelacion.sucursal']);

        return self::hoja($comprobante, $request->query('formato') === 'ticket' ? 'ticket' : 'a4', $enlaces);
    }

    /**
     * Renders the printable sheet from the relations already set on the model, which may be unsaved.
     *
     * @param  array{a4: string, ticket: string}|null  $enlaces  null hides the print and format bar
     */
    public static function hoja(Comprobante $comprobante, string $formato, ?array $enlaces): View
    {
        // Solo un comprobante ACEPTADO por SUNAT (y no simulado) tiene valor tributario.
        // Cualquier otro se imprime con una marca bien visible y SIN código QR ni hash,
        // para que nadie lo entregue a un cliente como si fuera válido.
        $advertencia = self::advertencia($comprobante);

        return view('comprobantes.imprimir', [
            'c' => $comprobante,
            'cli' => $comprobante->datosCliente(),
            'advertencia' => $advertencia,
            'qrSvg' => $advertencia ? null : self::qr($comprobante),
            // A draft edited below its advances is negative until corrected: it still has to open
            'letras' => NumeroALetras::convertir((string) max(0, (float) $comprobante->total), $comprobante->moneda->value),
            'formato' => $formato,
            'enlaces' => $enlaces,
        ]);
    }

    public static function advertencia(Comprobante $c): ?string
    {
        return match (true) {
            $c->estado === EstadoComprobante::Borrador => 'BORRADOR · AÚN NO EMITIDO · SIN VALOR TRIBUTARIO',
            $c->simulado || (($c->empresa->usaSimulador() || ($c->pse_entorno ?? $c->empresa->pse_entorno) !== 'produccion') && ! in_array($c->estado, [EstadoComprobante::Rechazado, EstadoComprobante::Anulado], true)) => 'DOCUMENTO DE PRUEBA · SIN VALOR TRIBUTARIO',
            in_array($c->estado, [EstadoComprobante::Aceptado, EstadoComprobante::Observado], true) => null,
            $c->estado === EstadoComprobante::Rechazado => 'RECHAZADO POR SUNAT · SIN VALOR TRIBUTARIO',
            $c->estado === EstadoComprobante::Anulado => 'COMPROBANTE ANULADO',
            default => 'PENDIENTE DE ENVÍO A SUNAT · AÚN SIN VALOR TRIBUTARIO',
        };
    }

    /** QR según SUNAT: RUC|TIPO|SERIE|NUMERO|IGV|TOTAL|FECHA|TIPO DOC|NUM DOC|HASH| */
    private static function qr(Comprobante $c): string
    {
        $contenido = implode('|', [
            $c->empresa->ruc,
            $c->tipo_comprobante->value,
            $c->serie,
            $c->correlativo,
            $c->igv,
            $c->total,
            $c->fecha_emision->format('Y-m-d'),
            $c->datosCliente()['tipo']->value,
            $c->datosCliente()['numero'],
            $c->hash,
        ]).'|';

        $svg = (new Writer(new ImageRenderer(new RendererStyle(220, 0), new SvgImageBackEnd)))->writeString($contenido);

        return preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
    }
}
