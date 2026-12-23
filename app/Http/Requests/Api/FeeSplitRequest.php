<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * "Pay monthly instead of quarterly" over the API: from which instalment,
 * brothers and sisters too or not, and why. A preview (GET) needs only the
 * instalment. The screens validate with the same rules (rulesFor), under
 * their own property names.
 */
class FeeSplitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor($this->isMethod('post'));
    }

    /**
     * @param  array{from?: string, siblings?: string, note?: string}  $names  the screen's property names
     * @return array<string, list<string>>
     */
    public static function rulesFor(bool $saving, array $names = []): array
    {
        return [
            ($names['from'] ?? 'from_instalment') => ['required', 'integer', 'min:1', 'max:24'],
            ($names['siblings'] ?? 'with_siblings') => ['sometimes', 'boolean'],
            ($names['note'] ?? 'note') => $saving ? ['required', 'string', 'min:3', 'max:200'] : ['nullable', 'string', 'max:200'],
        ];
    }
}
