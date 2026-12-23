<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Profile\ChangePasswordRequest;
use App\Support\Auth\DefaultPassword;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * "Choose a new password" after signing in with the shared first password.
 *
 * The same strength rule as My profile's password change (8 to 72
 * characters, a letter and a number - ChangePasswordRequest, whose messages
 * are reused too), typed twice, and never the shared password again. The
 * current password is not asked: they signed in with it a moment ago.
 */
class FirstPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $currentHash = $this->user()?->getAuthPassword();

        return [
            'password' => [
                'required', 'string', 'max:72', 'confirmed',
                Password::min(8)->letters()->numbers(),
                function (string $attribute, mixed $value, Closure $fail) use ($currentHash) {
                    if (! is_string($value)) {
                        return;
                    }

                    if (DefaultPassword::is($value)) {
                        $fail(__('That is the password the school gives everybody. Choose one only you know.'));

                        return;
                    }

                    if (is_string($currentHash) && $currentHash !== '' && Hash::check($value, $currentHash)) {
                        $fail(__('The new password must be different from the one you use now.'));
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ChangePasswordRequest::messagesFor();
    }
}
