<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST /api/auth/login`. An account with two-factor authentication on also
 * sends `code` (from the authenticator app) or `recovery_code`.
 */
class ApiLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // signing in is open to anyone; the credentials decide
    }

    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:64'],
        ];
    }
}
