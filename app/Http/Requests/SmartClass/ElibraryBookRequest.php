<?php

namespace App\Http\Requests\SmartClass;

use App\Services\SmartClass\ElibraryBooks;
use App\Services\SmartClass\ElibraryFiles;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * A book zip upload from the Manage page's browser reader
 * (docs/design/elibrary-flipbook-plan.md 14.3): starting a book
 * (smartclass.elibrary.manage.books.start), its pages
 * (….books.pages) and a further part (….books.parts).
 *
 * Only the shape is checked here. What book.json says, what the pages really
 * are (WebP by their bytes, the size from E-library settings) and where the
 * book may go are ElibraryBooks' checks, the same for every surface.
 *
 * Always answered as JSON - 422 {message, errors} - since the browser's zip
 * reader shows `message` in its centred modal.
 */
class ElibraryBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->can('elibrary.manage') || $user->can('elibrary.general'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'smartclass.elibrary.manage.books.pages' => [
                'pages' => ['required', 'array', 'min:1', 'max:'.ElibraryBooks::MAX_PAGES_PER_REQUEST],
                'pages.*' => ['file'],
            ],
            'smartclass.elibrary.manage.books.parts' => [
                'page_count' => ['required', 'integer', 'min:1'],
                'book' => ['required', 'string', 'max:1000000'],
            ],
            default => [
                'subject_id' => ['required', 'integer'],
                'chapter_id' => ['nullable', 'integer'],
                'topic_id' => ['nullable', 'integer'],
                'title' => ['nullable', 'string', 'max:'.ElibraryBooks::TITLE_MAX],
                'author' => ['nullable', 'string', 'max:150'],
                'language' => ['nullable', 'string', 'max:50'],
                'for_staff' => ['boolean'],
                'for_parents' => ['boolean'],
                'for_students' => ['boolean'],
                'page_count' => ['required', 'integer', 'min:1'],
                'book' => ['required', 'string', 'max:1000000'],
                'cover' => ['nullable', 'file', 'max:'.(int) ceil(ElibraryFiles::COVER_MAX_BYTES / 1024)],
            ],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            // An over-limit POST arrives with no files at all (PHP drops the body).
            'pages.required' => __('This batch was too big for the server, so no pages arrived. Send fewer pages at once, or make the pages smaller.'),
            'pages.max' => __('Up to :max pages can be sent at once.', ['max' => ElibraryBooks::MAX_PAGES_PER_REQUEST]),
            'book.required' => __('book.json is missing from the zip.'),
            'page_count.min' => __('This flip book zip has no pages.'),
            'cover.max' => __('A cover photo can be at most 2 MB.'),
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        $errors = $validator->errors();

        throw new HttpResponseException(response()->json([
            'message' => (string) $errors->first(),
            'errors' => $errors->toArray(),
        ], 422));
    }
}
