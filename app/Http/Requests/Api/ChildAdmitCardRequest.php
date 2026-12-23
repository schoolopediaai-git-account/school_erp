<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Which child's admit cards: `?student_id=`. Whether the child is the
 * parent's own is the controller's ParentScope check, and whether a card is
 * shown is AdmitCardService's.
 */
class ChildAdmitCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'student_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
