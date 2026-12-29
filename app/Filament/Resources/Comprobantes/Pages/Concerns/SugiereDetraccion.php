<?php

namespace App\Filament\Resources\Comprobantes\Pages\Concerns;

use App\Filament\Resources\Comprobantes\Schemas\ComprobanteForm;

/** Turns the detraction on by itself while the invoice is being written. */
trait SugiereDetraccion
{
    public function updatedData(mixed $value, ?string $key = null): void
    {
        ComprobanteForm::sincronizarDetraccion($this, (string) $key);
    }
}
