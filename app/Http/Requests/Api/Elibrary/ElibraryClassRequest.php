<?php

namespace App\Http\Requests\Api\Elibrary;

use Illuminate\Foundation\Http\FormRequest;

/**
 * An E-library call about one class (docs/design/smart-class-elibrary-plan.md
 * 3.3, 10B): class_id is an E-library class (sc_classes.id), the same for
 * everybody - staff, parents and students. Whether it is on the list is
 * ElibraryCatalogue::readableClass() (404 otherwise); this only shapes the
 * query. kind is for GET /elibrary/subjects.
 */
class ElibraryClassRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'kind' => ['sometimes', 'string', 'in:class,general'],
            'class_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function classId(): ?int
    {
        return $this->filled('class_id') ? $this->integer('class_id') : null;
    }
}
