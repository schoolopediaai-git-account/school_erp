<?php

namespace App\Http\Requests\Api;

use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The shape of a parent's appointment request. Whom to meet and the slot
 * come as the list's id (meet_with_id, slot_id) or its code (meet_with,
 * slot). Whether the child is theirs, whether the day is open, whether the
 * family already asked for that day - all of that is AppointmentService's.
 */
class AskAppointmentRequest extends FormRequest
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
            'meet_with_id' => ['required_without:meet_with', 'nullable', 'integer'],
            'meet_with' => ['nullable', 'string', 'max:20'],
            'slot_id' => ['required_without:slot', 'nullable', 'integer'],
            'slot' => ['nullable', 'string', 'max:20'],
            'asked_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:'.Appointment::MAX_TEXT],
        ];
    }
}
