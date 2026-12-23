<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Refusing or rejecting something on the store's approvals over the API: a
 * reason, which goes to the person who asked. The ability is the route's.
 */
class InventoryReasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:300']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reason.required' => __('Write why, so the person who asked knows.'),
            'reason.max' => __('Keep the reason under 300 letters.'),
        ];
    }
}
