<?php

namespace App\Services\Facturacion;

use App\Enums\RolEmpresa;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\GuiasRemision\GuiaRemisionResource;
use App\Models\Comprobante;
use App\Models\GuiaRemision;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;

/** Avisos en la campana del panel sobre el resultado de un comprobante. */
class AvisoComprobante
{
    /** Quien lo emitió y los administradores de la empresa, sin repetir. */
    public static function destinatarios(Comprobante|GuiaRemision $c): Collection
    {
        $admins = User::query()
            ->whereHas('empresas', fn ($q) => $q->whereKey($c->empresa_id)->where('empresa_user.rol', RolEmpresa::Admin->value))
            ->get();

        $emisor = $c->user_id ? User::query()->find($c->user_id) : null;

        return $admins->when($emisor, fn (Collection $todos) => $todos->push($emisor))->unique('id')->values();
    }

    public static function enviar(Comprobante $c, string $titulo, string $cuerpo, string $color = 'danger'): void
    {
        $aviso = Notification::make()
            ->title($titulo)
            ->body($cuerpo)
            ->icon($color === 'success' ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle')
            ->color($color)
            ->actions([
                Action::make('ver')->label('Ver comprobante')->button()
                    ->url(ComprobanteResource::getUrl('view', ['record' => $c, 'tenant' => $c->empresa], panel: 'admin')),
            ])
            ->toDatabase();

        // Se guarda de inmediato (sin pasar por la cola): si la cola está caída, el aviso igual llega
        self::destinatarios($c)->each->notifyNow($aviso);
    }

    /** Aviso sobre una guía de remisión . */
    public static function enviarGuia(GuiaRemision $g, string $titulo, string $cuerpo, string $color = 'danger'): void
    {
        $aviso = Notification::make()
            ->title($titulo)
            ->body($cuerpo)
            ->icon($color === 'success' ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle')
            ->color($color)
            ->actions([
                Action::make('ver')->label('Ver guía')->button()
                    ->url(GuiaRemisionResource::getUrl('view', ['record' => $g, 'tenant' => $g->empresa], panel: 'admin')),
            ])
            ->toDatabase();

        self::destinatarios($g)->each->notifyNow($aviso);
    }
}
