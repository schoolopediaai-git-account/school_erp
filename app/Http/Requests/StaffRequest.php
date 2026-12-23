<?php

namespace App\Http\Requests;

use App\Rules\DistrictInState;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The one place staff validation lives (PROJECT_PLAN.md 13.4). The Livewire
 * screen reuses these rules step by step, so the form and the future
 * POST /api/v1/staff cannot drift apart.
 *
 * Date bounds repeat what <x-form.date range="..."> does in the browser. The
 * picker is a convenience; this is the enforcement.
 */
class StaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor($this->route('staff')?->id);
    }

    /**
     * Exposed statically so a Livewire component can validate the same way,
     * step by step, without rebuilding the rule set.
     *
     * @return array<string, mixed>
     */
    public static function rulesFor(?int $ignoreStaffId = null, string $prefix = ''): array
    {
        $today = now()->toDateString();

        // required_if points at another field by name, so it has to carry the
        // same prefix the Livewire component binds with ("form.").
        $ref = fn (string $field) => $prefix.$field;

        // Vocabularies come from the catalogue, not a list written here
        // (ADR-017). Retired codes still validate: editing an old record must
        // not fail on a value it already holds.
        $catalogue = app(LookupCatalogue::class);
        $vocabulary = fn (string $type) => Rule::in($catalogue->codes($type));
        $onRoll = [...$catalogue->codesMappedTo('staff_status', 'ACTIVE'), ...$catalogue->codesMappedTo('staff_status', 'ON_LEAVE')] ?: ['ACTIVE', 'ON_LEAVE'];

        return [
            // Step 1 - appointment
            'employee_code' => [
                'nullable', 'string', 'max:30',
                Rule::unique('staff', 'employee_code')->ignore($ignoreStaffId)->whereNull('deleted_at'),
            ],
            'role_id' => ['required', 'integer', 'exists:roles,id'],
            'designation_code' => ['required', $vocabulary('designation')],
            'department_code' => ['nullable', $vocabulary('department')],
            'employment_type_code' => ['required', $vocabulary('employment_type')],
            // A school can record next term's joiner today, and a file from
            // before the software existed.
            'joined_on' => ['required', 'date', 'before_or_equal:'.now()->addYear()->toDateString()],
            'status_code' => ['required', $vocabulary('staff_status')],
            // Nobody leaves before they arrive, and nobody leaves tomorrow on
            // a record you are writing today. Whoever is still on the roll -
            // any status that behaves like Active or On leave - has no date.
            'left_on' => [
                'nullable', 'required_unless:'.$ref('status_code').','.implode(',', $onRoll),
                'date', 'after_or_equal:'.$ref('joined_on'), 'before_or_equal:'.$today,
            ],
            // Why they left (owner, 2026-12-12) - written on the Staff left box;
            // here it can be read and corrected.
            'leaving_reason' => ['nullable', 'string', 'max:500'],
            'is_teaching' => ['boolean'],
            'reports_to_id' => ['nullable', 'integer', 'exists:staff,id', Rule::notIn([$ignoreStaffId])],

            // Step 2 - person
            'first_name' => ['required', 'string', 'max:60'],
            'middle_name' => ['nullable', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            // Nobody teaches at 12, and 1900 is a typo.
            'dob' => [
                'required', 'date',
                'before_or_equal:'.now()->subYears(18)->toDateString(),
                'after:'.now()->subYears(80)->toDateString(),
            ],
            'gender' => ['required', $vocabulary('gender')],
            'blood_group' => ['nullable', $vocabulary('blood_group')],
            'category_code' => ['nullable', $vocabulary('category')],
            'religion_code' => ['nullable', $vocabulary('religion')],
            'nationality' => ['nullable', $vocabulary('nationality')],
            'marital_status_code' => ['nullable', $vocabulary('marital_status')],
            'father_name' => ['nullable', 'string', 'max:120'],
            'spouse_name' => ['nullable', 'string', 'max:120'],
            'aadhaar' => ['nullable', 'digits:12'],
            // PAN is on every payroll record: five letters, four digits, a letter.
            'pan' => ['nullable', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/'],
            'is_cwsn' => ['boolean'],
            'udid' => ['nullable', 'required_if:'.$ref('is_cwsn').',true', 'string', 'max:30'],

            // Step 3 - contact
            'mobile' => ['required', 'digits:10', 'regex:/^[6-9]/'],
            'alternate_mobile' => ['nullable', 'digits:10', 'regex:/^[6-9]/'],
            'email' => [
                'nullable', 'email', 'max:255',
                Rule::unique('staff', 'email')->ignore($ignoreStaffId)->whereNull('deleted_at'),
            ],
            'current_address' => ['required', 'string', 'max:500'],
            'current_city' => ['required', 'string', 'max:80'],
            // From the district list, under the state beside it; the text
            // column is filled from the list by the model.
            'current_district_id' => ['nullable', 'integer', new DistrictInState($ref('current_state_code'))],
            'current_state_code' => ['required', $vocabulary('state')],
            'current_pin' => ['required', 'digits:6'],
            'permanent_address' => ['nullable', 'string', 'max:500'],
            'permanent_city' => ['nullable', 'string', 'max:80'],
            'permanent_district_id' => ['nullable', 'integer', new DistrictInState($ref('permanent_state_code'))],
            'permanent_state_code' => ['nullable', $vocabulary('state')],
            'permanent_pin' => ['nullable', 'digits:6'],
            // The emergency contact is optional for staff (owner, 2026-09-14) -
            // but a name alone reaches nobody, so a name brings its number.
            'emergency_name' => ['nullable', 'string', 'max:120'],
            'emergency_relationship' => ['nullable', $vocabulary('relationship')],
            'emergency_mobile' => ['nullable', 'required_with:'.$ref('emergency_name'), 'digits:10', 'regex:/^[6-9]/'],

            // Step 4 - qualification. What the board asks to see.
            'highest_qualification_code' => ['required', $vocabulary('qualification')],
            'professional_qualification' => ['nullable', 'string', 'max:120'],
            'specialisation' => ['nullable', 'string', 'max:120'],
            'subjects_taught' => ['nullable', 'required_if:'.$ref('is_teaching').',true', 'string', 'max:200'],
            'classes_taught' => ['nullable', 'string', 'max:120'],
            'experience_years' => ['nullable', 'numeric', 'min:0', 'max:60'],
            'previous_employer' => ['nullable', 'string', 'max:160'],
            'previous_designation' => ['nullable', 'string', 'max:80'],
            'is_tet_qualified' => ['boolean'],
            // A TET roll number without the flag is a data-entry slip.
            'tet_roll_no' => ['nullable', 'required_if:'.$ref('is_tet_qualified').',true', 'string', 'max:40'],
            'tet_year' => ['nullable', 'integer', 'min:2011', 'max:'.now()->year],
            // CBSE asks for 50 hours a year; more than a working year is a typo.
            'training_hours' => ['nullable', 'integer', 'min:0', 'max:2000'],
            'teacher_code' => ['nullable', 'string', 'max:30'],

            // Step 5 - statutory and bank
            'pf_uan' => ['nullable', 'digits:12'],
            'esi_number' => ['nullable', 'string', 'max:20'],
            'bank_code' => ['nullable', $vocabulary('bank')],
            'bank_account_no' => ['nullable', 'string', 'max:30'],
            'bank_ifsc' => ['nullable', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
            // The salary is Payroll's: saved through SalarySetupService, and
            // only for a user holding payroll.structure. Empty = no salary yet.
            'monthly_salary' => ['nullable', 'required_if:'.$ref('salary_breakup').',true', 'numeric', 'min:0', 'max:99999999.99'],
            'salary_breakup' => ['nullable', 'boolean'],
            'salary_template_id' => ['nullable', 'required_if:'.$ref('salary_breakup').',true', 'integer', 'exists:salary_templates,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::messageSet();
    }

    /** @return array<string, string> */
    public static function messageSet(): array
    {
        return [
            'mobile.regex' => __('An Indian mobile number starts with 6, 7, 8 or 9.'),
            'alternate_mobile.regex' => __('An Indian mobile number starts with 6, 7, 8 or 9.'),
            'emergency_mobile.regex' => __('An Indian mobile number starts with 6, 7, 8 or 9.'),
            'emergency_mobile.required_with' => __('Add a mobile number, or the school cannot reach this contact.'),
            'pan.regex' => __('A PAN looks like ABCDE1234F.'),
            'bank_ifsc.regex' => __('An IFSC looks like HDFC0001234 — four letters, a zero, then six characters.'),
            'dob.before_or_equal' => __('Staff must be at least 18 years old.'),
            'left_on.required_unless' => __('Record the date they left.'),
            'left_on.after_or_equal' => __('Nobody leaves before the day they joined.'),
            'reports_to_id.not_in' => __('Somebody cannot report to themselves.'),
            'udid.required_if' => __('A UDISE number is required once the CWSN box is ticked.'),
            'monthly_salary.required_if' => __('Type the monthly salary to break it up.'),
            'salary_template_id.required_if' => __('Pick a salary template, or untick Break up salary.'),
            'monthly_salary.numeric' => __('Type the monthly salary in rupees, like 25000.'),
            'tet_roll_no.required_if' => __('Record the TET/CTET roll number.'),
            'subjects_taught.required_if' => __('Name the subjects this teacher takes.'),
            'current_district_id.integer' => __('Pick the district. Not in the list? Use “+ Add a district” under it.'),
            'permanent_district_id.integer' => __('Pick the district. Not in the list? Use “+ Add a district” under it.'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::attributeNames();
    }

    /** @return array<string, string> */
    public static function attributeNames(): array
    {
        return [
            'role_id' => __('role'),
            'designation_code' => __('designation'),
            'department_code' => __('department'),
            'employment_type_code' => __('employment type'),
            'marital_status_code' => __('marital status'),
            'category_code' => __('category'),
            'religion_code' => __('religion'),
            'highest_qualification_code' => __('highest qualification'),
            'emergency_relationship' => __('relationship'),
            'status_code' => __('status'),
            'bank_code' => __('bank'),
            'current_state_code' => __('state'),
            'permanent_state_code' => __('state'),
            'current_district_id' => __('district'),
            'permanent_district_id' => __('district'),
            'reports_to_id' => __('reporting to'),
            'dob' => __('date of birth'),
            'joined_on' => __('date of joining'),
            'left_on' => __('date of leaving'),
            'monthly_salary' => __('monthly salary'),
            'salary_template_id' => __('salary template'),
        ];
    }
}
