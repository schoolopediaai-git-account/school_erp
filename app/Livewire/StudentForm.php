<?php

namespace App\Livewire;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\TracksFormSteps;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Forms\PrefixedRules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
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
    use InteractsWithToasts, TracksFormSteps, WithFileUploads;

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

    public function mount(?Student $student = null): void
    {
        abort_unless(auth()->check(), 403);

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
                'key' => 'admission', 'label' => __('Admission'), 'caption' => __('Session, class and registration'),
                'fields' => ['admission_date', 'admission_type_code', 'school_class_id', 'section_id', 'stream_code', 'house_code', 'roll_no', 'is_rte', 'apaar_id', 'pen', 'board_reg_no'],
            ],
            [
                'key' => 'student', 'label' => __('Student'), 'caption' => __('Personal and statutory details'),
                'fields' => ['first_name', 'middle_name', 'last_name', 'dob', 'gender', 'place_of_birth', 'blood_group', 'nationality', 'religion_code', 'category_code', 'mother_tongue_code', 'aadhaar', 'identification_mark_1', 'identification_mark_2', 'is_single_girl_child', 'is_single_parent', 'is_cwsn', 'udid'],
            ],
            [
                'key' => 'parents', 'label' => __('Parents'), 'caption' => __('Father and mother'),
                'fields' => ['father_name', 'father_mobile', 'father_email', 'father_occupation', 'father_annual_income', 'mother_name', 'mother_mobile', 'mother_email', 'mother_occupation'],
            ],
            [
                'key' => 'address', 'label' => __('Address'), 'caption' => __('Residence and emergency contact'),
                'fields' => ['permanent_address', 'permanent_city', 'permanent_district', 'permanent_state_code', 'permanent_pin', 'emergency_source', 'emergency_name', 'emergency_relationship', 'emergency_mobile'],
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
                'key' => 'documents', 'label' => __('Documents'), 'caption' => __('Photograph and attachments'),
                'fields' => [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function blankForm(): array
    {
        return [
            'admission_date' => now()->toDateString(),
            'admission_type_code' => app(LookupCatalogue::class)->firstMappedTo('admission_type', 'NEW'),
            'nationality' => 'IN',
            'status_code' => app(LookupCatalogue::class)->firstMappedTo('student_status', 'ACTIVE'),
            'is_rte' => false,
            'is_single_girl_child' => false,
            'is_single_parent' => false,
            'is_cwsn' => false,
            'needs_transport' => false,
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
                'apaar_id', 'pen', 'board_reg_no', 'is_rte', 'is_single_girl_child',
                'is_single_parent', 'is_cwsn', 'udid', 'permanent_address', 'permanent_city',
                'permanent_district', 'permanent_state_code', 'permanent_pin', 'emergency_name',
                'emergency_relationship', 'emergency_mobile', 'prev_school_name', 'prev_board_code',
                'prev_class_id', 'tc_number', 'tc_date', 'allergies', 'chronic_conditions',
                'needs_transport', 'concession_type_code', 'status_code',
            ]),
            [
                'admission_date' => $student->admission_date?->toDateString(),
                'dob' => $student->dob?->toDateString(),
                'tc_date' => $student->tc_date?->toDateString(),
                'school_class_id' => $student->currentEnrollment?->school_class_id,
                'section_id' => $student->currentEnrollment?->section_id,
                'stream_code' => $student->currentEnrollment?->stream_code,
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
        );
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

        return $rules;
    }

    /** @return array<string, string> */
    private function prefixedMessages(): array
    {
        return PrefixedRules::messages(StudentRequest::messagesFor());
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
            StudentRequest::rulesFor($this->student?->id),
            StudentRequest::attributeNames(),
        );
    }

    public function next(): void
    {
        $this->syncEmergencyContact();
        $this->validate($this->rulesForStep($this->step), $this->prefixedMessages(), $this->prefixedAttributes());
        $this->markPassed($this->step);

        $this->step = min($this->step + 1, count($this->steps));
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
                $this->validate($this->rulesForStep($i), $this->prefixedMessages(), $this->prefixedAttributes());
                $this->markPassed($i);
            }
        }

        $this->step = $step;
    }

    public function save(StudentService $students): void
    {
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

            throw $e;
        }

        try {
            $student = $this->student
                ? $students->update($this->student, $this->form, auth()->id())
                : $students->admit($this->form, auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->addError('form.'.($refusal->field ?? 'sibling_ids'), $refusal->getMessage());
            $this->step = $this->stepIndex('parents');

            return;
        }

        session()->flash('status', $this->student
            ? __(':name has been updated.', ['name' => $student->fullName()])
            : __(':name has been admitted as :admission.', ['name' => $student->fullName(), 'admission' => $student->admission_no]));

        $this->redirectRoute('students.index', navigate: true);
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

        $this->toast(__('Uploaded :name — stored as WebP, :percent% smaller.', [
            'name' => $document->original_name,
            'percent' => $document->reductionPercent(),
        ]));
    }

    public function removeDocument(int $id, StudentService $students): void
    {
        abort_unless($this->student !== null, 400);

        $document = $this->student->documents()->findOrFail($id);
        $name = $document->original_name;

        $students->removeDocument($document);

        $this->toast(__('Removed :name.', ['name' => $name]));
    }

    /**
     * Brothers and sisters already on the register whose parent has this
     * number. Found here, linked by linkSibling - nothing is stored until the
     * student is saved.
     */
    public function searchSiblings(): void
    {
        $this->siblingSearched = trim($this->siblingSearch) !== '';
    }

    /**
     * Link a brother or sister, and bring their parents and address into the
     * form - but only into fields still empty, so linking never overwrites
     * what the clerk has already typed. Their own brothers and sisters come
     * too: one household, one family.
     */
    public function linkSibling(int $id, StudentService $students): void
    {
        $sibling = Student::query()->with(['father', 'mother', 'familyMembers'])->find($id);

        if (! $sibling || $sibling->id === $this->student?->id) {
            return;
        }

        $this->form['sibling_ids'] = collect($this->form['sibling_ids'] ?? [])
            ->merge($sibling->familyMembers->pluck('id'))
            ->push($sibling->id)
            ->map(fn ($value) => (int) $value)
            ->reject(fn (int $value) => $value === $this->student?->id)
            ->unique()->values()->all();

        $filled = 0;
        $details = $students->detailsFromSibling($sibling);
        $hadEmergency = filled($this->form['emergency_mobile'] ?? null);

        foreach ($details as $field => $value) {
            if (blank($this->form[$field] ?? null) && filled($value)) {
                $this->form[$field] = $value;
                $filled++;
            }
        }

        // The emergency contact follows the sibling's choice of who to call.
        if (! $hadEmergency && filled($details['emergency_mobile'])) {
            $this->form['emergency_source'] = $this->emergencySourceFor($sibling);
        }

        $this->syncEmergencyContact();
        $this->siblingSearch = '';
        $this->siblingSearched = false;
        $this->resetErrorBag('form.sibling_ids');

        $this->toast($filled > 0
            ? __('Linked :name. Parents and address copied — check them before you continue.', ['name' => $sibling->fullName()])
            : __('Linked :name.', ['name' => $sibling->fullName()]));
    }

    public function unlinkSibling(int $id): void
    {
        $this->form['sibling_ids'] = collect($this->form['sibling_ids'] ?? [])
            ->map(fn ($value) => (int) $value)
            ->reject(fn (int $value) => $value === $id)
            ->values()->all();
    }

    /** @return Collection<int, Student> */
    public function linkedSiblings(): Collection
    {
        $ids = $this->form['sibling_ids'] ?? [];

        return $ids === [] ? collect() : Student::query()
            ->whereKey($ids)
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'father'])
            ->orderBy('first_name')
            ->get();
    }

    /** @return Collection<int, Student> */
    public function siblingMatches(): Collection
    {
        if (! $this->siblingSearched) {
            return collect();
        }

        return app(StudentService::class)->findSiblings($this->siblingSearch, $this->student?->id);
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

    /**
     * The sections this class actually runs. An empty list is a real answer -
     * it means nobody assigned sections to the class yet, and the screen says
     * so rather than offering every section in the school.
     *
     * @return array<int, string>
     */
    private function sectionsForClass(): array
    {
        $classId = $this->form['school_class_id'] ?? null;

        if (! $classId) {
            return [];
        }

        return SchoolClass::query()
            ->with('sections')
            ->find($classId)?->sections
            ->where('pivot.is_active', true)
            ->pluck('name', 'id')
            ->all() ?? [];
    }

    /** @return array<string, array<string, string>> */
    public function options(): array
    {
        $catalogue = app(LookupCatalogue::class);

        return [
            // From the class master, in teaching order.
            'classes' => SchoolClass::query()->where('is_active', true)->ordered()->pluck('name', 'id')->all(),
            // Only the sections this class actually runs (the class-section
            // assignment). Picking a class narrows the sections, which is the
            // whole reason that master exists.
            'sections' => $this->sectionsForClass(),
            // Every choice below is a list the school manages (Settings -> Lists).
            'streams' => $this->listOptions('stream', 'stream_code'),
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
            // Any class of ours names the class they were in.
            'prev_classes' => SchoolClass::query()->ordered()->pluck('name', 'id')->all(),
            'statuses' => $this->listOptions('student_status', 'status_code'),
            'states' => $this->listOptions('state', 'permanent_state_code'),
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
    private function listOptions(string $type, string $field): array
    {
        $catalogue = app(LookupCatalogue::class);
        $options = $catalogue->options($type);
        $current = $this->form[$field] ?? null;

        if ($current && ! isset($options[$current]) && ($label = $catalogue->labelFor($type, $current))) {
            $options[$current] = __(':value (inactive)', ['value' => $label]);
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
        ]);
    }
}
