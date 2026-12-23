<?php

namespace App\Http\Requests\Api\Games;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/v1/games/books (docs/design/smart-class-games-plan.md 9.4):
 * ?class_id= (an E-library class, sc_classes.id) for its class books, or
 * ?general=1 for the general books. One of the two is needed. Whether the
 * class is on the list is GameCatalogue::readableClass() (404
 * otherwise); this only shapes the query.
 */
class GameBooksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'class_id' => ['nullable', 'integer', 'min:1', 'required_without:general'],
            'general' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'class_id.required_without' => __('Choose a class or the general books.'),
        ];
    }

    public function wantsGeneral(): bool
    {
        return $this->boolean('general');
    }

    public function classId(): ?int
    {
        return $this->filled('class_id') ? $this->integer('class_id') : null;
    }
}
