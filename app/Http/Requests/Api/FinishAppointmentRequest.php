<?php

namespace App\Http\Requests\Api;

use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The desk marking an appointment met, or "did not come" (no_show). */
class FinishAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'no_show' => ['sometimes', 'boolean'],
            'add_to_visitor_book' => ['sometimes', 'boolean'],
            'seen_status' => ['nullable', 'string', Rule::in(Appointment::STATUSES)],
        ];
    }
}
