<?php

namespace App\Services\Plataforma;

use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\GuiaRemision;
use App\Models\PagoSuscripcion;
use App\Models\Suscripcion;
use Illuminate\Support\Collection;

/** The platform owner's numbers: who pays, who owes and who needs attention. */
class ResumenPlataforma
{
    public const MESES = 6;

    public function __construct(private ControlPlan $control) {}

    /** @return array{cobrado_mes: float, excedente: float, activas: int, por_vencer: int, solo_lectura: int} */
    public function totales(): array
    {
        $clientes = $this->clientes();

        return [
            'cobrado_mes' => (float) PagoSuscripcion::query()->whereNull('anulado_at')->whereDate('fecha', '>=', today()->startOfMonth())->sum('monto'),
            'excedente' => (float) $clientes->sum('excedente'),
            'activas' => $clientes->where('bloqueado', false)->count(),
            'por_vencer' => $clientes->where('motivo', 'Por vencer')->count(),
            'solo_lectura' => $clientes->where('bloqueado', true)->count(),
        ];
    }

    /** Companies that need a call today, blocked ones first. Without a subscription they have no limits. */
    public function porAtender(): Collection
    {
        $orden = ['Solo lectura' => 0, 'Por vencer' => 1, 'Cerca del tope' => 2, 'Sin suscripción' => 3];

        $sinPlan = Empresa::query()->whereDoesntHave('suscripcion')->get()->map(fn (Empresa $e) => [
            'id' => $e->id, 'empresa' => $e->razon_social, 'vence' => null, 'consumo' => '—', 'motivo' => 'Sin suscripción',
        ]);

        return $this->clientes()->whereNotNull('motivo')->concat($sinPlan)
            ->sortBy(fn (array $c) => $orden[$c['motivo']])->values();
    }

    /** Payments received and documents issued in each of the last months, oldest first. */
    public function porMes(): Collection
    {
        return collect(range(self::MESES - 1, 0))->map(function (int $atras) {
            $desde = today()->startOfMonth()->subMonthsNoOverflow($atras);
            $hasta = $desde->copy()->addMonthNoOverflow();

            return [
                'mes' => $desde->format('m/Y'),
                'cobrado' => (float) PagoSuscripcion::query()->whereNull('anulado_at')
                    ->whereDate('fecha', '>=', $desde)->whereDate('fecha', '<', $hasta)->sum('monto'),
                'documentos' => collect([Comprobante::class, GuiaRemision::class])->sum(fn (string $modelo) => $modelo::query()
                    ->withoutGlobalScopes()
                    ->whereNotNull('correlativo')
                    ->where('emitido_at', '>=', $desde)
                    ->where('emitido_at', '<', $hasta)
                    ->count()),
            ];
        });
    }

    private function clientes(): Collection
    {
        return Suscripcion::query()->with('empresa')->get()->map(function (Suscripcion $s) {
            $bloqueado = $this->control->motivoSoloLectura($s->empresa) !== null;
            $usados = $this->control->usados($s);

            return [
                'id' => $s->empresa_id,
                'empresa' => $s->empresa->razon_social,
                'ruc' => $s->empresa->ruc,
                'vence' => $s->vence,
                'consumo' => $usados.' / '.($s->limite_documentos ?? 'sin tope'),
                'excedente' => $this->control->excedentesDelPeriodoAnterior($s) * (float) $s->precio_excedente,
                'bloqueado' => $bloqueado,
                'motivo' => match (true) {
                    $bloqueado => 'Solo lectura',
                    today()->diffInDays($s->vence) <= ControlPlan::AVISO_DIAS => 'Por vencer',
                    $s->limite_documentos !== null && $usados >= $s->limite_documentos * ControlPlan::AVISO_PORCENTAJE => 'Cerca del tope',
                    default => null,
                },
            ];
        });
    }
}
