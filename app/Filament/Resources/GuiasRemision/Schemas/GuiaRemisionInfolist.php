<?php

namespace App\Filament\Resources\GuiasRemision\Schemas;

use App\Enums\ModalidadTraslado;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Models\GuiaRemision;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class GuiaRemisionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $privado = fn (GuiaRemision $r) => $r->modalidad === ModalidadTraslado::Privado;

        return $schema->columns(1)->components([
            Section::make('Guía de remisión')->columns(['default' => 2, 'md' => 4])->schema([
                TextEntry::make('numero')->label('Número')->weight('bold')->copyable(),
                TextEntry::make('estado')->badge(),
                TextEntry::make('fecha_emision')->label('Emisión')->date('d/m/Y'),
                TextEntry::make('fecha_inicio_traslado')->label('Inicio del traslado')->date('d/m/Y'),
                TextEntry::make('motivo')->label('Motivo')->formatStateUsing(fn ($state, GuiaRemision $r) => $r->motivo->getLabel().($r->motivo_descripcion ? ': '.$r->motivo_descripcion : ''))->columnSpan(2),
                TextEntry::make('peso_bruto')->label('Peso bruto')->formatStateUsing(fn ($state, GuiaRemision $r) => rtrim(rtrim((string) $state, '0'), '.').' '.($r->unidad_peso === 'KGM' ? 'kg' : $r->unidad_peso)),
                TextEntry::make('comprobante.numero')->label('Comprobante')->color('primary')->placeholder('-')
                    ->url(fn (GuiaRemision $r) => $r->comprobante_id ? ComprobanteResource::getUrl('view', ['record' => $r->comprobante_id]) : null),
                TextEntry::make('sunat_mensaje')->label('Respuesta de SUNAT')->columnSpanFull()
                    ->visible(fn (GuiaRemision $r) => filled($r->sunat_mensaje))
                    ->color(fn (GuiaRemision $r) => $r->estado->getColor()),
            ]),

            Section::make('Destinatario')->columns(['default' => 2, 'md' => 3])->schema([
                TextEntry::make('destinatario_razon_social')->label('Nombre o razón social')->columnSpan(['md' => 2]),
                TextEntry::make('destinatario_numero_documento')->label('Documento'),
            ]),

            Section::make('Transporte')->columns(['default' => 2, 'md' => 3])->schema([
                TextEntry::make('modalidad')->label('Modalidad')->formatStateUsing(fn ($state, GuiaRemision $r) => $r->modalidad->getLabel())->columnSpanFull(),
                TextEntry::make('transportista_razon_social')->label('Empresa de transporte')->visible(fn (GuiaRemision $r) => ! $privado($r)),
                TextEntry::make('transportista_ruc')->label('RUC')->visible(fn (GuiaRemision $r) => ! $privado($r)),
                TextEntry::make('vehiculo_placa')->label('Placa')->visible($privado),
                TextEntry::make('conductor_nombres')->label('Conductor')->visible($privado)
                    ->formatStateUsing(fn ($state, GuiaRemision $r) => trim($r->conductor_nombres.' '.$r->conductor_apellidos)),
                TextEntry::make('conductor_numero_documento')->label('Documento')->visible($privado),
                TextEntry::make('conductor_licencia')->label('Licencia')->visible($privado),
            ]),

            Section::make('Partida y llegada')->columns(['default' => 1, 'md' => 2])->schema([
                TextEntry::make('partida_direccion')->label('Partida')->formatStateUsing(fn ($state, GuiaRemision $r) => "{$state} (ubigeo {$r->partida_ubigeo})"),
                TextEntry::make('llegada_direccion')->label('Llegada')->formatStateUsing(fn ($state, GuiaRemision $r) => "{$state} (ubigeo {$r->llegada_ubigeo})"),
            ]),

            Section::make('Bienes')->schema([
                RepeatableEntry::make('items')->hiddenLabel()->table([
                    TableColumn::make('Código'),
                    TableColumn::make('Descripción'),
                    TableColumn::make('Unidad'),
                    TableColumn::make('Cantidad')->alignEnd(),
                ])->schema([
                    TextEntry::make('codigo')->placeholder('-'),
                    TextEntry::make('descripcion'),
                    TextEntry::make('unidad_medida'),
                    TextEntry::make('cantidad')->formatStateUsing(fn ($state) => rtrim(rtrim((string) $state, '0'), '.')),
                ]),
            ]),
        ]);
    }
}
