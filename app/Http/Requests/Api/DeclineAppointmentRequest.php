<?php

namespace App\Http\Requests\Api;

use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The desk declining: the reason from the list, by id (decline_reason_id)
 * or code (decline_reason), and a note - which the service asks for when the
 * reason works as Other.
 */
class DeclineAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'decline_reason_id' => ['required_without:decline_reason', 'nullable', 'integer'],
            'decline_reason' => ['nullable', 'string', 'max:20'],
            'decline_note' => ['nullable', 'string', 'max:'.Appointment::MAX_TEXT],
            'seen_status' => ['nullable', 'string', Rule::in(Appointment::STATUSES)],
        ];
    }
}
