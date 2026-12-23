<?php

namespace App\Http\Requests\Profile;

use App\Services\AccountProfileService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * My profile: the name and mobile a person may change about themselves
 * (PROJECT_PLAN.md 13.4). The screen (Livewire\Account\MyProfile) validates
 * with the same rulesFor(), so PATCH /api/v1/me/profile and the page cannot
 * drift apart.
 *
 * What is NOT here is the point: email, role, school and permissions are the
 * office's, on the login screens. The API refuses them outright rather than
 * dropping them quietly, so a client never believes it changed one.
 */
class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor(app(AccountProfileService::class)->kind($this->user()), partial: true) + [
            'email' => ['prohibited'],
            'role' => ['prohibited'],
            'role_id' => ['prohibited'],
            'school_id' => ['prohibited'],
            'password' => ['prohibited'],
            'abilities' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::messagesFor() + [
            'email.prohibited' => __('Your sign-in email cannot be changed here. Ask the school admin.'),
            'role.prohibited' => __('Your role cannot be changed here. Ask the school admin.'),
            'role_id.prohibited' => __('Your role cannot be changed here. Ask the school admin.'),
            'school_id.prohibited' => __('Your school cannot be changed here.'),
            'password.prohibited' => __('Change your password with POST /me/password.'),
            'abilities.prohibited' => __('Your permissions cannot be changed here. Ask the school admin.'),
        ];
    }

    /**
     * The rules for one kind of person (AccountProfileService::KIND_*).
     *
     * A member of staff has a first, middle and last name on their staff
     * record, exactly as the staff form asks; a parent and an office login
     * have one name. Mobile is required where the person's own record
     * requires it (staff, parents) and optional for an office login.
     *
     * @param  bool  $partial  PATCH: a field left out keeps its value
     * @return array<string, list<string>>
     */
    public static function rulesFor(string $kind, string $prefix = '', bool $partial = false): array
    {
        $mobile = ['digits:10', 'regex:/^[6-9]/'];

        $rules = match ($kind) {
            AccountProfileService::KIND_STAFF => [
                'first_name' => ['required', 'string', 'max:60'],
                'middle_name' => ['nullable', 'string', 'max:60'],
                'last_name' => ['required', 'string', 'max:60'],
                'mobile' => ['required', ...$mobile],
            ],
            AccountProfileService::KIND_PARENT => [
                'name' => ['required', 'string', 'max:120'],
                'mobile' => ['required', ...$mobile],
            ],
            default => [
                'name' => ['required', 'string', 'max:255'],
                'mobile' => ['nullable', ...$mobile],
            ],
        };

        $prefixed = [];

        foreach ($rules as $field => $fieldRules) {
            $prefixed[$prefix.$field] = $partial ? ['sometimes', ...$fieldRules] : $fieldRules;
        }

        return $prefixed;
    }

    /**
     * Said simply - a class-10 student should understand every one.
     *
     * @return array<string, string>
     */
    public static function messagesFor(string $prefix = ''): array
    {
        return [
            "{$prefix}first_name.required" => __('Type your first name.'),
            "{$prefix}last_name.required" => __('Type your last name.'),
            "{$prefix}name.required" => __('Type your name.'),
            "{$prefix}mobile.required" => __('Type your mobile number.'),
            "{$prefix}mobile.digits" => __('A mobile number has 10 digits.'),
            "{$prefix}mobile.regex" => __('A mobile number starts with 6, 7, 8 or 9.'),
        ];
    }
}
