<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Models\Student;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Students -> Bulk edit (owner, 2026-12-08): the same details the Edit
 * student form changes, for many students at once, one column per detail.
 *
 * Nothing here decides a business rule of its own. A row is the student as
 * Edit loads them (StudentService::formData), with only the changed details
 * put over it, checked with the form's own rules (StudentRequest) and saved
 * through StudentService::update() - so a new board re-bills, RTE moves the
 * fees, a parent's mobile is the family's, and the activity log records
 * every change as on Edit.
 *
 * Files, photographs and brothers / sisters are not here: they are not a
 * value in a cell. Nor is the class: moving a student to another class is
 * Edit's or Promotion's job, with its fees.
 */
class StudentBulkEditService
{
    /** Boxes that hold an Aadhaar number: never sent to the page (DPDP, 8.9). */
    private const AADHAAR = ['aadhaar', 'father_aadhaar', 'mother_aadhaar'];

    /** Incomes: 50000 and 50000.00 are the same. */
    private const INCOMES = ['father_annual_income', 'mother_annual_income'];

    /** A parent's details the form does not load (StudentRequest::parentExtraRules). */
    private const PARENT_EXTRA = ['qualification_code', 'organisation', 'aadhaar'];

    /** Yes / no ticks. */
    private const FLAGS = ['is_rte', 'is_single_girl_child', 'is_single_parent', 'is_cwsn', 'needs_transport', 'current_same_as_permanent'];

    /** Details kept on this session's enrolment, not on the student. */
    private const ENROLMENT = ['section_id', 'roll_no', 'house_code', 'stream_id'];

    /**
     * When a detail changes, the details its rules read are checked too -
     * the date of birth against a new admission date, a UDID once CWSN is
     * ticked, a district under a new state.
     */
    private const ALSO_CHECK = [
        'admission_date' => ['dob'],
        'dob' => ['admission_date'],
        'is_cwsn' => ['udid'],
        'admission_type_code' => ['prev_school_name', 'tc_number'],
        'permanent_state_code' => ['permanent_district_id'],
        'current_state_code' => ['current_district_id'],
        'current_same_as_permanent' => ['current_address', 'current_city', 'current_state_code', 'current_district_id', 'current_pin'],
    ];

    public function __construct(private readonly StudentService $students) {}

    /**
     * Every detail the page can change: key (as StudentRequest names it) =>
     * label, group and the input it gets. `list` names where a dropdown's
     * values come from (the component reads it; no list is written here).
     *
     * @return array<string, array{label: string, group: string, editor: string, list?: string, max?: int}>
     */
    public static function fields(): array
    {
        $text = fn (string $label, string $group, int $max) => ['label' => $label, 'group' => $group, 'editor' => 'text', 'max' => $max];
        $pick = fn (string $label, string $group, string $list) => ['label' => $label, 'group' => $group, 'editor' => 'select', 'list' => $list];
        $tick = fn (string $label, string $group) => ['label' => $label, 'group' => $group, 'editor' => 'checkbox'];
        $date = fn (string $label, string $group) => ['label' => $label, 'group' => $group, 'editor' => 'date'];
        $phone = fn (string $label, string $group) => ['label' => $label, 'group' => $group, 'editor' => 'phone'];

        return [
            // Student
            'first_name' => $text(__('First name'), 'student', 60),
            'middle_name' => $text(__('Middle name'), 'student', 60),
            'last_name' => $text(__('Last name'), 'student', 60),
            'dob' => $date(__('Date of birth'), 'student'),
            'gender' => $pick(__('Gender'), 'student', 'lookup:gender'),
            'blood_group' => $pick(__('Blood group'), 'student', 'lookup:blood_group'),
            'place_of_birth' => $text(__('Place of birth'), 'student', 80),
            'nationality' => $pick(__('Nationality'), 'student', 'lookup:nationality'),
            'mother_tongue_code' => $pick(__('Mother tongue'), 'student', 'lookup:mother_tongue'),
            'aadhaar' => ['label' => __('Aadhaar'), 'group' => 'student', 'editor' => 'aadhaar', 'max' => 12],
            'apaar_id' => $text(__('APAAR ID'), 'student', 30),
            'pen' => $text(__('PEN'), 'student', 30),
            'identification_mark_1' => $text(__('Identification mark 1'), 'student', 120),
            'identification_mark_2' => $text(__('Identification mark 2'), 'student', 120),
            'is_single_girl_child' => $tick(__('Single girl child'), 'student'),
            'is_single_parent' => $tick(__('Single parent'), 'student'),
            'is_cwsn' => $tick(__('CWSN'), 'student'),
            'udid' => $text(__('UDID number'), 'student', 30),

            // Admission
            'admission_no' => $text(__('Admission no'), 'admission', 30),
            'admission_date' => $date(__('Admission date'), 'admission'),
            'admission_type_code' => $pick(__('Admission type'), 'admission', 'lookup:admission_type'),
            'board_code' => $pick(__('Board'), 'admission', 'boards'),
            'board_reg_no' => $text(__('Board registration no'), 'admission', 40),
            'is_rte' => $tick(__('RTE'), 'admission'),
            'concession_type_code' => $pick(__('Fee concession'), 'admission', 'lookup:concession_type'),
            'status_code' => $pick(__('Status'), 'admission', 'statuses'),

            // Class (this session)
            'section_id' => $pick(__('Section'), 'class', 'sections'),
            'roll_no' => $text(__('Roll no'), 'class', 10),
            'house_code' => $pick(__('House'), 'class', 'lookup:house'),
            'stream_id' => $pick(__('Stream'), 'class', 'streams'),

            'category_code' => $pick(__('Category'), 'student', 'lookup:category'),
            'religion_code' => $pick(__('Religion'), 'student', 'lookup:religion'),

            // Parents
            'father_name' => $text(__('Father’s name'), 'parents', 120),
            'father_mobile' => $phone(__('Father’s mobile'), 'parents'),
            'father_email' => ['label' => __('Father’s email'), 'group' => 'parents', 'editor' => 'email', 'max' => 255],
            'father_occupation' => $text(__('Father’s occupation'), 'parents', 80),
            'father_annual_income' => ['label' => __('Father’s yearly income'), 'group' => 'parents', 'editor' => 'number'],
            'father_qualification_code' => $pick(__('Father’s qualification'), 'parents', 'lookup:qualification'),
            'father_organisation' => $text(__('Father’s workplace'), 'parents', 120),
            'father_aadhaar' => ['label' => __('Father’s Aadhaar'), 'group' => 'parents', 'editor' => 'aadhaar', 'max' => 12],
            'mother_name' => $text(__('Mother’s name'), 'parents', 120),
            'mother_mobile' => $phone(__('Mother’s mobile'), 'parents'),
            'mother_email' => ['label' => __('Mother’s email'), 'group' => 'parents', 'editor' => 'email', 'max' => 255],
            'mother_occupation' => $text(__('Mother’s occupation'), 'parents', 80),
            'mother_annual_income' => ['label' => __('Mother’s yearly income'), 'group' => 'parents', 'editor' => 'number'],
            'mother_qualification_code' => $pick(__('Mother’s qualification'), 'parents', 'lookup:qualification'),
            'mother_organisation' => $text(__('Mother’s workplace'), 'parents', 120),
            'mother_aadhaar' => ['label' => __('Mother’s Aadhaar'), 'group' => 'parents', 'editor' => 'aadhaar', 'max' => 12],

            // Contact and address
            'permanent_address' => $text(__('Permanent address'), 'address', 500),
            'permanent_city' => $text(__('City / town / village'), 'address', 80),
            'permanent_state_code' => $pick(__('State'), 'address', 'lookup:state'),
            'permanent_district_id' => $pick(__('District'), 'address', 'districts:permanent'),
            'permanent_pin' => ['label' => __('PIN code'), 'group' => 'address', 'editor' => 'digits', 'max' => 6],
            'current_same_as_permanent' => $tick(__('Lives at permanent address'), 'address'),
            'current_address' => $text(__('Current address'), 'address', 500),
            'current_city' => $text(__('Current city / town / village'), 'address', 80),
            'current_state_code' => $pick(__('Current state'), 'address', 'lookup:state'),
            'current_district_id' => $pick(__('Current district'), 'address', 'districts:current'),
            'current_pin' => ['label' => __('Current PIN code'), 'group' => 'address', 'editor' => 'digits', 'max' => 6],
            'emergency_source' => $pick(__('Emergency contact is'), 'address', 'emergency'),
            'emergency_name' => $text(__('Emergency contact name'), 'address', 120),
            'emergency_relationship' => $pick(__('Emergency contact relation'), 'address', 'lookup:relationship'),
            'emergency_mobile' => $phone(__('Emergency mobile'), 'address'),

            // Other: previous school, health, transport
            'prev_school_name' => $text(__('Previous school'), 'other', 160),
            'prev_board_code' => $pick(__('Previous board'), 'other', 'lookup:board'),
            'prev_class_id' => $pick(__('Last class studied'), 'other', 'classes'),
            'tc_number' => $text(__('TC number'), 'other', 60),
            'tc_date' => $date(__('TC date'), 'other'),

            'allergies' => $text(__('Allergies'), 'other', 200),
            'chronic_conditions' => $text(__('Long-term illness'), 'other', 200),
            'needs_transport' => $tick(__('Needs school transport'), 'other'),
        ];
    }

    /** @return array<string, string> group key => heading, in picker order */
    public static function groups(): array
    {
        return [
            'student' => __('Student'),
            'admission' => __('Admission'),
            'class' => __('Class'),
            'address' => __('Address'),
            'parents' => __('Parents'),
            'other' => __('Other'),
        ];
    }

    public static function isFlag(string $field): bool
    {
        return in_array($field, self::FLAGS, true);
    }

    public static function isAadhaar(string $field): bool
    {
        return in_array($field, self::AADHAAR, true);
    }

    /** @return list<string> */
    public static function incomes(): array
    {
        return self::INCOMES;
    }

    /**
     * What each chosen detail holds now, as the inputs want it: a string, or
     * a bool for a tick. Aadhaar is never sent to the page (DPDP, 8.9) - its
     * box starts empty and only a number typed into it is a change.
     *
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public function current(Student $student, array $fields): array
    {
        $data = $this->formData($student);
        $values = [];

        foreach ($fields as $field) {
            $values[$field] = self::isAadhaar($field) ? null : self::normal($field, $data[$field] ?? null);
        }

        return $values;
    }

    /** A value as it is compared: trimmed text, null for blank, a bool for a tick, a number as a number. */
    public static function normal(string $field, mixed $value): mixed
    {
        if (self::isFlag($field)) {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }

        $text = trim((string) ($value ?? ''));

        if ($text === '') {
            return null;
        }

        // 50000 and 50000.00 are the same income.
        if (in_array($field, self::INCOMES, true) && is_numeric($text)) {
            return rtrim(rtrim(number_format((float) $text, 2, '.', ''), '0'), '.');
        }

        return $text;
    }

    public static function same(string $field, mixed $a, mixed $b): bool
    {
        // An empty Aadhaar box is "not changed", never "cleared".
        if (self::isAadhaar($field)) {
            return self::normal($field, $b) === null;
        }

        return self::normal($field, $a) === self::normal($field, $b);
    }

    /**
     * The changed details of one row, saved as Edit would save them.
     *
     * $changes holds only details that differ from what the page loaded;
     * one that is the same as the record now is dropped here too, so an
     * unchanged value is never written. Nothing left: nothing is saved.
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws ValidationException with the field keys, unprefixed
     * @throws DomainRefusal
     */
    public function save(Student $student, array $changes, ?int $userId = null): ?Student
    {
        $fields = self::fields();
        $current = $this->formData($student);

        $changes = array_filter(
            array_intersect_key($changes, $fields),
            fn ($value, $field) => ! self::same($field, $current[$field] ?? null, $value),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($changes === []) {
            return null;
        }

        $changes = array_map(fn ($value) => is_bool($value) ? $value : (trim((string) ($value ?? '')) === '' ? null : trim((string) $value)), $changes);

        foreach (self::FLAGS as $flag) {
            if (array_key_exists($flag, $changes)) {
                $changes[$flag] = filter_var($changes[$flag], FILTER_VALIDATE_BOOL);
            }
        }

        // An emergency contact typed by hand is somebody typed by hand: left
        // on Father or Mother, the parent's details would overwrite it.
        if (array_intersect_key($changes, array_flip(['emergency_name', 'emergency_mobile', 'emergency_relationship'])) !== []
            && ! array_key_exists('emergency_source', $changes)) {
            $changes['emergency_source'] = 'OTHER';
        }

        $payload = StudentRequest::withEmergencyFromParent(array_merge($current, $changes));

        $rules = StudentRequest::rulesFor($student->id);
        $rules['admission_no'] = StudentRequest::admissionNoRules($student);
        $rules += StudentRequest::parentExtraRules();

        Validator::make(
            $payload,
            array_intersect_key($rules, array_flip($this->toCheck(array_keys($changes)))),
            StudentRequest::messagesFor() + StudentRequest::admissionNoMessages(),
            StudentRequest::attributeNames() + array_map(fn (array $f) => mb_strtolower($f['label']), $fields),
        )->validate();

        $enrolmentChanged = array_intersect_key($changes, array_flip(self::ENROLMENT)) !== [];

        if ($enrolmentChanged) {
            // A closed session, or a section the class does not run, is refused.
            $this->students->assertEnrollmentEditable($student, $current, $changes);
        }

        return $this->students->update($student, $payload, $userId, withEnrollment: $enrolmentChanged);
    }

    /**
     * The details whose rules run for these changes: the changed ones, what
     * their rules read, a parent's name with any of their details, and the
     * emergency contact whenever a parent or the contact changes.
     *
     * @param  list<string>  $changed
     * @return list<string>
     */
    private function toCheck(array $changed): array
    {
        $check = $changed;

        foreach ($changed as $field) {
            array_push($check, ...(self::ALSO_CHECK[$field] ?? []));

            foreach (['father', 'mother'] as $parent) {
                if (str_starts_with($field, $parent.'_')) {
                    $check[] = $parent.'_name';
                    $check[] = $parent.'_mobile';
                }
            }

            if (str_starts_with($field, 'father_') || str_starts_with($field, 'mother_') || str_starts_with($field, 'emergency_')) {
                array_push($check, 'emergency_name', 'emergency_relationship', 'emergency_mobile');
            }
        }

        return array_values(array_unique($check));
    }

    /**
     * The student as Edit loads them, without the brothers and sisters: a
     * bulk edit never links or unlinks a family.
     *
     * @return array<string, mixed>
     */
    private function formData(Student $student): array
    {
        $data = $this->students->formData($student);
        unset($data['sibling_ids']);

        // What the form does not load but the family record keeps. Sent
        // back unchanged it changes nothing (writeParents writes what is sent).
        foreach (['father' => $student->father, 'mother' => $student->mother] as $prefix => $parent) {
            foreach (self::PARENT_EXTRA as $column) {
                $data["{$prefix}_{$column}"] = $parent?->{$column};
            }
        }
        $data['mother_annual_income'] = $student->mother?->annual_income;
        // A row saved before the column existed reads as ticked, as on Edit.
        $data['current_same_as_permanent'] ??= true;

        return $data;
    }
}
