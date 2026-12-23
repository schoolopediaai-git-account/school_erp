<?php

namespace App\Support\Admissions;

use App\Http\Requests\StudentRequest;
use App\Models\School;
use App\Models\SchoolClass;
use App\Services\AdmissionSettingsService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The admission application's fields, named once.
 *
 * Every surface of Online Admission reads this list, so they cannot drift:
 *
 *   - the public form's steps and the staff review screen (sections(), field()),
 *   - validation (rules() - built on StudentRequest::rulesFor(), the student
 *     form's own rules, plus the few rules that belong to an application),
 *   - the printed paper form (same fields, same order, printed by type),
 *   - the JSON schema and field list Claude reads a scanned form against
 *     (readerSchema(), readerFieldGuide()), and turning its answer back into
 *     form values (fromReader()).
 *
 * The keys are the student record's own (StudentRequest) wherever the record
 * has the field, so approving an application hands `data` to
 * StudentService::admit() unchanged. Keys the student record does not have
 * are the application's own: contact_mobile, absent_parent,
 * sibling_admission_no, declaration.
 *
 * Choices always come from the school's lists (lookups) or its class master -
 * never a list written here - except the two that are about this form itself
 * (who to call in an emergency, which parent is absent), which reuse the
 * relationship list's own names for Father and Mother.
 */
class AdmissionFormCatalogue
{
    /** Staff-only fields: decided by the office when the child is admitted. */
    public const OFFICE_FIELDS = ['admission_date', 'section_id', 'house_code', 'roll_no', 'board_reg_no', 'concession_type_code', 'status_code'];

    public function __construct(
        private readonly LookupCatalogue $lookups,
        private readonly AdmissionSettingsService $settings,
        private readonly ClassSectionOptions $classSections,
    ) {}

    /**
     * The public form's steps, in order. `documents` and `submit` carry no
     * fields of their own: the document list comes from
     * AdmissionDocumentRules, and the last step is the declaration.
     *
     * @return list<array{key: string, label: string, caption: string, fields: list<string>}>
     */
    public function sections(): array
    {
        return [
            ['key' => 'child', 'label' => __('Class & child'), 'caption' => __('Who is applying, for which class'),
                'fields' => ['school_class_id', 'stream_code', 'first_name', 'middle_name', 'last_name', 'dob', 'gender', 'contact_mobile']],
            ['key' => 'student', 'label' => __('About the child'), 'caption' => __('Personal and statutory details'),
                'fields' => ['place_of_birth', 'nationality', 'religion_code', 'category_code', 'mother_tongue_code', 'blood_group', 'aadhaar', 'identification_mark_1', 'identification_mark_2', 'is_rte', 'is_single_girl_child', 'is_single_parent', 'absent_parent', 'is_cwsn', 'udid']],
            ['key' => 'parents', 'label' => __('Parents'), 'caption' => __('Father and mother'),
                'fields' => ['father_name', 'father_mobile', 'father_email', 'father_occupation', 'father_annual_income', 'mother_name', 'mother_mobile', 'mother_email', 'mother_occupation', 'sibling_admission_no']],
            ['key' => 'address', 'label' => __('Address'), 'caption' => __('Home and emergency contact'),
                'fields' => ['permanent_address', 'permanent_state_code', 'permanent_district', 'permanent_city', 'permanent_pin', 'emergency_source', 'emergency_name', 'emergency_relationship', 'emergency_mobile']],
            ['key' => 'previous', 'label' => __('Previous school'), 'caption' => __('Where the child studied before'),
                'fields' => ['admission_type_code', 'prev_school_name', 'prev_board_code', 'prev_class_id', 'tc_number', 'tc_date', 'apaar_id', 'pen']],
            ['key' => 'health', 'label' => __('Health & transport'), 'caption' => __('Medical notes and school bus'),
                'fields' => ['allergies', 'chronic_conditions', 'needs_transport']],
            ['key' => 'documents', 'label' => __('Documents'), 'caption' => __('Photographs and certificates'), 'fields' => []],
            ['key' => 'submit', 'label' => __('Review & submit'), 'caption' => __('Check and send'), 'fields' => ['declaration']],
        ];
    }

    /** The office's section on the review screen: what the school decides. */
    public function officeSection(): array
    {
        return ['key' => 'office', 'label' => __('Office'), 'caption' => __('Decided by the school at admission'), 'fields' => self::OFFICE_FIELDS];
    }

    /**
     * Every field, keyed. `type` decides how the field is drawn on screen and
     * on paper:
     *
     *   text, textarea, email, money     a line to write on
     *   date                             DD/MM/YYYY boxes on paper
     *   phone, digits                    one box per digit on paper (`digits`)
     *   lookup                           a school list (`lookup`), drawn as a
     *                                    select or radios (`widget`), tick boxes on paper
     *   class, prev_class, section       the class master
     *   flag                             yes / no
     *   choice                           Father / Mother / Someone else
     *
     * `when` hides a field until another answer calls for it.
     *
     * @return array<string, array<string, mixed>>
     */
    public function fields(): array
    {
        return [
            // Class & child
            'school_class_id' => ['label' => __('Class applied for'), 'type' => 'class', 'required' => true],
            'stream_code' => ['label' => __('Stream'), 'type' => 'lookup', 'lookup' => 'stream', 'helper' => __('Classes XI and XII only')],
            'first_name' => ['label' => __('First name'), 'type' => 'text', 'required' => true, 'boxes' => 20],
            'middle_name' => ['label' => __('Middle name'), 'type' => 'text', 'boxes' => 20],
            'last_name' => ['label' => __('Last name'), 'type' => 'text', 'required' => true, 'boxes' => 20],
            'dob' => ['label' => __('Date of birth'), 'type' => 'date', 'required' => true, 'range' => 'lifetime', 'helper' => __('As on the birth certificate')],
            'gender' => ['label' => __('Gender'), 'type' => 'lookup', 'lookup' => 'gender', 'widget' => 'radio', 'required' => true],
            'contact_mobile' => ['label' => __('Mobile number for this application'), 'type' => 'phone', 'digits' => 10, 'required' => true,
                'helper' => __('The school calls this number about the application')],

            // About the child
            'place_of_birth' => ['label' => __('Place of birth'), 'type' => 'text'],
            'nationality' => ['label' => __('Nationality'), 'type' => 'lookup', 'lookup' => 'nationality'],
            'religion_code' => ['label' => __('Religion'), 'type' => 'lookup', 'lookup' => 'religion'],
            'category_code' => ['label' => __('Category'), 'type' => 'lookup', 'lookup' => 'category', 'required' => true],
            'mother_tongue_code' => ['label' => __('Mother tongue'), 'type' => 'lookup', 'lookup' => 'mother_tongue'],
            'blood_group' => ['label' => __('Blood group'), 'type' => 'lookup', 'lookup' => 'blood_group'],
            'aadhaar' => ['label' => __('Child’s Aadhaar number'), 'type' => 'digits', 'digits' => 12, 'required' => true],
            'identification_mark_1' => ['label' => __('Identification mark 1'), 'type' => 'text'],
            'identification_mark_2' => ['label' => __('Identification mark 2'), 'type' => 'text'],
            'is_rte' => ['label' => __('Applying under the RTE :percent% quota', ['percent' => School::currentRteQuotaText()]), 'type' => 'flag'],
            'is_single_girl_child' => ['label' => __('Single girl child'), 'type' => 'flag'],
            'is_single_parent' => ['label' => __('Child of a single parent'), 'type' => 'flag'],
            'absent_parent' => ['label' => __('Which parent is not part of the family'), 'type' => 'choice', 'choices' => 'parent', 'when' => ['is_single_parent' => true],
                'helper' => __('Their photograph is then not needed')],
            'is_cwsn' => ['label' => __('Child with special needs (CWSN)'), 'type' => 'flag'],
            'udid' => ['label' => __('UDISE number'), 'type' => 'text', 'when' => ['is_cwsn' => true], 'required' => true],

            // Parents
            'father_name' => ['label' => __('Father’s full name'), 'type' => 'text', 'required' => true],
            'father_mobile' => ['label' => __('Father’s mobile'), 'type' => 'phone', 'digits' => 10, 'required' => true],
            'father_email' => ['label' => __('Father’s email'), 'type' => 'email'],
            'father_occupation' => ['label' => __('Father’s occupation'), 'type' => 'text'],
            'father_annual_income' => ['label' => __('Father’s annual income (₹)'), 'type' => 'money'],
            'mother_name' => ['label' => __('Mother’s full name'), 'type' => 'text', 'required' => true],
            'mother_mobile' => ['label' => __('Mother’s mobile'), 'type' => 'phone', 'digits' => 10],
            'mother_email' => ['label' => __('Mother’s email'), 'type' => 'email'],
            'mother_occupation' => ['label' => __('Mother’s occupation'), 'type' => 'text'],
            'sibling_admission_no' => ['label' => __('Brother or sister already in this school — admission number'), 'type' => 'text',
                'helper' => __('Optional. Helps the office link the family')],

            // Address
            'permanent_address' => ['label' => __('House / flat number and street'), 'type' => 'text', 'required' => true],
            'permanent_state_code' => ['label' => __('State'), 'type' => 'lookup', 'lookup' => 'state', 'required' => true],
            'permanent_district' => ['label' => __('District'), 'type' => 'text', 'required' => true],
            'permanent_city' => ['label' => __('City / town / village'), 'type' => 'text', 'required' => true],
            'permanent_pin' => ['label' => __('PIN code'), 'type' => 'digits', 'digits' => 6, 'required' => true],
            'emergency_source' => ['label' => __('Who to call in an emergency'), 'type' => 'choice', 'choices' => 'emergency', 'required' => true],
            'emergency_name' => ['label' => __('Emergency contact name'), 'type' => 'text', 'when' => ['emergency_source' => 'OTHER'], 'required' => true],
            'emergency_relationship' => ['label' => __('Relationship to the child'), 'type' => 'lookup', 'lookup' => 'relationship', 'when' => ['emergency_source' => 'OTHER'], 'required' => true],
            'emergency_mobile' => ['label' => __('Emergency mobile'), 'type' => 'phone', 'digits' => 10, 'when' => ['emergency_source' => 'OTHER'], 'required' => true],

            // Previous school
            'admission_type_code' => ['label' => __('Admission type'), 'type' => 'lookup', 'lookup' => 'admission_type', 'widget' => 'radio', 'required' => true],
            'prev_school_name' => ['label' => __('Previous school name'), 'type' => 'text'],
            'prev_board_code' => ['label' => __('Board of the previous school'), 'type' => 'lookup', 'lookup' => 'board'],
            'prev_class_id' => ['label' => __('Last class attended'), 'type' => 'prev_class'],
            'tc_number' => ['label' => __('Transfer certificate number'), 'type' => 'text'],
            'tc_date' => ['label' => __('Transfer certificate date'), 'type' => 'date', 'range' => 'past'],
            'apaar_id' => ['label' => __('APAAR ID'), 'type' => 'digits', 'digits' => 12, 'helper' => __('If the child has one')],
            'pen' => ['label' => __('PEN (UDISE+)'), 'type' => 'text', 'helper' => __('Permanent Education Number, from the last school')],

            // Health & transport
            'allergies' => ['label' => __('Known allergies'), 'type' => 'text', 'helper' => __('Food, medicine, insect stings')],
            'chronic_conditions' => ['label' => __('Chronic conditions'), 'type' => 'text', 'helper' => __('Asthma, epilepsy, diabetes')],
            'needs_transport' => ['label' => __('Needs school transport'), 'type' => 'flag'],

            // Submit
            'declaration' => ['label' => __('I declare that the information given is true and complete'), 'type' => 'flag', 'required' => true, 'reader' => false],

            // Office (staff only)
            'admission_date' => ['label' => __('Date of admission'), 'type' => 'date', 'range' => 'session', 'required' => true, 'reader' => false],
            'section_id' => ['label' => __('Section'), 'type' => 'section', 'reader' => false],
            'house_code' => ['label' => __('House'), 'type' => 'lookup', 'lookup' => 'house', 'reader' => false],
            'roll_no' => ['label' => __('Roll number'), 'type' => 'text', 'reader' => false],
            'board_reg_no' => ['label' => __('Board registration number'), 'type' => 'text', 'reader' => false],
            'concession_type_code' => ['label' => __('Fee concession'), 'type' => 'lookup', 'lookup' => 'concession_type', 'reader' => false],
            'status_code' => ['label' => __('Status'), 'type' => 'lookup', 'lookup' => 'student_status', 'reader' => false],
        ];
    }

    /** @return array<string, mixed> */
    public function field(string $key): array
    {
        return $this->fields()[$key] ?? ['label' => $key, 'type' => 'text'];
    }

    /** @return list<string> every field the applicant fills in, in form order */
    public function publicFields(): array
    {
        return collect($this->sections())->pluck('fields')->flatten()->values()->all();
    }

    /** @return list<string> the fields read from a scanned paper form */
    public function readerFields(): array
    {
        return array_values(array_filter($this->publicFields(), fn (string $key) => ($this->field($key)['reader'] ?? true) !== false));
    }

    /**
     * Whether a field is shown for these answers (`when`).
     *
     * @param  array<string, mixed>  $data
     */
    public function isVisible(string $key, array $data): bool
    {
        foreach ($this->field($key)['when'] ?? [] as $other => $wanted) {
            $value = $data[$other] ?? null;

            if (is_bool($wanted) ? (bool) $value !== $wanted : (string) $value !== (string) $wanted) {
                return false;
            }
        }

        return true;
    }

    /**
     * A blank application: the student form's own defaults.
     *
     * @return array<string, mixed>
     */
    public function blank(): array
    {
        return [
            'admission_type_code' => $this->lookups->firstMappedTo('admission_type', 'NEW'),
            'nationality' => 'IN',
            'is_rte' => false,
            'is_single_girl_child' => false,
            'is_single_parent' => false,
            'is_cwsn' => false,
            'needs_transport' => false,
            'emergency_source' => 'FATHER',
            'declaration' => false,
        ];
    }

    // ------------------------------------------------------------ rules

    /**
     * The rules for an application.
     *
     *   public  what the applicant fills in, the class limited to those open
     *   staff   everything, office fields included - what approval checks
     *
     * Built on StudentRequest::rulesFor(), so a field the student record has
     * is checked exactly as the admission form checks it. On top:
     *
     *   - the child's Aadhaar number is required (the Aadhaar card is a
     *     required document, so the number is at hand);
     *   - a previous school is required above the school's entry class;
     *   - contact_mobile, absent_parent, sibling_admission_no and the
     *     declaration, which belong to the application only.
     *
     * @param  array<string, mixed>  $data  the answers, for rules that depend on them
     * @return array<string, mixed>
     */
    public function rules(string $audience = 'public', string $prefix = '', array $data = []): array
    {
        $ref = fn (string $field) => $prefix.$field;
        $student = StudentRequest::rulesFor(null, $prefix);

        $keys = $audience === 'staff'
            ? [...array_diff($this->publicFields(), ['declaration']), ...self::OFFICE_FIELDS]
            : $this->publicFields();

        $rules = [];

        foreach ($keys as $key) {
            if (isset($student[$key])) {
                $rules[$key] = $student[$key];
            }
        }

        $mobile = ['digits:10', 'regex:/^[6-9]/'];

        $rules['contact_mobile'] = ['required', ...$mobile];
        $rules['aadhaar'] = ['required', 'digits:12'];
        $rules['absent_parent'] = ['nullable', 'required_if:'.$ref('is_single_parent').',true', Rule::in(['FATHER', 'MOTHER'])];
        $rules['sibling_admission_no'] = ['nullable', 'string', 'max:30'];
        $rules['apaar_id'] = ['nullable', 'digits:12'];
        // A parent writes the district as text here; the student record takes
        // an id. Approval writes the text and the model matches it to the
        // district list within the state, or adds it (SyncsDistrictNames).
        $rules['permanent_district'] = ['required', 'string', 'max:80'];

        $rules['prev_school_name'] = [
            ...(array) ($rules['prev_school_name'] ?? ['nullable', 'string', 'max:160']),
            Rule::requiredIf(fn () => $this->isAboveEntryClass($data['school_class_id'] ?? null)),
        ];

        if ($audience === 'public') {
            $rules['school_class_id'] = ['required', 'integer', Rule::in($this->settings->openClassIds())];
            $rules['declaration'] = ['accepted'];
        }

        if ($audience === 'staff') {
            // The section has to be one the chosen class runs - in the
            // application's own session, where the enrolment is made.
            $rules['section_id'] = ['nullable', 'integer', Rule::in($this->sectionIdsFor($data['school_class_id'] ?? null, $data))];
        }

        if ($prefix === '') {
            return $rules;
        }

        $prefixed = [];

        foreach ($rules as $key => $rule) {
            $prefixed[$prefix.$key] = $rule;
        }

        return $prefixed;
    }

    /**
     * The rules of one step of the public form.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function stepRules(string $step, string $prefix = '', array $data = []): array
    {
        $fields = collect($this->sections())->firstWhere('key', $step)['fields'] ?? [];
        $all = $this->rules('public', $prefix, $data);

        return array_intersect_key($all, array_flip(array_map(fn ($f) => $prefix.$f, $fields)));
    }

    /** @return array<string, string> */
    public function messages(string $prefix = ''): array
    {
        $messages = StudentRequest::messagesFor() + [
            'contact_mobile.regex' => __('An Indian mobile number starts with 6, 7, 8 or 9.'),
            'contact_mobile.digits' => __('Type the ten digits of the mobile number.'),
            'aadhaar.required' => __('The child’s Aadhaar number is required. It is on the Aadhaar card you will upload.'),
            'aadhaar.digits' => __('An Aadhaar number has 12 digits.'),
            'absent_parent.required_if' => __('Say which parent is not part of the family.'),
            'prev_school_name.required' => __('A child joining above the first class needs the previous school.'),
            'school_class_id.in' => __('Applications are not open for that class. Pick one of the classes listed.'),
            'section_id.in' => __('That section is not one the chosen class runs.'),
            'declaration.accepted' => __('Tick the declaration to submit the application.'),
            'udid.required_if' => __('A UDISE number is required once the child is marked CWSN.'),
        ];

        if ($prefix === '') {
            return $messages;
        }

        $out = [];

        foreach ($messages as $key => $message) {
            $out[$prefix.$key] = $message;
        }

        return $out;
    }

    /**
     * Readable names for every field, so an error says "date of birth", not
     * "form.dob".
     *
     * @return array<string, string>
     */
    public function attributes(string $prefix = ''): array
    {
        $names = [];

        foreach ($this->fields() as $key => $field) {
            $names[$prefix.$key] = mb_strtolower((string) $field['label']);
        }

        return $names;
    }

    /**
     * The school's first class - the one a child joins without a previous
     * school. The lowest class in teaching order that is active.
     */
    public function entryClassId(): ?int
    {
        return SchoolClass::query()->where('is_active', true)->ordered()->value('id');
    }

    public function isAboveEntryClass(mixed $classId): bool
    {
        $classId = (int) $classId;
        $entry = $this->entryClassId();

        return $classId > 0 && $entry !== null && $classId !== $entry;
    }

    /** @return list<int> the sections the Section dropdown offers for this class */
    /** @param  array<string, mixed>  $data */
    private function sectionIdsFor(mixed $classId, array $data = []): array
    {
        return array_keys($this->sectionOptions($classId, $data));
    }

    /**
     * The sections a class runs, as id => name, in the session the answers
     * belong to: `academic_session_id` in `$data` (an application's own
     * session - the child is enrolled there, ApplicationConversionService),
     * else the session picked in the top bar.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function sectionOptions(mixed $classId, array $data = []): array
    {
        $sessionId = isset($data['academic_session_id']) && is_numeric($data['academic_session_id'])
            ? (int) $data['academic_session_id']
            : null;

        if ($sessionId === null) {
            return $this->classSections->sections((int) $classId);
        }

        $class = (int) $classId > 0 ? SchoolClass::query()->find((int) $classId) : null;

        if ($class === null) {
            return [];
        }

        return $class->sectionsIn($sessionId)
            ->wherePivot('is_active', true)
            ->get()
            ->pluck('name', 'id')
            ->all();
    }

    // ------------------------------------------------------------ options

    /**
     * The choices a field offers, value => label.
     *
     * @param  array<string, mixed>  $data  for a section, the class chosen
     * @return array<string|int, string>
     */
    public function options(string $key, string $audience = 'public', array $data = []): array
    {
        $field = $this->field($key);

        return match ($field['type']) {
            'lookup' => $this->lookups->options($field['lookup']),
            'class' => $audience === 'public'
                ? $this->settings->openClasses()->pluck('name', 'id')->all()
                : SchoolClass::query()->where('is_active', true)->ordered()->pluck('name', 'id')->all(),
            'prev_class' => $this->classSections->classes(),
            'section' => $this->sectionOptions($data['school_class_id'] ?? 0, $data),
            'choice' => $this->choices($field['choices']),
            'flag' => ['yes' => __('Yes'), 'no' => __('No')],
            default => [],
        };
    }

    /** @return array<string, string> */
    private function choices(string $set): array
    {
        $father = $this->lookups->labelFor('relationship', 'FATHER') ?? __('Father');
        $mother = $this->lookups->labelFor('relationship', 'MOTHER') ?? __('Mother');

        return $set === 'emergency'
            ? ['FATHER' => $father, 'MOTHER' => $mother, 'OTHER' => __('Someone else')]
            : ['FATHER' => $father, 'MOTHER' => $mother];
    }

    // ------------------------------------------------------------ reading a scan

    /**
     * What a value of this field may be, as the reader returns it: one of the
     * listed codes, or free text. An empty string always means "blank or
     * unreadable".
     *
     * @return list<string>|null null for free text
     */
    public function readerChoices(string $key): ?array
    {
        $field = $this->field($key);

        $codes = match ($field['type']) {
            'lookup' => array_keys($this->lookups->options($field['lookup'])),
            'class', 'prev_class', 'choice' => array_map('strval', array_keys($this->options($key, 'staff'))),
            'flag' => ['yes', 'no'],
            default => null,
        };

        return $codes === null ? null : [...$codes, ''];
    }

    /**
     * The JSON schema Claude's answer must follow: every field of the paper
     * form, each with a value, a confidence and a note. Structured outputs
     * need `additionalProperties: false` and every property required on each
     * object. A blank or unreadable value is the empty string, not null, so
     * the schema needs no union types.
     *
     * @return array<string, mixed>
     */
    public function readerSchema(): array
    {
        $properties = [];

        foreach ($this->readerFields() as $key) {
            $choices = $this->readerChoices($key);

            $properties[$key] = [
                'type' => 'object',
                'properties' => [
                    'value' => $choices === null ? ['type' => 'string'] : ['type' => 'string', 'enum' => $choices],
                    'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                    'note' => ['type' => 'string'],
                ],
                'required' => ['value', 'confidence', 'note'],
                'additionalProperties' => false,
            ];
        }

        return [
            'type' => 'object',
            'properties' => [
                'form_code' => ['type' => 'string'],
                'fields' => [
                    'type' => 'object',
                    'properties' => $properties,
                    'required' => array_keys($properties),
                    'additionalProperties' => false,
                ],
            ],
            'required' => ['form_code', 'fields'],
            'additionalProperties' => false,
        ];
    }

    /**
     * One line per field for the prompt: its key, its printed label, and the
     * format or the codes to answer with.
     */
    public function readerFieldGuide(): string
    {
        $lines = [];

        foreach ($this->readerFields() as $key) {
            $field = $this->field($key);
            $label = $field['label'];

            $format = match ($field['type']) {
                'date' => 'date written DD/MM/YYYY on paper - answer as YYYY-MM-DD',
                'phone' => '10-digit Indian mobile number, digits only, no +91',
                'digits' => ($field['digits'] ?? 0).' digits only, no spaces',
                'email' => 'email address',
                'money' => 'rupees, digits only',
                'flag' => 'a Yes / No tick - answer "yes" or "no"',
                'lookup', 'class', 'prev_class', 'choice' => 'tick box - answer with the code of the ticked option: '
                    .collect($this->options($key, 'staff'))->map(fn ($label, $code) => "{$code} = {$label}")->implode('; '),
                default => 'free text as written',
            };

            $lines[] = "- {$key}: \"{$label}\" - {$format}";
        }

        return implode("\n", $lines);
    }

    /**
     * Claude's answer as form values: dates to Y-m-d, digits kept, yes/no to
     * booleans, class ids to integers, blanks to null.
     *
     * @param  array<string, array{value?: string, confidence?: string, note?: string}>  $fields
     * @return array<string, mixed>
     */
    public function fromReader(array $fields): array
    {
        $data = [];

        foreach ($this->readerFields() as $key) {
            $raw = trim((string) ($fields[$key]['value'] ?? ''));
            $type = $this->field($key)['type'];

            if ($raw === '') {
                $data[$key] = $type === 'flag' ? false : null;

                continue;
            }

            $data[$key] = match ($type) {
                'flag' => $raw === 'yes',
                'class', 'prev_class' => (int) $raw,
                'phone', 'digits', 'money' => (string) preg_replace('/\D/', '', $raw),
                'date' => $this->readerDate($raw),
                default => $raw,
            };
        }

        return $data;
    }

    /** YYYY-MM-DD as asked; DD/MM/YYYY if the reader wrote it as printed. */
    private function readerDate(string $raw): ?string
    {
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $raw);
            } catch (\Throwable) {
                continue;
            }

            if ($date !== false && $date->format($format) === $raw) {
                return $date->toDateString();
            }
        }

        // Kept as read, so validation flags it for staff rather than it vanishing.
        return $raw;
    }
}
