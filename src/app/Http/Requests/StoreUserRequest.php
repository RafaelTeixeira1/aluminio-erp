<?php

namespace App\Http\Requests;

use App\Support\PasswordRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $userId = $this->route('user')?->id;
        $passwordRules = [$userId ? 'nullable' : 'required', ...PasswordRules::forNewPassword()];

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,' . ($userId ?? 'NULL')],
            'password' => $passwordRules,
            'profile' => ['required', 'in:admin,vendedor,estoquista,operador'],
            'active' => ['nullable', 'boolean'],
        ];
    }
}
