<?php

namespace App\Livewire;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksDistricts;
use App\Livewire\Concerns\RemembersDraft;
use App\Livewire\Concerns\TracksFormSteps;
use App\Models\Accounts\AccountCompany;
use App\Models\Family;
use App\Models\Student;
use App\Models\StudentCompanyChange;
use App\Services\Accounts\StudentCompanyResolver;
use App\Services\StudentCompanyChangeService;
use App\Services\StudentService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Context\SessionDates;
use App\Support\Fees\Money;
use App\Support\Forms\PrefixedRules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Admit a student, or edit one. Same screen, same rules, same service.
 *
 * The component stays thin (ADR-002): it holds the form state, validates with
 * the FormRequest's rules, and hands the data to StudentService. It does not
 * touch a query builder and it does not calculate anything.
 *
 * Validation is the FormRequest's, run step by step. There is deliberately no
 * second rule set for the browser: one source, two moments (on Continue, and
 * again on the server at save).
 */
class StudentForm extends Component
{
    use InteractsWithToasts, PicksDistricts, RemembersDraft, TracksFormSteps, WithFileUploads;

    public ?Student $student = null;

    #[Url]
    public int $step = 1;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Temporary uploads, keyed by document type. */
    public array $uploads = [];

    /** @var list<array{key: string, label: string, caption: string, fields: list<string>}> */
    public array $steps = [];

    /** The parent's mobile number (or a name) typed to find a brother or sister. */
    public string $siblingSearch = '';

    /** Whether a search has been run, so "nobody found" is only said after one. */
    public bool $siblingSearched = false;

    /** A district being typed under "+ Add a district", by address. */
    public array $newDistrict = ['permanent' => '', 'current' => ''];

    /**
     * The student's accounts company changes with this save (multi-company
     * plan §5.4): ['from' => id, 'to' => id] while the box asks how the
     * receipts already taken are treated. Null: nothing to ask.
     *
     * @var array{from: int, to: int}|null
     */
    #[Locked]
    public ?array $companyChange = null;

    /** The answer in that box: forward (from a date) or move (this session's receipts too). */
    public string $companyRule = '';

    /** forward: from which date (Y-m-d), default today. */
    public string $companyFrom = '';

    public string $companyNote = '';

    /** Set while the confirmed save runs, so save() does not ask again. */
    private bool $companyConfirmed = false;

    public function mount(?Student $student = null): void
    {
        abort_unless(auth()->check(), 403);

        // A teacher opens only the students of the classes they teach.
        if ($student?->exists) {
            app(TeachingScope::class)->authorizeStudent(auth()->user(), $student);
        }

        // Editing a record or admitting a child is the page's Edit or Add
        // (Settings -> Permissions); the list itself is only View.
        abort_unless(Gate::allows($student?->exists ? 'students.view:edit' : 'students.view:add'), 403);

        $this->steps = self::stepDefinition();
        $this->step = max(1, min($this->step, count($this->steps)));

        $this->form = $student?->exists
            ? $this->fromStudent($student)
            : $this->blankForm();

        $this->student = $student?->exists ? $student : null;

        // After the record: the rules for a step know whose record it is.
        $this->syncEmergencyContact();
        $this->settleSteps($this->student !== null);
    }

    /** @return list<array{key: string, label: string, caption: string, fields: list<string>}> */
    public static function stepDefinition(): array
    {
        return [
            [
                'key' => 'admission', 'label' => __('Admission'), 'caption' => __('Class and board details'),
                // admission_no only means something on Edit: a new admission's
                // number is given at save, never typed (rulesForStep()).
                'fields' => ['admission_no', 'admission_date', 'admission_type_code', 'school_class_id', 'section_id', 'stream_id', 'house_code', 'roll_no', 'is_rte', 'board_code', 'apaar_id', 'pen', 'board_reg_no'],
            ],
            [
                'key' => 'student', 'label' => __('Student'), 'caption' => __('Personal and government details'),
                'fields' => ['first_name', 'middle_name', 'last_name', 'dob', 'gender', 'place_of_birth', 'blood_group', 'nationality', 'religion_code', 'category_code', 'mother_tongue_code', 'aadhaar', 'identification_mark_1', 'identification_mark_2', 'is_single_girl_child', 'is_single_parent', 'is_cwsn', 'udid'],
            ],
            [
                'key' => 'parents', 'label' => __('Parents'), 'caption' => __('Father and mother'),
                'fields' => ['father_name', 'father_mobile', 'father_email', 'father_occupation', 'father_annual_income', 'mother_name', 'mother_mobile', 'mother_email', 'mother_occupation'],
            ],
            [
                'key' => 'address', 'label' => __('Address'), 'caption' => __('Home and emergency contact'),
                'fields' => ['permanent_address', 'permanent_city', 'permanent_state_code', 'permanent_district_id', 'permanent_pin', 'current_same_as_permanent', 'current_address', 'current_city', 'current_state_code', 'current_district_id', 'current_pin', 'emergency_source', 'emergency_name', 'emergency_relationship', 'emergency_mobile'],
            ],
            [
                'key' => 'previous', 'label' => __('Previous school'), 'caption' => __('Transfer certificate'),
                'fields' => ['prev_school_name', 'prev_board_code', 'prev_class_id', 'tc_number', 'tc_date'],
            ],
            [
                'key' => 'health', 'label' => __('Health & other'), 'caption' => __('Medical, transport, concession'),
                'fields' => ['allergies', 'chronic_conditions', 'needs_transport', 'concession_type_code', 'status_code'],
            ],
            [
                'key' => 'documents', 'label' => __('Documents'), 'caption' => __('Photo and documents'),
                'fields' => [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function blankForm(): array
    {
        return [
            // Today, or the session's last day once the picked session is over.
            'admission_date' => SessionDates::defaultDay()->toDateString(),
            'admission_type_code' => app(LookupCatalogue::class)->firstMappedTo('admission_type', 'NEW'),
            'nationality' => 'IN',
            'status_code' => app(LookupCatalogue::class)->firstMappedTo('student_status', 'ACTIVE'),
            // The school's main board; a school teaching several picks another.
            'board_code' => app(SchoolContext::class)->school()?->board,
            ...$this->manualCompanyField(null),
            'is_rte' => false,
            'is_single_girl_child' => false,
            'is_single_parent' => false,
            'is_cwsn' => false,
            'needs_transport' => false,
            // Most children live at their permanent address.
            'current_same_as_permanent' => true,
            // Most schools call the father first; one tap changes it.
            'emergency_source' => 'FATHER',
            'sibling_ids' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function fromStudent(Student $student): array
    {
        $student->loadMissing(['currentEnrollment', 'father', 'mother']);

        return array_merge(
            $student->only([
                'admission_date', 'admission_type_code', 'first_name', 'middle_name', 'last_name', 'dob',
                'gender', 'place_of_birth', 'blood_group', 'nationality', 'religion_code', 'category_code',
                'mother_tongue_code', 'aadhaar', 'identification_mark_1', 'identification_mark_2',
                'apaar_id', 'pen', 'board_reg_no', 'board_code', 'is_rte', 'is_single_girl_child',
                'is_single_parent', 'is_cwsn', 'udid', 'permanent_address', 'permanent_city',
                'permanent_district_id', 'permanent_state_code', 'permanent_pin',
                'current_address', 'current_city', 'current_district_id', 'current_state_code', 'current_pin',
                'emergency_name', 'emergency_relationship', 'emergency_mobile', 'prev_school_name', 'prev_board_code',
                'prev_class_id', 'tc_number', 'tc_date', 'allergies', 'chronic_conditions',
                'needs_transport', 'concession_type_code', 'status_code',
            ]),
            [
                'admission_no' => $student->admission_no,
                // A row saved before the column existed reads as ticked.
                'current_same_as_permanent' => $student->current_same_as_permanent ?? true,
                'admission_date' => $student->admission_date?->toDateString(),
                'dob' => $student->dob?->toDateString(),
                'tc_date' => $student->tc_date?->toDateString(),
                'school_class_id' => $student->currentEnrollment?->school_class_id,
                'section_id' => $student->currentEnrollment?->section_id,
                // The stream row's id (Settings -> Lists), as enrollments keeps it.
                'stream_id' => $student->currentEnrollment?->stream_id,
                'roll_no' => $student->currentEnrollment?->roll_no,
                'house_code' => $student->currentEnrollment?->house_code,
                'father_name' => $student->father?->name,
                'father_mobile' => $student->father?->mobile,
                'father_email' => $student->father?->email,
                'father_occupation' => $student->father?->occupation,
                'father_annual_income' => $student->father?->annual_income,
                'mother_name' => $student->mother?->name,
                'mother_mobile' => $student->mother?->mobile,
                'mother_email' => $student->mother?->email,
                'mother_occupation' => $student->mother?->occupation,
                'emergency_source' => $this->emergencySourceFor($student),
                'sibling_ids' => $student->siblings()->pluck('id')->all(),
            ],
            $this->manualCompanyField($student),
        );
    }

    /**
     * The "School / Company" field - only when the school picks each
     * student's accounts company by hand (manual mode); in the other modes
     * the key is left out, so the service leaves the column alone.
     *
     * @return array<string, string>
     */
    private function manualCompanyField(?Student $student): array
    {
        if (app(StudentCompanyResolver::class)->mode() !== StudentCompanyResolver::BY_MANUAL) {
            return [];
        }

        return ['account_company_id' => $student?->account_company_id !== null ? (string) $student->account_company_id : ''];
    }

    /**
     * The active companies for that field: id => name. Empty outside manual mode.
     *
     * @return array<int, string>
     */
    private function companyOptions(): array
    {
        if (app(StudentCompanyResolver::class)->mode() !== StudentCompanyResolver::BY_MANUAL) {
            return [];
        }

        return AccountCompany::query()->active()->orderByDesc('is_default')->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (AccountCompany $c) => [(int) $c->id => (string) $c->name])
            ->all();
    }

    /**
     * The yes to the company-change box: the save runs again with the
     * clerk's answer, which StudentService hands to
     * StudentCompanyChangeService.
     */
    public function confirmCompanyChange(StudentService $students): void
    {
        if ($this->companyChange === null || $this->student === null) {
            return;
        }

        $this->resetErrorBag(['companyRule', 'companyFrom', 'companyNote']);

        if (! in_array($this->companyRule, StudentCompanyChange::RULES, true)) {
            $this->addError('companyRule', __('Choose how the receipts already taken are treated.'));

            return;
        }

        if ($this->companyRule === StudentCompanyChange::FORWARD
            && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->companyFrom) !== 1 || $this->companyFrom > today()->toDateString())) {
            $this->addError('companyFrom', __('Pick today or an earlier day.'));

            return;
        }

        if (mb_strlen($this->companyNote) > 500) {
            $this->addError('companyNote', __('The note can be up to 500 letters.'));

            return;
        }

        $this->companyConfirmed = true;

        try {
            app(StudentCompanyChangeService::class)->withDecision([
                'rule' => $this->companyRule,
                'effective_on' => $this->companyRule === StudentCompanyChange::FORWARD ? $this->companyFrom : today()->toDateString(),
                'note' => trim($this->companyNote) ?: null,
                'source' => StudentCompanyChangeService::FORM,
            ], fn () => $this->save($students));
        } finally {
            $this->companyConfirmed = false;
        }
    }

    public function cancelCompanyChange(): void
    {
        $this->companyChange = null;
        $this->reset(['companyRule', 'companyFrom', 'companyNote']);
        $this->resetErrorBag(['companyRule', 'companyFrom', 'companyNote']);
    }

    /**
     * Whether this save changes the student's company and the clerk has not
     * answered yet - then the box opens and nothing is saved.
     */
    private function asksForCompanyChange(): bool
    {
        if ($this->companyConfirmed || $this->student === null) {
            return false;
        }

        $changes = app(StudentCompanyChangeService::class);
        $from = $changes->companyIdOf($this->student);
        $to = $changes->companyAfter($this->student, $this->form);

        if ($from === $to) {
            $this->companyChange = null;

            return false;
        }

        $this->companyChange = ['from' => $from, 'to' => $to];
        $this->companyRule = $changes->defaultRule();
        $this->companyFrom = today()->toDateString();
        $this->companyNote = '';
        $this->resetErrorBag(['companyRule', 'companyFrom', 'companyNote']);

        return true;
    }

    /**
     * What the box says: the two companies and, for the rule picked, the
     * receipts that would move and any locked month that stops it.
     *
     * @return array{from: string, to: string, receipts: int, amount: float, locked: list<string>}|null
     */
    private function companyChangeView(): ?array
    {
        if ($this->companyChange === null || $this->student === null) {
            return null;
        }

        $names = AccountCompany::query()->whereIn('id', [$this->companyChange['from'], $this->companyChange['to']])->pluck('name', 'id');
        $rule = in_array($this->companyRule, StudentCompanyChange::RULES, true) ? $this->companyRule : StudentCompanyChange::FORWARD;
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->companyFrom) === 1 && $this->companyFrom <= today()->toDateString() ? $this->companyFrom : today()->toDateString();

        return [
            'from' => (string) ($names[$this->companyChange['from']] ?? ''),
            'to' => (string) ($names[$this->companyChange['to']] ?? ''),
            ...app(StudentCompanyChangeService::class)->preview($this->student, $this->companyChange['to'], $rule, $from),
        ];
    }

    /**
     * Which choice a saved record was made with: the parent whose name and
     * mobile the contact carries, otherwise someone else. Nothing stored yet
     * starts on the father, as a new admission does.
     */
    private function emergencySourceFor(Student $student): string
    {
        foreach (['FATHER' => $student->father, 'MOTHER' => $student->mother] as $source => $parent) {
            if ($parent && $student->emergency_mobile
                && $parent->mobile === $student->emergency_mobile
                && $parent->name === $student->emergency_name) {
                return $source;
            }
        }

        return $student->emergency_mobile ? 'OTHER' : 'FATHER';
    }

    /** A parent chosen as the emergency contact brings their details from Parents. */
    private function syncEmergencyContact(): void
    {
        $this->form = StudentRequest::withEmergencyFromParent($this->form);
    }

    /**
     * A new class always starts with no section chosen - the clerk picks one
     * of the new class's own sections (or leaves it blank for later).
     */
    public function updatedForm(mixed $value, ?string $key = null): void
    {
        if ($key === 'school_class_id') {
            $this->form['section_id'] = null;
        }

        $this->stateChanged((string) $key);
    }

    /** @return list<string> */
    protected function districtAddresses(): array
    {
        return ['permanent', 'current'];
    }

    /**
     * What a browser draft may set: every field on a step, and the few the
     * form keeps beside them.
     *
     * @return list<string>
     */
    protected function draftFields(): array
    {
        return collect($this->steps)->pluck('fields')->flatten()
            ->merge(array_keys($this->blankForm()))
            ->merge(['sibling_ids', 'emergency_source', 'school_class_id', 'section_id'])
            // A new admission's number is not typed, so no draft may bring one.
            ->when(! $this->isEditing(), fn ($fields) => $fields->reject(fn ($field) => $field === 'admission_no'))
            ->unique()->values()->all();
    }

    protected function draftRestored(int $fields): void
    {
        $this->syncEmergencyContact();

        if ($fields > 0) {
            $this->toast(__('Your unsaved changes on this form are back.'));
        }
    }

    public function isEditing(): bool
    {
        return $this->student !== null;
    }

    public function currentKey(): string
    {
        return $this->steps[$this->step - 1]['key'] ?? 'admission';
    }

    /** Rules for one step, keyed the way the form binds them. */
    private function rulesForStep(int $step): array
    {
        $all = StudentRequest::rulesFor($this->student?->id, 'form.');
        $fields = $this->steps[$step - 1]['fields'] ?? [];
        $rules = [];

        foreach ($fields as $field) {
            if (isset($all[$field])) {
                $rules["form.{$field}"] = $all[$field];
            }
        }

        // On Edit the number can be corrected; a new admission's is given at
        // save and has no field to check.
        if ($this->student !== null && in_array('admission_no', $fields, true)) {
            $rules['form.admission_no'] = $this->admissionNoRules();
        }

        return $rules;
    }

    /**
     * The FormRequest's rules for the number, whichever shape it hands them in.
     *
     * @return array<int, mixed>
     */
    private function admissionNoRules(): array
    {
        $rules = StudentRequest::admissionNoRules($this->student);

        return array_is_list($rules) ? $rules : (array) ($rules['admission_no'] ?? []);
    }

    /** @return array<string, string> */
    private function prefixedMessages(): array
    {
        return PrefixedRules::messages(StudentRequest::messagesFor() + StudentRequest::admissionNoMessages());
    }

    /**
     * Every field gets a readable name, not only the ones the FormRequest
     * spells out - otherwise the clerk reads "The form.first name field is
     * required."
     *
     * @return array<string, string>
     */
    private function prefixedAttributes(): array
    {
        return PrefixedRules::attributes(
            StudentRequest::rulesFor($this->student?->id) + ['admission_no' => []],
            StudentRequest::attributeNames() + ['admission_no' => __('admission number')],
        );
    }

    public function next(): void
    {
        $this->syncEmergencyContact();
        $this->validateStep($this->rulesForStep($this->step));
        $this->markPassed($this->step);

        $this->step = min($this->step + 1, count($this->steps));
    }

    /** Validate, and on a failure say the first problem in a toast too - the field may be off screen. */
    private function validateStep(array $rules): void
    {
        try {
            $this->validate($rules, $this->prefixedMessages(), $this->prefixedAttributes());
        } catch (ValidationException $e) {
            $this->toastFirstError($e);

            throw $e;
        }
    }

    private function toastFirstError(ValidationException $e): void
    {
        $errors = $e->validator->errors();
        $count = count($errors->keys());

        $this->toastError($count > 1
            ? __(':message (and :count more to fix, marked in red)', ['message' => $errors->first(), 'count' => $count - 1])
            : $errors->first());
    }

    public function previous(): void
    {
        // Going back never validates - it would trap someone who opened the
        // wrong step and just wants out.
        $this->step = max(1, $this->step - 1);
    }

    public function goToStep(int $step): void
    {
        $step = max(1, min($step, count($this->steps)));
        $this->syncEmergencyContact();

        // Jumping forward still has to pass the steps in between.
        if ($step > $this->step) {
            for ($i = $this->step; $i < $step; $i++) {
                $this->validateStep($this->rulesForStep($i));
                $this->markPassed($i);
            }
        }

        $this->step = $step;
    }

    public function save(StudentService $students): void
    {
        if ($this->denies($this->student ? 'students.view:edit' : 'students.view:add')) {
            return;
        }

        // Everything, not just this step: a jump could have skipped one.
        $this->syncEmergencyContact();
        $rules = [];

        for ($i = 1; $i <= count($this->steps); $i++) {
            $rules += $this->rulesForStep($i);
        }

        try {
            $this->validate($rules, $this->prefixedMessages(), $this->prefixedAttributes());
        } catch (ValidationException $e) {
            $this->forgetFailedSteps(array_keys($e->validator->errors()->toArray()));
            $this->step = $this->firstStepWithError(array_keys($e->validator->errors()->toArray()));
            $this->toastFirstError($e);

            throw $e;
        }

        // A teacher admits into, or moves a student to, only a class they teach.
        $classId = (int) ($this->form['school_class_id'] ?? 0);
        $sectionId = ($this->form['section_id'] ?? null) ? (int) $this->form['section_id'] : null;

        if ($classId && ! app(TeachingScope::class)->allowsSection(auth()->user(), $classId, $sectionId)) {
            $this->addError('form.school_class_id', __('You can only put a student in a class you teach.'));
            $this->step = $this->firstStepWithError(['form.school_class_id']);

            return;
        }

        // The picked company (manual mode) must be one of the active ones.
        if (array_key_exists('account_company_id', $this->form) && filled($this->form['account_company_id'])
            && ! array_key_exists((int) $this->form['account_company_id'], $this->companyOptions())) {
            $this->addError('form.account_company_id', __('Pick one of the schools on the list.'));
            $this->step = $this->stepIndex('admission');

            return;
        }

        // A new board / company: ask how the receipts already taken are
        // treated before anything is saved (multi-company plan §5.4).
        if ($this->asksForCompanyChange()) {
            return;
        }

        try {
            $student = $this->student
                ? $students->update($this->student, $this->form, auth()->id())
                : $students->admit($this->form, auth()->id());
        } catch (DomainRefusal $refusal) {
            // A refused company move: said in its box, which stays open.
            if ($refusal->field !== null && str_starts_with($refusal->field, 'company_')) {
                $this->addError($refusal->field === 'company_from' ? 'companyFrom' : 'companyRule', $refusal->getMessage());

                return;
            }

            // Under the field it is about, on that field's step; a refusal
            // without one is about the brothers and sisters, on Parents.
            $field = $refusal->field ?? 'sibling_ids';
            $this->addError('form.'.$field, $refusal->getMessage());
            $this->step = $this->stepWithField($field) ?? $this->stepIndex('parents');

            return;
        } catch (ValidationException $e) {
            // The service checks again under its lock (a number taken a moment
            // ago by another clerk): its keys carry no prefix.
            foreach ($e->validator->errors()->toArray() as $key => $messages) {
                $this->addError('form.'.$key, $messages[0]);
            }
            $this->step = $this->firstStepWithError(array_keys($e->validator->errors()->toArray()));
            $this->toastFirstError($e);

            return;
        }

        if ($this->student) {
            // A moved admission date re-bills them: say what changed, so a
            // fee that grew or shrank is not a surprise at the counter.
            $rebill = $students->lastRebill;
            $fees = $rebill === null ? '' : ' '.trim(implode(' ', array_filter([
                $rebill['added_lines'] > 0 ? __('Fees for the new admission date: :amount added.', ['amount' => Money::rupees($rebill['added'])]) : null,
                $rebill['removed_lines'] > 0 ? __(':amount of fees not due any more was taken off.', ['amount' => Money::rupees($rebill['removed'])]) : null,
                $rebill['kept_paid'] !== [] ? __('Paid instalments were not changed - refund them on Collect fees if they are not due any more.') : null,
            ])));

            session()->flash('status', __(':name has been updated.', ['name' => $student->fullName()]).$fees);

            $this->redirectRoute('students.index', navigate: true);

            return;
        }

        // Documents attach to a record, so a new admission lands on its own
        // Documents step to upload them - what that step promised it would.
        session()->flash('status', __(':name has been admitted as :admission. Upload their documents now.', [
            'name' => $student->fullName(),
            'admission' => $student->admission_no,
        ]));

        $this->redirectRoute('students.edit', ['student' => $student, 'step' => $this->stepIndex('documents')], navigate: true);
    }

    /**
     * Attach a document. Everything goes through UploadHandler - images become
     * WebP at least 25% smaller, PDFs are stored as they are, and both land on
     * a private disk (8.7).
     *
     * Deliberately NOT called upload(): WithFileUploads puts its own upload()
     * on $wire, so wire:click="upload" calls Livewire's internal file-upload
     * API with no arguments and dies in the browser with nothing on the server
     * to show for it.
     */
    #[Can('students.view:edit')]
    public function storeDocument(StudentService $students): void
    {
        abort_unless($this->student !== null, 400);

        $this->validate([
            'uploads.type' => ['required', Rule::in(app(LookupCatalogue::class)->codes('student_document_type', activeOnly: true))],
            'uploads.file' => ['required', 'file', 'max:8192', 'mimes:jpg,jpeg,png,webp,gif,bmp,avif,pdf'],
        ], [
            'uploads.file.required' => __('Choose a file to upload.'),
            'uploads.file.max' => __('That file is larger than 8 MB.'),
            'uploads.file.mimes' => __('Upload an image or a PDF.'),
            'uploads.type.required' => __('Pick what this document is.'),
        ]);

        $document = $students->attachDocument(
            $this->student,
            $this->uploads['type'],
            $this->uploads['file'],
            auth()->id(),
        );

        $this->uploads = [];

        $this->toast(__('Uploaded :name — made :percent% smaller.', [
            'name' => $document->original_name,
            'percent' => $document->reductionPercent(),
        ]));
    }

    #[Can('students.view:edit')]
    public function removeDocument(int $id, StudentService $students): void
    {
        abort_unless($this->student !== null, 400);

        $document = $this->student->documents()->findOrFail($id);
        $name = $document->original_name;

        $students->removeDocument($document);

        $this->toast(__('Removed :name.', ['name' => $name]));
    }

    /**
     * Parents already on the register: found by their mobile number (or a
     * child's name, admission number, or the Parent ID), linked by
     * linkFamily - nothing is stored until the student is saved.
     */
    public function searchSiblings(): void
    {
        $this->siblingSearched = trim($this->siblingSearch) !== '';
    }

    /**
     * Put this child under an existing Parent ID: every child of that family
     * becomes a brother or sister, and the parents and address come into the
     * form - but only into fields still empty, so linking never overwrites
     * what the clerk has already typed.
     */
    public function linkFamily(int $familyId, StudentService $students): void
    {
        $family = $this->visibleFamilies()->with(['students.father', 'students.mother'])->find($familyId);
        $children = $family?->students->reject(fn (Student $child) => $child->id === $this->student?->id);

        if (! $family || $children->isEmpty()) {
            return;
        }

        $this->form['sibling_ids'] = collect($this->form['sibling_ids'] ?? [])
            ->merge($children->pluck('id'))
            ->map(fn ($value) => (int) $value)
            ->unique()->values()->all();

        $filled = 0;
        $details = $students->detailsFromFamily($family);
        $hadEmergency = filled($this->form['emergency_mobile'] ?? null);

        foreach ($details as $field => $value) {
            if (blank($this->form[$field] ?? null) && filled($value)) {
                $this->form[$field] = $value;
                $filled++;
            }
        }

        // The emergency contact follows the family's choice of who to call.
        if (! $hadEmergency && filled($details['emergency_mobile'] ?? null) && ($latest = $family->latestChild())) {
            $this->form['emergency_source'] = $this->emergencySourceFor($latest);
        }

        $this->syncEmergencyContact();
        $this->siblingSearch = '';
        $this->siblingSearched = false;
        $this->resetErrorBag('form.sibling_ids');

        $this->toast($filled > 0
            ? __('Linked to parent :code. Parents and address are filled in — check them before you go on.', ['code' => $family->code])
            : __('Linked to parent :code.', ['code' => $family->code]));
    }

    public function unlinkSibling(int $id): void
    {
        $this->form['sibling_ids'] = collect($this->form['sibling_ids'] ?? [])
            ->map(fn ($value) => (int) $value)
            ->reject(fn (int $value) => $value === $id)
            ->values()->all();
    }

    /**
     * The families this person may link a child to: every family, or for a
     * teacher those with a child in a class they teach - the sibling search
     * is not a way to read other classes' parents.
     */
    private function visibleFamilies(): Builder
    {
        $scope = app(TeachingScope::class);

        return Family::query()->when(
            ! $scope->seesEverything(auth()->user()),
            fn ($q) => $q->whereHas('students', fn ($s) => $scope->onStudents($s, auth()->user())),
        );
    }

    /** @return Collection<int, Student> */
    public function linkedSiblings(): Collection
    {
        $ids = $this->form['sibling_ids'] ?? [];

        return $ids === [] ? collect() : Student::query()
            ->whereKey($ids)
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'family'])
            ->orderBy('first_name')
            ->get();
    }

    /**
     * The Parent ID this child is under, or will be once saved: the linked
     * brothers' and sisters' (the oldest, as the service keeps it), else
     * their own.
     */
    public function parentCode(): ?string
    {
        return $this->linkedSiblings()->pluck('family')->filter()->sortBy('id')->first()?->code
            ?? ($this->student?->family_id ? $this->student->family?->code : null);
    }

    /**
     * One result per family, each with its children - never this child.
     *
     * @return Collection<int, Family>
     */
    public function familyMatches(): Collection
    {
        if (! $this->siblingSearched) {
            return collect();
        }

        $visible = $this->visibleFamilies()->pluck('id');

        return app(StudentService::class)->findFamilies($this->siblingSearch)
            ->filter(fn (Family $family) => $visible->contains($family->id))
            ->each(fn (Family $family) => $family->setRelation(
                'students',
                $family->students->reject(fn (Student $child) => $child->id === $this->student?->id)->values(),
            ))
            ->filter(fn (Family $family) => $family->students->isNotEmpty())
            ->values();
    }

    private function stepWithField(string $field): ?int
    {
        foreach ($this->steps as $index => $step) {
            if (in_array($field, $step['fields'], true)) {
                return $index + 1;
            }
        }

        return null;
    }

    private function stepIndex(string $key): int
    {
        foreach ($this->steps as $index => $step) {
            if ($step['key'] === $key) {
                return $index + 1;
            }
        }

        return $this->step;
    }

    /** Send the user to the step that actually has the problem. */
    private function firstStepWithError(array $keys): int
    {
        $fields = array_map(fn (string $key) => str_replace('form.', '', $key), $keys);

        foreach ($this->steps as $index => $step) {
            if (array_intersect($fields, $step['fields'])) {
                return $index + 1;
            }
        }

        return $this->step;
    }

    /** @return array<string, array<string, string>> */
    public function options(): array
    {
        $catalogue = app(LookupCatalogue::class);
        $classSections = app(ClassSectionOptions::class);

        return [
            // From the class master, in teaching order; a class switched off
            // is not offered. A teacher: only the classes they teach.
            'classes' => $classSections->classes(auth()->user()),
            // Only the sections this class actually runs (the class-section
            // assignment) - none until a class is picked, and an empty list
            // means nobody gave the class sections yet. A teacher: only the
            // sections they teach.
            'sections' => $classSections->sections((int) ($this->form['school_class_id'] ?? 0), auth()->user()),
            // Every choice below is a list the school manages (Settings -> Lists).
            'streams' => $this->streamOptions(),
            'houses' => $this->listOptions('house', 'house_code'),
            'admission_types' => $this->listOptions('admission_type', 'admission_type_code'),
            // Vocabularies: one table, read once per request (ADR-017). A
            // school that adds "Odia" sees it here without a deployment.
            'genders' => $catalogue->options('gender'),
            'blood_groups' => $catalogue->options('blood_group'),
            'categories' => $catalogue->options('category'),
            'religions' => $catalogue->options('religion'),
            'mother_tongues' => $catalogue->options('mother_tongue'),
            'nationalities' => $catalogue->options('nationality'),
            'relationships' => $catalogue->options('relationship'),
            // The board of the school they came from.
            'boards' => $this->listOptions('board', 'prev_board_code'),
            // The board they study under here: only those the school offers.
            'school_boards' => $this->offeredBoardOptions(),
            // "School / Company" - only in manual mode (multi-company plan §4.1).
            'companies' => $this->companyOptions(),
            // Any class of ours names the class they were in.
            'prev_classes' => $classSections->classes(),
            // No LWTC here: Students -> Mark as LWTC does that (StudentRequest::formStatuses).
            'statuses' => array_intersect_key($this->listOptions('student_status', 'status_code'), array_flip(StudentRequest::formStatuses($this->student?->id))),
            'states' => $this->listOptions('state', 'permanent_state_code'),
            'current_states' => $this->listOptions('state', 'current_state_code'),
            'concessions' => $this->listOptions('concession_type', 'concession_type_code'),
            'document_types' => app(LookupCatalogue::class)->options('student_document_type'),
        ];
    }

    /**
     * A list's active values, plus the one this student already holds if it
     * has been switched off since - a select that cannot show the current
     * value would quietly change it on the next save.
     *
     * @return array<string, string>
     */
    /**
     * Streams keyed by their id - the student's stream is saved as
     * enrollments.stream_id, not a code. A retired stream the student is
     * still on stays, marked not in use.
     *
     * @return array<int, string>
     */
    private function streamOptions(): array
    {
        $catalogue = app(LookupCatalogue::class);
        $options = [];

        foreach ($catalogue->options('stream') as $code => $name) {
            $options[$catalogue->id('stream', (string) $code)] = $name;
        }

        $current = (int) ($this->form['stream_id'] ?? 0);

        if ($current && ! isset($options[$current]) && ($label = $catalogue->label($current))) {
            $options[$current] = __(':value (not in use)', ['value' => $label]);
        }

        return $options;
    }

    private function listOptions(string $type, string $field): array
    {
        $catalogue = app(LookupCatalogue::class);
        $options = $catalogue->options($type);
        $current = $this->form[$field] ?? null;

        if ($current && ! isset($options[$current]) && ($label = $catalogue->labelFor($type, $current))) {
            $options[$current] = __(':value (not in use)', ['value' => $label]);
        }

        return $options;
    }

    /**
     * The boards the school offers (School details), plus the board this
     * student is saved on when it is not among them - a select that cannot
     * show the saved value would quietly change it on the next save.
     *
     * @return array<string, string>
     */
    private function offeredBoardOptions(): array
    {
        $school = app(SchoolContext::class)->school();
        $options = $school?->offeredBoards() ?? [];
        $saved = $this->student?->board_code;

        if ($saved && ! isset($options[$saved]) && ($label = app(LookupCatalogue::class)->labelFor('board', $saved))) {
            $options[$saved] = in_array($saved, $school?->offeredBoardCodes() ?? [], true)
                ? __(':value (not in use)', ['value' => $label])
                : __(':value (not given any more)', ['value' => $label]);
        }

        return $options;
    }

    /** Whether the chosen admission type behaves like a transfer. */
    public function isTransfer(): bool
    {
        return app(LookupCatalogue::class)->mapsTo('admission_type', $this->form['admission_type_code'] ?? '') === 'TRANSFER';
    }

    /**
     * The number this admission will carry. Existing students show the one they
     * have; a new one shows what is coming, which is a preview and says so -
     * the number is only decided, under a lock, at save.
     */
    public function admissionNumber(): string
    {
        return $this->student?->admission_no
            ?? app(StudentService::class)->previewNextAdmissionNumber();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.student-form', [
            'options' => $this->options(),
            'documents' => $this->student?->documents()->latest()->get() ?? collect(),
            'school' => app(SchoolContext::class)->school(),
            'admissionNo' => $this->admissionNumber(),
            'districts' => $this->allDistrictOptions(),
            'districtHelpers' => $this->districtHelpers($this->student),
            'guide' => $this->guideSteps(),
            'companyBox' => $this->companyChangeView(),
        ]);
    }

    /**
     * The walk-through balloons for the step somebody is standing on - one
     * guide per step (student-form-<key>), as Fee setup has. Each balloon
     * names a real thing on the page (`data-guide`); one whose thing is not
     * on screen is skipped.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $editing = $this->isEditing();

        $save = $editing
            ? ['target' => '[data-guide="save"]', 'title' => __('Save changes'), 'body' => __('Saves what you changed on every step. You can press it from any step. Nothing is saved until you press it.')]
            : ['target' => '[data-guide="save"]', 'title' => __('Admit student'), 'body' => __('Saves the new student and gives the admission number. It checks every step first. Nothing is saved until you press it.')];
        $back = ['target' => '[data-guide="back"]', 'title' => __('Back'), 'body' => __('Goes to the step before. What you typed stays.')];
        $continue = fn (string $next) => ['target' => '[data-guide="continue"]', 'title' => __('Continue'), 'body' => __('Checks this step and opens the next one, :next. A field with a red star must be filled first.', ['next' => $next])];

        $steps = match ($this->currentKey()) {
            'admission' => [
                ['target' => '[data-guide="form-steps"]', 'title' => $editing ? __('Edit a student') : __('Seven short steps'), 'body' => __('The form has seven steps. This list shows where you are, and a tick means a step is done. Tap a step to go to it.')],
                $editing
                    ? ['target' => '[data-guide="admission-no"]', 'title' => __('Correct the admission number'), 'body' => __('If the number was typed wrong, put it right here. It must not belong to another student. It changes when you press Save changes.')]
                    : ['target' => '[data-guide="admission-no"]', 'title' => __('Admission number'), 'body' => __('You do not type it. The next free number is shown, and the student gets it when you press Admit student.')],
                ['target' => '[data-guide="admission-details"]', 'title' => __('Date, type and class'), 'body' => __('Fill the day the child joins, the admission type and the class. The section can be left blank and given later.')],
                ['target' => '[data-guide="board"]', 'title' => __('Board numbers'), 'body' => __('Pick the board. Fill APAAR ID, PEN and the board registration number if you have them. They can be added later.')],
                $continue(__('Student')),
                $save,
                ['target' => '[data-guide="cancel"]', 'title' => __('Cancel'), 'body' => __('Goes back to the student list without saving.')],
            ],
            'student' => [
                ['target' => '[data-guide="student-details"]', 'title' => __('Name as on the birth certificate'), 'body' => __('Type the name, date of birth and gender exactly as on the birth certificate. The name is printed on the marksheet and the TC.')],
                ['target' => '[data-guide="gov-reports"]', 'title' => __('Ticks for government reports'), 'body' => __('Tick only what is true. These go into the UDISE+ report. If you tick CWSN, a box for the UDID number appears.')],
                $back,
                $continue(__('Parents')),
                ...($editing ? [$save] : []),
            ],
            'parents' => [
                ['target' => '[data-guide="sibling"]', 'title' => __('Brother or sister already here?'), 'body' => __('If the parents already have a child in this school, type their mobile number, a Parent ID or the child\'s name.')],
                ['target' => '[data-guide="find-parent"]', 'title' => __('Find and Link'), 'body' => __('Find shows the families that match. Press Link on the right one: the child gets the same Parent ID, and the parents and address are filled in for you. Remove link undoes it.')],
                ['target' => '[data-guide="father"]', 'title' => __('Father'), 'body' => __('The name and mobile number are needed. Fee and school messages go to this mobile.')],
                ['target' => '[data-guide="mother"]', 'title' => __('Mother'), 'body' => __('The name is needed. The rest can be left empty.')],
                $back,
                $continue(__('Address')),
                ...($editing ? [$save] : []),
            ],
            'address' => [
                ['target' => '[data-guide="address"]', 'title' => __('Home address'), 'body' => __('Type the house and street. Pick the State first, then the District. Then type the city and the 6-digit PIN code.')],
                ['target' => '[data-guide="current-address"]', 'title' => __('Where the child lives now'), 'body' => __('Leave the tick on if the child lives at the permanent address. If the child lives somewhere else, take the tick off and fill the address where the child lives now.')],
                ['target' => '[data-guide="emergency"]', 'title' => __('Who to call'), 'body' => __('Pick Father, Mother or Someone else. For a parent, the name and number come from the Parents step; Change on Parents takes you there.')],
                $back,
                $continue(__('Previous school')),
                ...($editing ? [$save] : []),
            ],
            'previous' => [
                ['target' => '[data-guide="previous-school"]', 'title' => __('Previous school'), 'body' => __('Fill this if the child comes from another school. For a transfer the school name and TC number are needed. For a first school, leave it empty.')],
                $back,
                $continue(__('Health & other')),
                ...($editing ? [$save] : []),
            ],
            'health' => [
                ['target' => '[data-guide="medical"]', 'title' => __('Health'), 'body' => __('Write allergies and long illnesses clearly. The school nurse and the teachers on a trip read this.')],
                ['target' => '[data-guide="transport-status"]', 'title' => __('Transport, concession and status'), 'body' => __('Tick school transport if the child needs it. Pick a fee concession only if the child gets one. Status is Active for a child in school.')],
                $back,
                $continue(__('Documents')),
                ...($editing ? [$save] : []),
            ],
            default => $editing
                ? [
                    ['target' => '[data-guide="upload"]', 'title' => __('Upload a document'), 'body' => __('Pick the document type, then choose the file - a photo or a PDF. Photos are made smaller. All files are kept private.')],
                    ['target' => '[data-guide="upload-button"]', 'title' => __('Upload document'), 'body' => __('Saves the file to this student at once. It then shows in the list below.')],
                    ['target' => '[data-guide="attached"]', 'title' => __('Attached documents'), 'body' => __('Every file this student has. View opens it. Remove takes it off after you say yes.')],
                    $back,
                    ['target' => '[data-guide="save-bottom"]', 'title' => __('Save changes'), 'body' => __('Saves what you changed on the other steps. Documents are saved when you upload them.')],
                ]
                : [
                    ['target' => '[data-guide="save-first"]', 'title' => __('Save first'), 'body' => __('Documents can be added only after the student is saved.')],
                    ['target' => '[data-guide="save-bottom"]', 'title' => __('Admit student'), 'body' => __('Saves the new student and gives the admission number. You are then brought back to this step to upload the photo and documents.')],
                    $back,
                ],
        };

        return array_values($steps);
    }
}
