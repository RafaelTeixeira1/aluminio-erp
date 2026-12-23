<?php

namespace App\Support;

use Illuminate\Validation\Rules\Password;

/**
 * Regra única para senhas novas (cadastro, troca e API). Senhas já salvas continuam valendo.
 */
class PasswordRules
{
    public const MIN_LENGTH = 12;

    /**
     * @return array<int, mixed>
     */
    public static function forNewPassword(): array
    {
        return ['string', 'max:100', Password::min(self::MIN_LENGTH)->letters()->numbers()];
    }
}
