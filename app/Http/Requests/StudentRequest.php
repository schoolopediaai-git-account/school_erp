<?php

namespace App\Http\Requests;

use App\Support\Lookups\LookupCatalogue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The one place student validation lives (PROJECT_PLAN.md 13.4). The Livewire
 * screen reuses these rules, so the form and the future POST /api/v1/students
 * cannot drift apart.
 *
 * Date bounds repeat what <x-form.date range="..."> does in the browser. The
 * picker is a convenience; this is the enforcement.
 */
class StudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor($this->route('student')?->id);
    }

    protected function prepareForValidation(): void
    {
        $this->replace(self::withEmergencyFromParent($this->all()));
    }

    /**
     * An emergency contact chosen as the father or the mother takes that
     * parent's name and mobile as entered on Parents (owner, 2026-09-14), so
     * the two can never disagree and nobody types them twice. The screen and
     * the API both run this before validating.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withEmergencyFromParent(array $data): array
    {
        $source = $data['emergency_source'] ?? null;

        if (in_array($source, ['FATHER', 'MOTHER'], true)) {
            $parent = strtolower($source);

            $data['emergency_name'] = $data["{$parent}_name"] ?? null;
            $data['emergency_mobile'] = $data["{$parent}_mobile"] ?? null;
            $data['emergency_relationship'] = $source;
        }

        return $data;
    }

    /**
     * Exposed statically so a Livewire component can validate the same way,
     * step by step, without rebuilding the rule set.
     *
     * @return array<string, mixed>
     */
    public static function rulesFor(?int $ignoreStudentId = null, string $prefix = ''): array
    {
        $today = now()->toDateString();

        // required_if points at another field by name, so it has to carry the
        // same prefix the Livewire component binds with ("form.").
        $ref = fn (string $field) => $prefix.$field;

        // Vocabularies come from the catalogue, not from a list written here
        // (ADR-017). Retired codes are still accepted: editing an old record
        // must not fail on a value it already holds.
        $catalogue = app(LookupCatalogue::class);
        $vocabulary = fn (string $type) => Rule::in($catalogue->codes($type));

        // A transfer asks for the previous school - whatever the school calls
        // the admission types that behave like one.
        $transfer = 'required_if:'.$ref('admission_type_code').','.implode(',', $catalogue->codesMappedTo('admission_type', 'TRANSFER') ?: ['TRANSFER']);

        return [
            // Step 1 - admission
            'admission_date' => [
                'required', 'date',
                'after_or_equal:'.now()->subYear()->toDateString(),
                'before_or_equal:'.now()->addYear()->toDateString(),
            ],
            'admission_type_code' => ['required', $vocabulary('admission_type')],
            // The class master is the source of truth, so the form sends an id.
            'school_class_id' => ['required', 'integer', 'exists:school_classes,id'],
            'section_id' => ['nullable', 'integer', 'exists:sections,id'],
            'stream_code' => ['nullable', $vocabulary('stream')],
            'house_code' => ['nullable', $vocabulary('house')],
            'roll_no' => ['nullable', 'string', 'max:10'],
            'is_rte' => ['boolean'],

            // No board field: the board is the school's (ADR-019), read from
            // School details, and a copy on every student would go stale.
            'apaar_id' => ['nullable', 'string', 'max:30'],
            'pen' => ['nullable', 'string', 'max:30'],
            'board_reg_no' => ['nullable', 'string', 'max:40'],

            // Step 2 - student
            'first_name' => ['required', 'string', 'max:60'],
            'middle_name' => ['nullable', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            // A student cannot be born tomorrow, and 1900 is a typo.
            'dob' => ['required', 'date', 'before_or_equal:'.$today, 'after:'.now()->subYears(100)->toDateString()],
            'gender' => ['required', $vocabulary('gender')],
            'place_of_birth' => ['nullable', 'string', 'max:80'],
            'blood_group' => ['nullable', $vocabulary('blood_group')],
            'nationality' => ['nullable', $vocabulary('nationality')],
            'religion_code' => ['nullable', $vocabulary('religion')],
            'category_code' => ['required', $vocabulary('category')],
            'mother_tongue_code' => ['nullable', 'string', $vocabulary('mother_tongue')],
            'aadhaar' => ['nullable', 'digits:12'],
            'identification_mark_1' => ['nullable', 'string', 'max:120'],
            'identification_mark_2' => ['nullable', 'string', 'max:120'],

            'is_single_girl_child' => ['boolean'],
            'is_single_parent' => ['boolean'],
            'is_cwsn' => ['boolean'],
            // A disability ID without the flag is a data-entry slip, not a record.
            'udid' => ['nullable', 'required_if:'.$ref('is_cwsn').',true', 'string', 'max:30'],

            // Step 3 - parents
            'father_name' => ['required', 'string', 'max:120'],
            'father_mobile' => ['required', 'digits:10', 'regex:/^[6-9]/'],
            'father_email' => ['nullable', 'email', 'max:255'],
            'father_occupation' => ['nullable', 'string', 'max:80'],
            'father_annual_income' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'mother_name' => ['required', 'string', 'max:120'],
            'mother_mobile' => ['nullable', 'digits:10', 'regex:/^[6-9]/'],
            'mother_email' => ['nullable', 'email', 'max:255'],
            'mother_occupation' => ['nullable', 'string', 'max:80'],

            // Step 4 - address and emergency contact
            'permanent_address' => ['required', 'string', 'max:500'],
            'permanent_city' => ['required', 'string', 'max:80'],
            'permanent_district' => ['required', 'string', 'max:80'],
            'permanent_state_code' => ['required', $vocabulary('state')],
            'permanent_pin' => ['required', 'digits:6'],
            // Who to call: the father, the mother, or someone else. For a
            // parent the fields below are filled from Parents first
            // (withEmergencyFromParent), so these rules hold either way.
            'emergency_source' => ['nullable', Rule::in(['FATHER', 'MOTHER', 'OTHER'])],
            'emergency_name' => ['required', 'string', 'max:120'],
            'emergency_relationship' => ['required', $vocabulary('relationship')],
            'emergency_mobile' => ['required', 'digits:10', 'regex:/^[6-9]/'],

            // Step 5 - previous school. Required only for a transfer.
            'prev_school_name' => ['nullable', $transfer, 'string', 'max:160'],
            'prev_board_code' => ['nullable', $vocabulary('board')],
            // The class they were in, named by this school's class list.
            'prev_class_id' => ['nullable', 'integer', 'exists:school_classes,id'],
            'tc_number' => ['nullable', $transfer, 'string', 'max:60'],
            // The previous school already issued it, so it cannot be in the future.
            'tc_date' => ['nullable', 'date', 'before_or_equal:'.$today],

            // Step 6 - health and other
            'allergies' => ['nullable', 'string', 'max:200'],
            'chronic_conditions' => ['nullable', 'string', 'max:200'],
            'needs_transport' => ['boolean'],
            'concession_type_code' => ['nullable', $vocabulary('concession_type')],

            'status_code' => ['nullable', $vocabulary('student_status')],
        ];
    }

    /** @return array<string, string> */
    public static function messagesFor(): array
    {
        return [
            'dob.before_or_equal' => 'Date of birth cannot be in the future.',
            'dob.after' => 'Check the date of birth - that is more than 100 years ago.',
            'tc_date.before_or_equal' => 'The TC date cannot be in the future.',
            'admission_date.before_or_equal' => 'An admission date more than a year ahead is almost certainly a typo.',
            'father_mobile.regex' => 'An Indian mobile number starts with 6, 7, 8 or 9.',
            'mother_mobile.regex' => 'An Indian mobile number starts with 6, 7, 8 or 9.',
            'emergency_mobile.regex' => 'An Indian mobile number starts with 6, 7, 8 or 9.',
            'emergency_mobile.required' => 'The emergency contact needs a mobile number. For a parent, add it on the Parents step.',
            'udid.required_if' => 'A UDID is required once the student is marked CWSN.',
            'prev_school_name.required_if' => 'A transfer admission needs the previous school.',
            'tc_number.required_if' => 'A transfer admission needs the TC number.',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::messagesFor();
    }

    /** @return array<string, string> */
    public static function attributeNames(): array
    {
        return [
            'dob' => 'date of birth',
            'school_class_id' => 'class',
            'section_id' => 'section',
            'category_code' => 'category',
            'admission_type_code' => 'admission type',
            'stream_code' => 'stream',
            'house_code' => 'house',
            'permanent_state_code' => 'state',
            'prev_board_code' => 'board',
            'prev_class_id' => 'last class attended',
            'concession_type_code' => 'fee concession',
            'status_code' => 'status',
            'permanent_pin' => 'PIN code',
            'father_mobile' => 'father mobile number',
            'mother_mobile' => 'mother mobile number',
            'emergency_mobile' => 'emergency mobile number',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::attributeNames();
    }
}
