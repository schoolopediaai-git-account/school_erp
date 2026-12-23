<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Lookup;
use App\Services\LookupService;
use App\Support\Content\Words;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupBehaviours;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Lookups\LookupUsage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * The master behind every controlled list in the app (ADR-017, M01-18).
 *
 * Designation, department and employment type are the three a school actually
 * edits - every school has its own idea of what a coordinator covers and which
 * departments exist. They are not three screens, because they are not three
 * kinds of thing: one table, one screen, a type picker.
 *
 * Two tiers, and they behave differently on purpose:
 *
 *   - **National** rows ship with the application and are shared. They can be
 *     deactivated so the school stops being offered them, but not renamed -
 *     "OBC" meaning something else in one school is how a UDISE+ return goes
 *     wrong.
 *   - **School** rows belong to this school and are fully editable, unless
 *     something already holds the value.
 */
class LookupMaster extends Component
{
    use InteractsWithToasts;

    /** Which list is being managed. In the URL, so a link opens the same one. */
    #[Url]
    public string $type = 'designation';

    /** @var array<string, mixed> */
    public array $form = [];

    public ?int $editing = null;

    /**
     * Whether the add/edit panel is open. Server state, not an Alpine flag:
     * editing opens it, saving closes it, and a test can assert on it.
     */
    public bool $showForm = false;

    /**
     * The "Add a part" shortcut under a choice whose options are a list of
     * their own (a subject kind's report card part): a new value on that list,
     * made without leaving the value being written.
     */
    public bool $addingOption = false;

    /** @var array{name: string, maps_to: string} */
    public array $optionForm = ['name' => '', 'maps_to' => ''];

    public ?int $confirmingDelete = null;

    /**
     * The lists, grouped the way somebody looks for them: heading => list
     * type => its name. Shown through __() (Settings -> Content files them).
     *
     * @var array<string, array<string, string>>
     */
    #[Words]
    private const GROUPS = [
        'School' => [
            'board' => 'Boards',
            'state' => 'States',
        ],
        'Students' => [
            'admission_type' => 'Admission types',
            'student_status' => 'Student statuses',
            'stream' => 'Streams',
            'house' => 'Houses',
            'concession_type' => 'Fee concessions',
            'student_document_type' => 'Student document types',
            // Picked on a character certificate, printed as written.
            'conduct' => 'Conduct',
        ],
        'Staff' => [
            'designation' => 'Designations',
            'department' => 'Departments',
            'employment_type' => 'Employment types',
            'qualification' => 'Qualifications',
            'staff_status' => 'Staff statuses',
            'staff_document_type' => 'Staff document types',
        ],
        'Subjects' => [
            'subject_source' => 'Whose subject',
            'subject_exam_type' => 'Examined as',
            // Each kind is its own part of the report card.
            'subject_kind' => 'Subject categories',
            'subject_result' => 'Result types',
        ],
        'Fees' => [
            'fee_head_kind' => 'Fee head kinds',
            'payment_mode' => 'Payment modes',
            'concession_reason' => 'Concession reasons',
        ],
        // Picked wherever a bank is: cheques, fee receipts, bank ledgers,
        // staff bank details. Records hold the id, so a rename shows
        // everywhere at once.
        'Accounts' => [
            'bank' => 'Banks',
            // What an accounts company is (School, Trust, Society).
            'account_company_kind' => 'Company kinds',
        ],
        'Exams' => [
            'exam_kind' => 'Exam kinds',
            'exam_term' => 'Exam terms',
            'mark_part' => 'Marks distribution types',
            // The columns of the monthly activity sheet (Exam reports).
            'activity_area' => 'Activity areas',
        ],
        'Timetable' => [
            'room_kind' => 'Room kinds',
        ],
        // Picked on a library book, and matched by name on the Excel import.
        'Library' => [
            'library_category' => 'Book categories',
            'library_language' => 'Book languages',
        ],
        // Picked when stock is written off as damaged or lost (inventory-module.md §5.5).
        'Store' => [
            'inventory_writeoff_reason' => 'Damaged or lost reasons',
        ],
        // The front desk (front-desk-module.md §8): enquiries, visitors, complaints.
        'Front desk' => [
            'enquiry_source' => 'Enquiry sources',
            'enquiry_reference' => 'Enquiry references',
            'followup_mode' => 'Follow up ways',
            'enquiry_reject_reason' => 'Reasons a family said no',
            'visit_purpose' => 'Visit purposes',
            'visitor_type' => 'Visitor types',
            'complaint_type' => 'Complaint types',
            'complaint_source' => 'How complaints come',
            // Parent appointments (appointments-plan.md §9). A decline
            // reason that works as Other asks the desk for a note.
            'appointment_with' => 'Whom parents can meet',
            'appointment_slot' => 'Appointment times',
            'appointment_decline_reason' => 'Why an appointment is declined',
        ],
        'People' => [
            'gender' => 'Genders',
            'category' => 'Categories',
            'religion' => 'Religions',
            'mother_tongue' => 'Mother tongues',
            'nationality' => 'Nationalities',
            'blood_group' => 'Blood groups',
            'marital_status' => 'Marital statuses',
            'relationship' => 'Relationships',
        ],
    ];

    /**
     * The lists, grouped the way somebody looks for them.
     *
     * @return array<string, array<string, string>>
     */
    public static function groups(): array
    {
        return self::GROUPS;
    }

    /** @return array<string, string> */
    public static function types(): array
    {
        return collect(self::groups())->collapse()->all();
    }

    /**
     * The lists whose built-in values are a government return's own words -
     * a UDISE+ category has to keep meaning what the return means by it, so
     * those are switched off, never renamed. Every other list is the school's
     * vocabulary: its built-in values can be renamed and remapped too, and
     * only their code stays.
     */
    public const FIXED_WORDING = ['gender', 'category', 'religion', 'mother_tongue', 'nationality', 'blood_group'];

    public static function editableBuiltIns(string $type): bool
    {
        return ! in_array($type, self::FIXED_WORDING, true);
    }

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        if (! array_key_exists($this->type, self::types())) {
            $this->type = 'designation';
        }

        $this->resetForm();
    }

    public function updatedType(): void
    {
        $this->resetForm();
        $this->confirmingDelete = null;
    }

    public function startAddingOption(): void
    {
        $list = LookupBehaviours::for($this->type)['list'] ?? null;
        abort_if($list === null, 404);

        $this->addingOption = true;
        $this->optionForm = [
            'name' => '',
            'maps_to' => (string) array_key_first(LookupBehaviours::for($list)['options'] ?? []),
        ];
        $this->resetValidation(['optionForm.name', 'optionForm.maps_to']);
    }

    public function cancelOption(): void
    {
        $this->addingOption = false;
        $this->resetValidation(['optionForm.name', 'optionForm.maps_to']);
    }

    /** Add the value to its own list and choose it for the value being edited. */
    #[Can('settings.lists:add')]
    public function addOption(LookupService $lookups): void
    {
        $list = LookupBehaviours::for($this->type)['list'] ?? null;
        abort_if($list === null, 404);
        $listBehaviour = LookupBehaviours::for($list);

        $this->validate([
            'optionForm.name' => ['required', 'string', 'max:120'],
            'optionForm.maps_to' => $listBehaviour ? ['required', Rule::in(array_keys($listBehaviour['options']))] : ['nullable'],
        ], [
            'optionForm.maps_to.in' => __('Choose one of the options shown.'),
        ], [
            'optionForm.name' => 'name',
            'optionForm.maps_to' => mb_strtolower($listBehaviour['label'] ?? 'maps to'),
        ]);

        try {
            $value = $lookups->addSchoolValue($list, $this->optionForm['name'], $this->optionForm['maps_to'] ?: null);
        } catch (RuntimeException $e) {
            $this->addError('optionForm.name', $e->getMessage());

            return;
        }

        $this->addingOption = false;
        $this->form['maps_to'] = $value->code;
        $this->toast(__('“:name” added to :list and chosen here.', ['name' => $value->name, 'list' => self::types()[$list]]));
    }

    public function resetForm(): void
    {
        $this->addingOption = false;
        $this->editing = null;
        $this->showForm = false;
        $this->form = [
            'code' => '',
            'name' => '',
            'is_active' => true,
            // Only for a list whose values drive behaviour (LookupBehaviours).
            'maps_to' => array_key_first(LookupBehaviours::for($this->type)['options'] ?? []) ?? '',
        ];
        $this->resetValidation();
    }

    public function startAdding(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $lookup = Lookup::findOrFail($id);

        $this->editing = $lookup->id;
        $this->showForm = true;
        $this->form = $lookup->only(['code', 'name', 'is_active']) + ['maps_to' => (string) $lookup->maps_to];
        $this->resetValidation();
    }

    public function save(): void
    {
        if ($this->denies($this->editing ? 'settings.lists:edit' : 'settings.lists:add')) {
            return;
        }

        $schoolId = app(SchoolContext::class)->schoolId();
        $lookup = $this->editing ? Lookup::findOrFail($this->editing) : null;

        // A national row is shared with every school. Renaming it here would
        // change what the word means for all of them - except on the lists
        // that are the school's own vocabulary.
        if ($lookup && $lookup->isNational() && ! self::editableBuiltIns($this->type)) {
            $this->toast(__('":name" ships with the application. You can deactivate it, but not rename it.', ['name' => $lookup->name]), 'error');
            $this->resetForm();

            return;
        }

        $behaviour = LookupBehaviours::for($this->type);

        // A built-in value keeps its code for good: callers that name only a
        // behaviour find it by that code.
        if ($lookup?->isNational()) {
            $this->form['code'] = $lookup->code;
        }

        // A code is what records, imports and other lists hold, so a school's
        // own value keeps it once anything does.
        if ($lookup && $this->form['code'] !== $lookup->code && LookupUsage::count($lookup) > 0) {
            $this->addError('form.code', __('Records already hold this code, so it cannot change. Rename the value instead.'));

            return;
        }

        $this->validate([
            'form.name' => ['required', 'string', 'max:120'],
            'form.code' => [
                'required', 'string', 'max:20', 'regex:/^[A-Z][A-Z0-9_]*$/',
                // Unique against what this school can see, national rows
                // included - two PRINCIPAL codes in one list means the
                // catalogue resolves whichever it happens to read first.
                Rule::unique('lookups', 'code')
                    ->where(fn ($q) => $q->where('type', $this->type)
                        ->whereIn('school_id', array_unique([0, $schoolId ?? 0]))
                        ->whereNull('deleted_at'))
                    ->ignore($lookup?->id),
            ],
            'form.is_active' => ['boolean'],
            'form.maps_to' => $behaviour ? ['required', Rule::in(array_keys($behaviour['options']))] : ['nullable'],
        ], [
            'form.code.regex' => __('A code is uppercase letters, digits and underscores — like LAB_ASSISTANT.'),
            'form.code.unique' => __('This list already has that code.'),
        ], [
            'form.name' => __('name'),
            'form.code' => __('code'),
            'form.maps_to' => $behaviour ? mb_strtolower($behaviour['label']) : 'maps to',
        ]);

        $values = ['code' => $this->form['code'], 'name' => $this->form['name'], 'is_active' => (bool) $this->form['is_active'],
            'maps_to' => $behaviour ? $this->form['maps_to'] : null];

        if ($lookup) {
            $remapped = $behaviour && $lookup->maps_to !== $values['maps_to'];

            $lookup->update($values);

            if ($remapped) {
                // Every subject of this kind now prints in the new part, and so on.
                LookupBehaviours::sync($this->type, $lookup->id, $values['maps_to']);
            }

            $this->toast(__(':name saved.', ['name' => $lookup->name]));
        } else {
            $lookup = Lookup::create($values + [
                // Never 0 from here: 0 is the national tier's own value.
                'school_id' => $schoolId ?? 0,
                'type' => $this->type,
                'sort_order' => (Lookup::where('type', $this->type)->max('sort_order') ?? 0) + 10,
            ]);

            $this->toast(__(':name added to :list.', ['name' => $lookup->name, 'list' => self::types()[$this->type]]));
        }

        // The catalogue is read once per request; without this the list below
        // still shows what it looked like before the save.
        app(LookupCatalogue::class)->forget();

        $this->resetForm();
    }

    /** Switch a value off or on, which is what happens instead of deleting. */
    #[Can('settings.lists:edit')]
    public function toggleActive(int $id): void
    {
        $lookup = Lookup::findOrFail($id);

        $lookup->update(['is_active' => ! $lookup->is_active]);

        app(LookupCatalogue::class)->forget();

        $this->toast($lookup->is_active
            ? __(':name is offered again.', ['name' => $lookup->name])
            : __(':name is inactive. Records that already hold it keep it; new ones are not offered it.', ['name' => $lookup->name]));
    }

    #[Can('settings.lists:delete')]
    public function delete(): void
    {
        $lookup = Lookup::findOrFail($this->confirmingDelete);

        if ($lookup->isNational()) {
            $this->confirmingDelete = null;
            $this->toast(__('":name" ships with the application and cannot be removed. Deactivate it instead.', ['name' => $lookup->name]), 'error');

            return;
        }

        $inUse = LookupUsage::count($lookup);

        if ($inUse > 0) {
            $this->confirmingDelete = null;
            // Deleting it would leave those records pointing at nothing, and a
            // report would quietly stop counting them.
            $this->toast(trans_choice(
                '{1}:name is held by 1 record. Deactivate it instead — it stays readable and stops being offered.|[2,*]:name is held by :count records. Deactivate it instead — it stays readable and stops being offered.',
                $inUse,
                ['name' => $lookup->name, 'count' => $inUse],
            ), 'error');

            return;
        }

        $name = $lookup->name;
        $lookup->delete();

        app(LookupCatalogue::class)->forget();

        $this->confirmingDelete = null;
        $this->toast(__(':name removed.', ['name' => $name]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $schoolId = app(SchoolContext::class)->schoolId();

        $values = Lookup::query()
            ->visibleTo($schoolId)
            ->where('type', $this->type)
            ->get();

        return view('livewire.settings.lookup-master', [
            'values' => $values,
            'counts' => LookupUsage::countsFor($this->type),
            'groups' => self::groups(),
            'types' => self::types(),
            'label' => self::types()[$this->type],
            'behaviour' => LookupBehaviours::for($this->type),
            'editableBuiltIns' => self::editableBuiltIns($this->type),
            'optionList' => $optionList = LookupBehaviours::for($this->type)['list'] ?? null,
            'optionBehaviour' => $optionList ? LookupBehaviours::for($optionList) : null,
            'confirming' => $this->confirmingDelete ? Lookup::find($this->confirmingDelete) : null,
        ]);
    }
}
