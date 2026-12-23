<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Which child a parent is marking homework done (or not done) for - the body
 * of POST /homework/{id}/done, the query of DELETE. Only the shape: whether
 * the child is theirs and in that section is HomeworkService's answer.
 */
class HomeworkDoneRequest extends FormRequest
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

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'student_id.required' => __('Say which child has done it.'),
        ];
    }
}
