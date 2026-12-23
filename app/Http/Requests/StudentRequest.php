<?php

namespace App\Http\Requests;

use App\Models\Student;
use App\Rules\BornBeforeAdmission;
use App\Rules\DistrictInState;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Closure;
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
    /** How far back an admission date may go: a student admitted in Nursery years ago, entered now. */
    public const ADMISSION_YEARS_BACK = 30;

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
     * The student statuses the form may save: every one but those that work
     * as LWTC - unless it is the status this student already has.
     *
     * @return list<string>
     */
    public static function formStatuses(?int $studentId = null): array
    {
        $catalogue = app(LookupCatalogue::class);
        $current = $studentId !== null ? Student::query()->find($studentId)?->status_code : null;
        $lwtc = array_diff($catalogue->codesMappedTo('student_status', 'LWTC'), [$current]);

        return array_values(array_diff($catalogue->codes('student_status'), $lwtc));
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
        // The current address is checked only when it differs from the
        // permanent one (the tick taken off).
        $sameAsPermanent = 'exclude_if:'.$ref('current_same_as_permanent').',true';
        $livesElsewhere = 'required_if:'.$ref('current_same_as_permanent').',false';

        $transfer = 'required_if:'.$ref('admission_type_code').','.implode(',', $catalogue->codesMappedTo('admission_type', 'TRANSFER') ?: ['TRANSFER']);

        return [
            // Step 1 - admission
            // Years back for a student already on the roll - entered late, or
            // brought over from the old system; a year ahead for next
            // session's intake. Not before the date of birth: checked on dob,
            // which comes a step later.
            'admission_date' => [
                'required', 'date',
                'after_or_equal:'.now()->subYears(self::ADMISSION_YEARS_BACK)->toDateString(),
                'before_or_equal:'.now()->addYear()->toDateString(),
            ],
            'admission_type_code' => ['required', $vocabulary('admission_type')],
            // The class master is the source of truth, so the form sends an id.
            'school_class_id' => ['required', 'integer', 'exists:school_classes,id'],
            'section_id' => ['nullable', 'integer', 'exists:sections,id'],
            // The stream row's id (the form sends it); stream_code is still
            // taken from the API and the import sheet, and turned into the id.
            'stream_id' => ['nullable', 'integer', Rule::in($catalogue->idsOf('stream'))],
            'stream_code' => ['nullable', $vocabulary('stream')],
            'house_code' => ['nullable', $vocabulary('house')],
            'roll_no' => ['nullable', 'string', 'max:10'],
            'is_rte' => ['boolean'],

            // The board this student studies under: one the school offers
            // (School details). The school's main board still decides report
            // cards, TCs and the rules (ADR-019); this only says which board
            // the student is on. Left out, the student goes on the main board.
            // A student already on a board the school no longer offers keeps
            // it until somebody changes it: the saved value is accepted too.
            'board_code' => ['nullable', 'string', Rule::in(self::boardCodesFor($ignoreStudentId))],
            'apaar_id' => ['nullable', 'string', 'max:30'],
            'pen' => ['nullable', 'string', 'max:30'],
            'board_reg_no' => ['nullable', 'string', 'max:40'],

            // Step 2 - student
            'first_name' => ['required', 'string', 'max:60'],
            'middle_name' => ['nullable', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            // A student cannot be born tomorrow, and 1900 is a typo.
            'dob' => ['required', 'date', 'before_or_equal:'.$today, 'after:'.now()->subYears(100)->toDateString(),
                new BornBeforeAdmission($ref('admission_date')),
            ],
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
            // From the district list, under the chosen state. The text column
            // beside it is filled from the list by the model.
            'permanent_district_id' => ['required', 'integer', new DistrictInState($ref('permanent_state_code'))],
            'permanent_state_code' => ['required', $vocabulary('state')],
            'permanent_pin' => ['required', 'digits:6'],
            // Where the child lives now. Ticked (the default), it is a copy of
            // the permanent address the model writes at save, so the fields
            // are not checked at all - a value left from before the tick is
            // overwritten. Unticked, they are needed like the permanent ones.
            // Not sent at all (an older API caller) counts as ticked.
            'current_same_as_permanent' => ['boolean'],
            'current_address' => [$sameAsPermanent, 'nullable', $livesElsewhere, 'string', 'max:500'],
            'current_city' => [$sameAsPermanent, 'nullable', $livesElsewhere, 'string', 'max:80'],
            'current_district_id' => [$sameAsPermanent, 'nullable', $livesElsewhere, 'integer', new DistrictInState($ref('current_state_code'))],
            'current_state_code' => [$sameAsPermanent, 'nullable', $livesElsewhere, $vocabulary('state')],
            'current_pin' => [$sameAsPermanent, 'nullable', $livesElsewhere, 'digits:6'],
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

            // LWTC is set only by Students -> Mark as LWTC (LwtcService), which
            // also takes the student off registers and opens their LWTC row;
            // a student already LWTC keeps it when the form is saved.
            'status_code' => ['nullable', Rule::in(self::formStatuses($ignoreStudentId))],
        ];
    }

    /**
     * A parent's details the admission form does not ask for but the family
     * record keeps (StudentService::writeParents): qualification, workplace,
     * Aadhaar, and the mother's income. Students -> Bulk edit changes them
     * (owner, 2026-12-08); kept apart from rulesFor() so the form and the API
     * are unchanged.
     *
     * @return array<string, mixed>
     */
    public static function parentExtraRules(): array
    {
        $qualification = Rule::in(app(LookupCatalogue::class)->codes('qualification'));
        $rules = [];

        foreach (['father', 'mother'] as $parent) {
            $rules["{$parent}_qualification_code"] = ['nullable', $qualification];
            $rules["{$parent}_organisation"] = ['nullable', 'string', 'max:120'];
            $rules["{$parent}_aadhaar"] = ['nullable', 'digits:12'];
        }

        $rules['mother_annual_income'] = ['nullable', 'numeric', 'min:0', 'max:99999999.99'];

        return $rules;
    }

    /**
     * The fields the Students list can change in place (quick edit, owner
     * 2026-10-10): what the list shows, nothing more.
     */
    public const QUICK_FIELDS = [
        'admission_no', 'first_name', 'middle_name', 'last_name', 'dob', 'is_rte', 'board_code',
        'school_class_id', 'section_id', 'roll_no', 'father_name', 'father_mobile',
        'mother_name', 'mother_mobile',
    ];

    /**
     * The shape an admission number may be changed to: letters and digits,
     * with single '-' or '/' between them. Takes every number the ERP issues
     * (SPH-00001, 00001) and an old register's (2026/0001); refuses spaces,
     * a separator at either end and anything a barcode or a file name chokes on.
     */
    public const ADMISSION_NO_PATTERN = '/^[A-Za-z0-9]+(?:[\/-][A-Za-z0-9]+)*$/';

    /**
     * Rules for an admission number typed on Edit or in a quick edit.
     *
     * Unique among this school's students, removed ones included - the
     * database key is (school_id, admission_no) over every row, and a removed
     * student's receipts and certificates still name theirs. The student's own
     * number always passes, whatever its shape: an imported register may hold
     * one this pattern would refuse, and saving the record unchanged must not
     * fail on it. Spaces at the ends are forgiven; the service trims them.
     *
     * @return list<mixed>
     */
    public static function admissionNoRules(?Student $student): array
    {
        $messages = self::admissionNoMessages();
        $schoolId = app(SchoolContext::class)->schoolId() ?? $student?->school_id;

        return [
            'bail', 'required', 'string', 'max:30',
            function (string $attribute, mixed $value, Closure $fail) use ($student, $messages) {
                $number = trim((string) $value);

                if ($student && $number === $student->admission_no) {
                    return;
                }

                if (! preg_match(self::ADMISSION_NO_PATTERN, $number)) {
                    $fail($messages['admission_no.regex']);
                }
            },
            function (string $attribute, mixed $value, Closure $fail) use ($student, $schoolId, $messages) {
                $number = trim((string) $value);

                // scope-exempt: a removed student still holds their number.
                $holder = Student::withTrashed()
                    ->where('school_id', $schoolId)
                    ->where('admission_no', $number)
                    ->when($student, fn ($q) => $q->whereKeyNot($student->id))
                    ->first(['id', 'deleted_at']);

                if ($holder) {
                    // Already through __(); only the number is filled in here.
                    $fail(strtr($messages[$holder->trashed() ? 'admission_no.removed' : 'admission_no.unique'], [':value' => $number]));
                }
            },
        ];
    }

    /** @return array<string, string> */
    public static function admissionNoMessages(): array
    {
        return [
            'admission_no.required' => __('Enter the admission number.'),
            'admission_no.max' => __('Keep the admission number to 30 characters.'),
            'admission_no.regex' => __('Use letters, numbers, - and / only.'),
            'admission_no.unique' => __('Another student already has admission number :value.'),
            'admission_no.removed' => __('Admission number :value belongs to a removed student. Restore that student, or pick another number.'),
        ];
    }

    /**
     * Rules for exactly the quick-edit fields, keyed with $prefix the way the
     * screen binds them ('quick.'). The same rules as the full form, so the
     * two cannot disagree - except the date of birth, which is checked against
     * the admission date already on the record: a quick edit does not send one.
     *
     * @return array<string, mixed>
     */
    public static function quickRules(Student $student, string $prefix = ''): array
    {
        $all = self::rulesFor($student->id, $prefix);
        $admitted = $student->admission_date?->toDateString();
        $rules = [];

        foreach (self::QUICK_FIELDS as $field) {
            $rules[$prefix.$field] = match ($field) {
                'admission_no' => self::admissionNoRules($student),
                'dob' => [
                    ...array_values(array_filter($all['dob'], fn ($rule) => ! $rule instanceof BornBeforeAdmission)),
                    function (string $attribute, mixed $value, Closure $fail) use ($admitted) {
                        if ($admitted && strtotime((string) $value) > strtotime($admitted)) {
                            $fail(__('The date of birth is after the date of admission (:date). Check the date of birth, or change the admission date on Edit.', [
                                'date' => date('d/m/Y', (int) strtotime($admitted)),
                            ]));
                        }
                    },
                ],
                default => $all[$field],
            };
        }

        return $rules;
    }

    /**
     * The boards a student may be put on: those the school offers, and the
     * one this student is already on.
     *
     * @return list<string>
     */
    public static function boardCodesFor(?int $studentId): array
    {
        $codes = app(SchoolContext::class)->school()?->offeredBoardCodes() ?? [];
        $current = $studentId ? Student::query()->find($studentId)?->board_code : null;

        return $current && ! in_array($current, $codes, true) ? [...$codes, $current] : $codes;
    }

    /** @return array<string, string> */
    public static function messagesFor(): array
    {
        return [
            'dob.before_or_equal' => __('Date of birth cannot be in the future.'),
            'dob.after' => __('Check the date of birth - that is more than 100 years ago.'),
            'tc_date.before_or_equal' => __('The TC date cannot be in the future.'),
            'admission_date.before_or_equal' => __('An admission date more than a year from now is surely a mistake. Check the year - admissions for next session can be entered up to a year ahead.'),
            'admission_date.after_or_equal' => __('An admission date more than :years years ago is surely a mistake. Check the year - for an old student, enter the day they first joined this school.', ['years' => self::ADMISSION_YEARS_BACK]),
            'father_mobile.regex' => __('An Indian mobile number starts with 6, 7, 8 or 9.'),
            'mother_mobile.regex' => __('An Indian mobile number starts with 6, 7, 8 or 9.'),
            'emergency_mobile.regex' => __('An Indian mobile number starts with 6, 7, 8 or 9.'),
            'emergency_mobile.required' => __('The emergency contact needs a mobile number. For a parent, add it on the Parents step.'),
            'board_code.in' => __('Pick one of this school\'s boards (System → School details).'),
            'udid.required_if' => __('A UDID number is needed when the student is marked CWSN.'),
            'prev_school_name.required_if' => __('A child coming from another school needs the old school\'s name.'),
            'tc_number.required_if' => __('A child coming from another school needs the TC number.'),
            'permanent_district_id.required' => __('Pick the district. Not in the list? Use “+ Add a district” under it.'),
            'permanent_district_id.integer' => __('Pick the district. Not in the list? Use “+ Add a district” under it.'),
            'current_address.required_if' => __('Type where the child lives now, or tick “Same as permanent address”.'),
            'current_city.required_if' => __('Type the city / town / village where the child lives now.'),
            'current_state_code.required_if' => __('Pick the state where the child lives now.'),
            'current_district_id.required_if' => __('Pick the district. Not in the list? Use “+ Add a district” under it.'),
            'current_district_id.integer' => __('Pick the district. Not in the list? Use “+ Add a district” under it.'),
            'current_pin.required_if' => __('Type the PIN code where the child lives now.'),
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
            'dob' => __('date of birth'),
            'school_class_id' => __('class'),
            'section_id' => __('section'),
            'category_code' => __('category'),
            'admission_type_code' => __('admission type'),
            'stream_id' => __('stream'),
            'stream_code' => __('stream'),
            'house_code' => __('house'),
            'board_code' => __('board'),
            'permanent_state_code' => __('state'),
            'permanent_district_id' => __('district'),
            'prev_board_code' => __('board'),
            'prev_class_id' => __('last class studied'),
            'concession_type_code' => __('fee concession'),
            'status_code' => __('status'),
            'permanent_pin' => __('PIN code'),
            'current_address' => __('current address'),
            'current_city' => __('city / town / village'),
            'current_state_code' => __('state'),
            'current_district_id' => __('district'),
            'current_pin' => __('PIN code'),
            'father_mobile' => __('father mobile number'),
            'mother_mobile' => __('mother mobile number'),
            'emergency_mobile' => __('emergency mobile number'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::attributeNames();
    }
}
