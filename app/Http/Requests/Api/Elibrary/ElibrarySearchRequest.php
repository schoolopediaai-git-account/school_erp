<?php

namespace App\Http\Requests\Api\Elibrary;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /elibrary/subjects/{id}/documents?q=&page= - a general subject's PDFs,
 * searched and paged (docs/design/smart-class-elibrary-plan.md 10B).
 */
class ElibrarySearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
