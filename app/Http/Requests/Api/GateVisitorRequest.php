<?php

namespace App\Http\Requests\Api;

use App\Services\VisitorService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * A visitor written in from the gate app (POST /frontdesk/visitors,
 * multipart). The rules are VisitorService's, for the gate (VIA_GATE): one
 * answer to "what is a valid visit", the same as the Visitor book page's.
 *
 * The app sends list values as ids (visitor_type_id, purpose_id - the gate
 * contract); they are read as the codes the service speaks, and an error is
 * named after the field the app sent. `visitor_type` / `purpose` (codes) are
 * accepted as well.
 */
class GateVisitorRequest extends FormRequest
{
    /** service field => the field the app sends */
    public const FIELDS = ['visitor_type' => 'visitor_type_id', 'purpose' => 'purpose_id'];

    private const LISTS = ['visitor_type' => 'visitor_type', 'purpose' => 'visit_purpose'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $lookups = app(LookupCatalogue::class);
        $codes = [];

        foreach (self::FIELDS as $field => $idField) {
            $id = $this->input($idField);

            $codes[$field] = is_numeric($id) && in_array((int) $id, $lookups->idsOf(self::LISTS[$field]), true)
                ? $lookups->code((int) $id)
                // An id that is not on this list is no answer at all.
                : ($id !== null && $id !== '' ? '?' : $this->input($field));
        }

        $this->merge($codes);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = app(VisitorService::class)->rules(false, VisitorService::VIA_GATE, $this->all());

        // The service checks a picture; the app's camera sends jpg, png or webp.
        $rules['photo'] = ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.VisitorService::MAX_PHOTO_KB];

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...app(VisitorService::class)->messages(),
            'photo.mimes' => __('The photo must be a picture - JPG, PNG or WebP.'),
            'photo.file' => __('Take the visitor’s photo.'),
            'photo.uploaded' => __('The photo did not arrive. Take it again.'),
        ];
    }

    /** Errors named after the fields the app sent (visitor_type_id, not visitor_type). */
    protected function failedValidation(Validator $validator): void
    {
        $errors = [];

        foreach ($validator->errors()->messages() as $field => $messages) {
            $errors[self::FIELDS[$field] ?? $field] = $messages;
        }

        throw ValidationException::withMessages($errors);
    }

    /**
     * What VisitorService::checkIn() takes.
     *
     * @return array<string, mixed>
     */
    public function visit(): array
    {
        return [
            ...$this->only(['name', 'mobile', 'people_count', 'visitor_type', 'purpose', 'meet_staff_id', 'class_id', 'section_id', 'student_id', 'note']),
            'photo' => $this->file('photo'),
        ];
    }
}
