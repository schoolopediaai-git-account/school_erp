<?php

namespace App\Http\Requests\Api;

use App\Services\ChildLeaveService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The shape of a parent's leave note for their child.
 *
 * Whether the child is theirs, whether the dates hold a school day, whether
 * another note already covers them - none of that is here. It is all in
 * ChildLeaveService (G-3).
 */
class AskChildLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'student_id' => ['required', 'integer'],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:'.ChildLeaveService::MAX_REASON],
            // What it really is, whether this person may attach at all, and
            // its size limit (a photo 2 MB, a PDF 3 MB) are ChildLeaveService's
            // and Support\Files\Attachment's, so the refusal names the kind.
            'attachment' => ['nullable', 'file'],
        ];
    }
}
