@php
    $empresa = filament()->getTenant();
    $aviso = $empresa ? app(\App\Services\Plataforma\ControlPlan::class)->aviso($empresa) : null;
@endphp
@if ($aviso)
    <div role="alert" style="margin-top: 1rem; padding: .75rem 1rem; border-radius: .5rem; font-weight: 600; border: 1px solid {{ $aviso['bloqueado'] ? '#dc2626' : '#d97706' }}; background: {{ $aviso['bloqueado'] ? '#fef2f2' : '#fffbeb' }}; color: {{ $aviso['bloqueado'] ? '#991b1b' : '#92400e' }};">
        {{ $aviso['texto'] }}
    </div>
@endif
