<?php

namespace App\Http\Requests\Api;

use App\Support\Access\TeachingScope;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The member of staff who met the parent marks the meeting done, from the
 * app's Assigned screen (POST /assigned/appointments/{id}/done). The rules
 * live in AppointmentService::markDoneByMeetingStaff.
 */
class AssignedAppointmentDoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ! app(TeachingScope::class)->isParent($this->user());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'note.max' => __('Keep the note under 2000 letters.'),
        ];
    }
}
