<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What a mobile client must send to get a token.
 *
 * `device_name` is not decoration: it is what the owner of the account reads
 * on the "signed in devices" screen when deciding which token to revoke.
 */
class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:60'],
        ];
    }
}
