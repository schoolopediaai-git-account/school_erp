<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\StudentRequest;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Foundation\Http\FormRequest;

/**
 * An admission taken on a phone.
 *
 * **The rules are the screen's**, straight out of StudentRequest, so a value
 * the admission form would refuse at a desk is refused here too and neither
 * can drift (PROJECT_PLAN.md 13.4). What this class adds is the two things a
 * phone cannot reasonably ask for:
 *
 *   - **the defaults the blank form opens with** - today's date, a new
 *     admission, Indian, active, the father as the emergency contact - so a
 *     thumb types the sixteen facts that are actually this child's and not
 *     the four that are every child's;
 *   - **the fields it never sends at all**. The office fills the previous
 *     school, the health notes, the optional identifiers and the rest on the
 *     web, where there is a keyboard. A field left out is simply not touched:
 *     the rules below are `sometimes`, so nothing here overwrites with null.
 *
 * Everything else - which codes exist, what a transfer needs, an Indian
 * mobile number - is the same rule object the screen validates against.
 */
class AdmitStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * The screen's rules, with every field the phone did not send made
     * optional - except the ones that are required, or required once another
     * answer makes them so. A transfer still has to name the school it came
     * from, and CWSN still has to carry a UDISE number, whether the request came from
     * a desk or a corridor.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = StudentRequest::rulesFor();
        $sent = $this->all();

        // The district is a choice from /districts now (permanent_district_id),
        // but an app built before that sends the name as text. It is still
        // taken: the model matches it to the list within the state, or adds
        // it as the school's own district, so no older phone stops admitting.
        if (! array_key_exists('permanent_district_id', $sent) && array_key_exists('permanent_district', $sent)) {
            unset($rules['permanent_district_id']);
            $rules['permanent_district'] = ['required', 'string', 'max:80'];
        }

        foreach ($rules as $field => $rule) {
            if (array_key_exists($field, $sent) || self::isRequired($rule)) {
                continue;
            }

            // Not sent, and nothing makes it required: leave it alone rather
            // than validating - and then writing - a null over a field this
            // client was never asked about.
            $rules[$field] = ['sometimes', ...(array) $rule];
        }

        return $rules;
    }

    /** `required`, `required_if`, `required_with` - any of them. */
    private static function isRequired(mixed $rule): bool
    {
        foreach ((array) $rule as $one) {
            if (is_string($one) && str_starts_with($one, 'required')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The blank form's own defaults (StudentForm::blankForm), then the
     * screen's emergency-contact rule: a contact named as the father or the
     * mother takes that parent's name and mobile, so the two can never
     * disagree and nobody types them twice.
     */
    protected function prepareForValidation(): void
    {
        $catalogue = app(LookupCatalogue::class);

        $this->merge(array_filter([
            'admission_date' => $this->input('admission_date') ?: now()->toDateString(),
            'admission_type_code' => $this->input('admission_type_code')
                ?: $catalogue->firstMappedTo('admission_type', 'NEW'),
            'nationality' => $this->input('nationality') ?: 'IN',
            'status_code' => $this->input('status_code')
                ?: $catalogue->firstMappedTo('student_status', 'ACTIVE'),
            'emergency_source' => $this->input('emergency_source') ?: 'FATHER',
        ], fn ($value) => $value !== null));

        $this->replace(StudentRequest::withEmergencyFromParent($this->all()));
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return StudentRequest::messagesFor();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return StudentRequest::attributeNames();
    }
}
