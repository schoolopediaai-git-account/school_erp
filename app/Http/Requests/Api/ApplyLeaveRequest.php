<?php

namespace App\Http\Requests\Api;

use App\Models\LeaveRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The shape of a leave application.
 *
 * Whether the dates are inside the session, whether the person has the days,
 * whether somebody else already holds them - none of that is here. It is all
 * in LeaveService, which is also what the screen calls (G-3).
 */
class ApplyLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'staff_id' => ['nullable', 'integer', 'exists:staff,id'],
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'from_date' => ['required', 'date'],
            'to_date' => ['nullable', 'date'],
            'half_day' => ['nullable', Rule::in(LeaveRequest::HALVES)],
            'reason' => ['nullable', 'string', 'max:1000'],
            // One photo or PDF. Whether this person may attach at all, what
            // the file really is and its limit (a photo 2 MB, a PDF 3 MB)
            // are LeaveService's and Support\Files\Attachment's.
            'attachment' => ['nullable', 'file'],
        ];
    }
}
