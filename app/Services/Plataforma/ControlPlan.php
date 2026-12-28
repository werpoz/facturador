<?php

namespace App\Services\Plataforma;

use App\Enums\AlExceder;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\GuiaRemision;
use App\Models\Suscripcion;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** What a company's subscription allows. A company without a subscription has no limits. */
class ControlPlan
{
    private const CACHE = 'control_plan';

    public function suscripcion(Empresa $empresa): ?Suscripcion
    {
        return Suscripcion::query()->where('empresa_id', $empresa->id)->first();
    }

    /** Numbered invoices, receipts, notes and dispatch guides between two dates. */
    public function documentos(int $empresaId, Carbon $desde, ?Carbon $hasta = null): int
    {
        return collect([Comprobante::class, GuiaRemision::class])->sum(fn (string $modelo) => $modelo::query()
            ->withoutGlobalScopes() // the platform panel counts companies other than the current tenant
            ->where('empresa_id', $empresaId)
            ->whereNotNull('correlativo')
            ->where('emitido_at', '>=', $desde)
            ->when($hasta, fn ($q) => $q->where('emitido_at', '<', $hasta))
            ->count());
    }

    public function usados(Suscripcion $s): int
    {
        return $this->documentos($s->empresa_id, $s->inicioDelPeriodo());
    }

    public function excedentes(Suscripcion $s): int
    {
        return $s->limite_documentos === null ? 0 : max(0, $this->usados($s) - $s->limite_documentos);
    }

    /** Excess documents of the last closed monthly period, which is what gets charged. */
    public function excedentesDelPeriodoAnterior(Suscripcion $s): int
    {
        $actual = $s->inicioDelPeriodo();
        if ($s->limite_documentos === null || $s->al_exceder !== AlExceder::Cobrar || $actual->lte($s->inicio)) {
            return 0;
        }

        $anterior = $s->inicioDelPeriodo($actual->copy()->subDay());

        return max(0, $this->documentos($s->empresa_id, $anterior, $actual) - $s->limite_documentos);
    }

    /** Whether the plan allows one more user. Platform owners do not count. */
    public function puedeAgregarUsuario(Empresa $empresa): bool
    {
        $limite = $this->suscripcion($empresa)?->limite_usuarios;

        return $limite === null || $empresa->users()->where('es_superadmin', false)->count() < $limite;
    }

    public const AVISO_PORCENTAJE = 0.8;

    public const AVISO_DIAS = 5;

    /** What to tell the client before (or once) something stops working; null if all is well. */
    public function aviso(Empresa $empresa): ?array
    {
        if ($motivo = $this->motivoSoloLectura($empresa)) {
            return ['bloqueado' => true, 'texto' => "Solo lectura. {$motivo}"];
        }

        $s = $this->suscripcion($empresa);
        if (! $s) {
            return null;
        }

        $textos = [];
        $dias = (int) today()->diffInDays($s->vence);
        if ($dias <= self::AVISO_DIAS) {
            $textos[] = $dias === 0 ? 'Tu suscripción vence hoy.' : "Tu suscripción vence el {$s->vence->format('d/m/Y')}.";
        }

        if ($s->limite_documentos !== null && ($usados = $this->usados($s)) >= $s->limite_documentos * self::AVISO_PORCENTAJE) {
            $textos[] = $usados > $s->limite_documentos
                ? 'Pasaste el tope: '.($usados - $s->limite_documentos).' documentos extra se cobrarán a S/ '.(float) $s->precio_excedente.' cada uno.'
                : "Llevas {$usados} de {$s->limite_documentos} documentos de este periodo.";
        }

        return $textos ? ['bloqueado' => false, 'texto' => implode(' ', $textos)] : null;
    }

    /** Why the company is read-only, or null if it can work normally. */
    public function motivoSoloLectura(Empresa $empresa): ?string
    {
        // Asked many times per page, so remembered for the current request
        $cache = request()->attributes->get(self::CACHE, []);
        if (! array_key_exists($empresa->id, $cache)) {
            $s = $this->suscripcion($empresa);
            $cache[$empresa->id] = $this->suspension($empresa) ?? ($s ? $this->motivo($s) : null);
            request()->attributes->set(self::CACHE, $cache);
        }

        return $cache[$empresa->id];
    }

    public function suspension(Empresa $empresa): ?string
    {
        $motivo = Empresa::query()->whereKey($empresa->id)->value('suspendida_motivo');

        return $motivo === null ? null : "Tu cuenta está suspendida: {$motivo}";
    }

    private function motivo(Suscripcion $s): ?string
    {
        if ($s->vencida()) {
            return "Tu suscripción venció el {$s->vence->format('d/m/Y')}. Regulariza el pago para volver a registrar.";
        }
        if ($s->al_exceder === AlExceder::Bloquear && $s->limite_documentos !== null && $this->usados($s) >= $s->limite_documentos) {
            return "Llegaste al tope de {$s->limite_documentos} documentos de este periodo. Amplía tu plan para volver a registrar.";
        }

        return null;
    }

    /**
     * Locks the company's subscription until the transaction ends. It must be the first statement of
     * any transaction that issues: a plain read before it would freeze an older view of the data
     * (REPEATABLE READ), and the documents issued meanwhile would not be counted.
     */
    public function bloquear(int $empresaId): ?Suscripcion
    {
        return Suscripcion::query()->where('empresa_id', $empresaId)->lockForUpdate()->first();
    }

    /** Call inside the issuing transaction, only when a document is about to get its number. */
    public function exigirPuedeEmitir(Empresa $empresa): void
    {
        $s = $this->bloquear($empresa->id);

        if ($motivo = $this->suspension($empresa) ?? ($s ? $this->motivo($s) : null)) {
            throw ValidationException::withMessages(['plan' => $motivo]);
        }
    }

    public static function olvidar(): void
    {
        request()->attributes->remove(self::CACHE);
    }
}
