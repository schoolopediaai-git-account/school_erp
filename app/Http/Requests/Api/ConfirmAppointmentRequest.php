<?php

namespace App\Http\Requests\Api;

use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The desk confirming (or moving) an appointment. `seen_status` is the
 * status the screen showed: sent, a confirm on an appointment that moved on
 * meanwhile is refused rather than read as a reschedule.
 */
class ConfirmAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'confirmed_on' => ['required', 'date_format:Y-m-d'],
            'confirmed_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'meet_staff_id' => ['nullable', 'integer'],
            'note_to_parent' => ['nullable', 'string', 'max:'.Appointment::MAX_TEXT],
            'seen_status' => ['nullable', 'string', Rule::in(Appointment::STATUSES)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['confirmed_time.regex' => __('Write the time like 10:30.')];
    }
}
