<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The shape of a TC's items, saved or issued over the API.
 *
 * Only the shape. Which items a layout has, how long each may be, dates not
 * in the future, the dues check - all of that is TransferCertificateService,
 * the same one the screen calls, so the two can never accept different TCs.
 */
class TransferCertificateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'values' => ['required', 'array'],
            'values.subjects' => ['nullable', 'array', 'max:40'],
            'values.subjects.*' => ['string', 'max:80'],
            'override_reason' => ['nullable', 'string', 'max:300'],
        ];
    }
}
