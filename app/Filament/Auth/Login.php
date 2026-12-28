<?php

namespace App\Filament\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Failed;
use Illuminate\Validation\ValidationException;

/**
 * Filament checks the second factor as a form field and fires no event when the code is wrong, so
 * whoever holds a stolen password could guess codes without leaving a trace. This reports it.
 */
class Login extends BaseLogin
{
    public function authenticate(): ?LoginResponse
    {
        $user = $this->isSubmittingMultiFactorChallenge() ? $this->getUserUndertakingMultiFactorAuthentication() : null;

        try {
            return parent::authenticate();
        } catch (ValidationException $exception) {
            // Errors outside the challenge fields come from the password check, which already fires the event
            if ($user && collect($exception->errors())->keys()->contains(fn (string $key) => str_contains($key, 'multiFactor'))) {
                event(new Failed(Filament::getAuthGuard(), $user, []));
            }

            throw $exception;
        }
    }
}
