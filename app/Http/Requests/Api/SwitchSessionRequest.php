<?php

namespace App\Http\Requests\Api;

use App\Models\AcademicSession;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /sessions/switch - the app's session switch.
 *
 * `academic_session_id` must be sent: a session of the caller's own school,
 * or null to follow the school default again. A session of another school
 * reads as not found, so its id tells the caller nothing.
 */
class SwitchSessionRequest extends FormRequest
{
    private ?AcademicSession $chosen = null;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'academic_session_id' => ['present', 'nullable', 'integer'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $id = $this->input('academic_session_id');

                if ($validator->errors()->isNotEmpty() || $id === null) {
                    return;
                }

                // The school scope (BelongsToSchool) keeps this to the
                // caller's own school; a removed session is not found either.
                $this->chosen = AcademicSession::query()->find((int) $id);

                if ($this->chosen === null) {
                    $validator->errors()->add('academic_session_id', __('This session does not exist in your school.'));
                }
            },
        ];
    }

    /** The chosen session, or null to follow the school default. */
    public function chosenSession(): ?AcademicSession
    {
        return $this->chosen;
    }
}
