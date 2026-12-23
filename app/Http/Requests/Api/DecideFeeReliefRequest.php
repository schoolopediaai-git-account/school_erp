<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Approve or refuse a waive off / concession request from the app
 * (director-app-contract.md 3). A refusal needs a note - the asker is told
 * why; an approval may carry one. Who may decide, and whether the request
 * is still waiting, are FeeReliefApprovalService's, the same as the web page.
 */
class DecideFeeReliefRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $refusing = $this->routeIs('api.fees.relief-requests.refuse');

        return [
            'note' => $refusing
                ? ['required', 'string', 'min:3', 'max:300']
                : ['nullable', 'string', 'max:300'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'note.required' => __('Say why it is refused.'),
            'note.min' => __('Say why it is refused.'),
        ];
    }
}
