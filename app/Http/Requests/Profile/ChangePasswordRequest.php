<?php

namespace App\Http\Requests\Profile;

use App\Support\Auth\DefaultPassword;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Changing one's own password (My profile, POST /api/v1/me/password).
 *
 * Eight to 72 characters - the same length the office's login screens ask
 * for (72 is where bcrypt stops reading) - with at least one letter and one
 * number. Whether the current password is right is checked by
 * AccountProfileService, not here, so both surfaces refuse it the same way.
 */
class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::messagesFor();
    }

    /** @return array<string, mixed> */
    public static function rulesFor(string $prefix = ''): array
    {
        return [
            "{$prefix}current_password" => ['required', 'string'],
            "{$prefix}password" => [
                'required', 'string', 'max:72', 'confirmed', "different:{$prefix}current_password",
                Password::min(8)->letters()->numbers(),
                // The shared starting password (DefaultPassword) is never one to keep.
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && DefaultPassword::is($value)) {
                        $fail(__('Choose your own password, not the starting one the school gave.'));
                    }
                },
            ],
        ];
    }

    /** @return array<string, string> */
    public static function messagesFor(string $prefix = ''): array
    {
        return [
            "{$prefix}current_password.required" => __('Type the password you use now.'),
            "{$prefix}password.required" => __('Type a new password.'),
            "{$prefix}password.max" => __('Keep the new password to 72 characters or fewer.'),
            "{$prefix}password.confirmed" => __('The two new passwords are not the same. Type them again.'),
            "{$prefix}password.different" => __('The new password must be different from the one you use now.'),
            "{$prefix}password.min" => __('The new password needs at least 8 characters.'),
            // The Password rule reports these as "password.letters" and
            // "password.numbers", so the key carries the rule's own prefix.
            "{$prefix}password.password.letters" => __('The new password needs at least one letter.'),
            "{$prefix}password.password.numbers" => __('The new password needs at least one number.'),
        ];
    }
}
