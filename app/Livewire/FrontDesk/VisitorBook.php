<?php

namespace App\Livewire\FrontDesk;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Visitor;
use App\Services\VisitorService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * The visitor book (front-desk-module.md §5; M23-30, M23-31).
 *
 * Built for the gate on a phone: "Visitor in" opens the drawer with the
 * mobile number first - a returning visitor's name fills itself - then the
 * name, how many, who the visitor is, why and whom to meet; the time is now
 * already. Class, section and child show only for a visitor type that works
 * as Parent. The rest (the ID number, a photo, a note) is below, for when it
 * is needed. Inside now lists who has not left, each with "Mark out".
 *
 * Thin (ADR-002): every rule and every write is VisitorService's.
 */
class VisitorBook extends Component
{
    use InteractsWithToasts, WithFileUploads, WithPagination;

    private const TABS = [VisitorService::TAB_INSIDE, VisitorService::TAB_TODAY, VisitorService::TAB_ALL];

    #[Url(except: VisitorService::TAB_INSIDE)]
    public string $tab = VisitorService::TAB_INSIDE;

    #[Url(except: '')]
    public string $search = '';

    /** One day, on the All tab (Y-m-d). */
    #[Url(except: '')]
    public string $date = '';

    /** A purpose code. */
    #[Url(except: '')]
    public string $purpose = '';

    public bool $showForm = false;

    /** The visit being edited; null = a new one. */
    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    public ?TemporaryUploadedFile $photo = null;

    /** "Came before on 03/10/2026" under the mobile, for a returning visitor. */
    public string $returning = '';

    public ?int $removingId = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('frontdesk.visitors'), 403);

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = VisitorService::TAB_INSIDE;
        }

        $this->resetForm();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'date', 'purpose'], true)) {
            $this->resetPage();
        }
    }

    public function showTab(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : VisitorService::TAB_INSIDE;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'date', 'purpose']);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->date !== '' || $this->purpose !== '';
    }

    // ------------------------------------------------------------ the drawer

    public function start(): void
    {
        if ($this->denies('frontdesk.visitors:add')) {
            return;
        }

        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        if ($this->denies('frontdesk.visitors:edit')) {
            return;
        }

        $visitor = Visitor::query()->with('student.currentEnrollment')->find($id);

        if ($visitor === null) {
            return;
        }

        $this->resetForm();
        $enrollment = $visitor->student?->currentEnrollment;

        $this->editingId = $visitor->id;
        $this->form = [
            'mobile' => (string) $visitor->mobile,
            'name' => $visitor->name,
            'people_count' => (string) $visitor->people_count,
            'visitor_type' => (string) app(LookupCatalogue::class)->code($visitor->visitor_type_id),
            'purpose' => (string) app(LookupCatalogue::class)->code($visitor->purpose_id),
            'meet_staff_id' => $visitor->meet_staff_id ? (string) $visitor->meet_staff_id : '',
            'class_id' => $enrollment?->school_class_id ? (string) $enrollment->school_class_id : '',
            'section_id' => $enrollment?->section_id ? (string) $enrollment->section_id : '',
            'student_id' => $visitor->student_id ? (string) $visitor->student_id : '',
            // Never shown back: only the last 4 are kept, and an empty box
            // on save keeps them.
            'id_proof' => '',
            'visited_on' => $visitor->visited_on->toDateString(),
            'in_time' => $visitor->inLabel(),
            'out_time' => (string) $visitor->outLabel(),
            'note' => (string) $visitor->note,
        ];
        $this->showForm = true;
    }

    public function close(): void
    {
        $this->resetForm();
    }

    /** A returning visitor: the newest visit with this mobile gives the name. */
    public function updatedFormMobile(string $value): void
    {
        $this->returning = '';

        if ($this->editingId !== null) {
            return;
        }

        $last = app(VisitorService::class)->lastByMobile($value);

        if ($last === null) {
            return;
        }

        if (trim((string) ($this->form['name'] ?? '')) === '') {
            $this->form['name'] = $last->name;
        }

        // Who they were last time, while still on the list.
        $lastType = app(LookupCatalogue::class)->code($last->visitor_type_id);
        if (($this->form['visitor_type'] ?? '') === '' && in_array($lastType, app(LookupCatalogue::class)->codes('visitor_type', activeOnly: true), true)) {
            $this->form['visitor_type'] = (string) $lastType;
        }

        $this->returning = __('Came before on :date', ['date' => $last->visited_on->format('d/m/Y')]);
    }

    /** Only a parent brings a child: any other type empties class, section and child. */
    public function updatedFormVisitorType(string $value): void
    {
        if (! app(VisitorService::class)->isParentType($value)) {
            $this->form['class_id'] = '';
            $this->form['section_id'] = '';
            $this->form['student_id'] = '';
            $this->resetValidation(['form.class_id', 'form.section_id', 'form.student_id']);
        }
    }

    public function updatedFormClassId(): void
    {
        $this->form['section_id'] = '';
        $this->form['student_id'] = '';
    }

    public function updatedFormSectionId(): void
    {
        $this->form['student_id'] = '';
    }

    /** Checked as soon as it is picked, not only on Save. */
    public function updatedPhoto(): void
    {
        $this->validateOnly('photo', $this->photoRules(), app(VisitorService::class)->messages());
    }

    public function dropPhoto(): void
    {
        $this->photo = null;
        $this->resetValidation('photo');
    }

    public function save(VisitorService $visitors): void
    {
        $editing = $this->editingId !== null;

        if ($this->denies($editing ? 'frontdesk.visitors:edit' : 'frontdesk.visitors:add')) {
            return;
        }

        $rules = [];
        foreach ($visitors->rules($editing, VisitorService::VIA_DESK, $this->form) as $field => $rule) {
            if ($field !== 'photo') {
                $rules['form.'.$field] = $rule;
            }
        }

        $messages = [];
        foreach ($visitors->messages() as $key => $message) {
            $messages[str_starts_with($key, 'photo.') ? $key : 'form.'.$key] = $message;
        }

        $this->validate($rules + $this->photoRules(), $messages, [
            'form.name' => __('name'), 'form.people_count' => __('how many'), 'form.visited_on' => __('date'),
            'form.class_id' => __('class'), 'form.section_id' => __('section'), 'form.student_id' => __('child'),
        ]);

        $data = [...$this->form, 'photo' => $this->photo];

        try {
            $visitor = $editing
                ? $visitors->update(Visitor::query()->findOrFail($this->editingId), $data, VisitorService::VIA_DESK)
                : $visitors->checkIn($data, auth()->user(), VisitorService::VIA_DESK);
        } catch (DomainRefusal $refusal) {
            $refusal->field
                ? $this->addError($refusal->field === 'photo' ? 'photo' : 'form.'.$refusal->field, $refusal->getMessage())
                : $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast($editing
            ? __(':name saved.', ['name' => $visitor->name])
            : __(':name is in at :time.', ['name' => $visitor->name, 'time' => $visitor->inLabel()]));

        $this->resetForm();
        $this->resetPage();
    }

    // ------------------------------------------------------------ out, remove

    #[Can('frontdesk.visitors:edit')]
    public function markOut(int $id, VisitorService $visitors): void
    {
        $visitor = Visitor::query()->find($id);

        if ($visitor === null) {
            return;
        }

        if (! $visitor->isInside()) {
            $this->toastInfo(__(':name was already marked out at :time.', ['name' => $visitor->name, 'time' => $visitor->outLabel()]));

            return;
        }

        try {
            $visitor = $visitors->markOut($visitor);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__(':name is out at :time.', ['name' => $visitor->name, 'time' => $visitor->outLabel()]));
    }

    public function confirmRemove(int $id): void
    {
        if ($this->denies('frontdesk.visitors:delete')) {
            return;
        }

        $this->removingId = Visitor::query()->whereKey($id)->exists() ? $id : null;
    }

    public function cancelRemove(): void
    {
        $this->removingId = null;
    }

    #[Can('frontdesk.visitors:delete')]
    public function remove(VisitorService $visitors): void
    {
        $visitor = $this->removingId ? Visitor::query()->find($this->removingId) : null;
        $this->removingId = null;

        if ($visitor === null) {
            return;
        }

        $visitors->remove($visitor);

        if ($this->editingId === $visitor->id) {
            $this->resetForm();
        }

        $this->toast(__('The visit of :name is removed.', ['name' => $visitor->name]));
    }

    #[Can('frontdesk.visitors:edit')]
    public function removeSavedPhoto(VisitorService $visitors): void
    {
        $visitor = $this->editingId ? Visitor::query()->find($this->editingId) : null;

        if ($visitor !== null) {
            $visitors->removePhoto($visitor);
            $this->toast(__('Photo taken off.'));
        }
    }

    // ------------------------------------------------------------ helpers

    private function resetForm(): void
    {
        $now = CarbonImmutable::now(VisitorService::TZ);

        $this->form = [
            'mobile' => '',
            'name' => '',
            'people_count' => '1',
            'visitor_type' => '',
            'purpose' => '',
            'meet_staff_id' => '',
            'class_id' => '',
            'section_id' => '',
            'student_id' => '',
            'id_proof' => '',
            'visited_on' => $now->toDateString(),
            'in_time' => $now->format('H:i'),
            'out_time' => '',
            'note' => '',
        ];
        $this->editingId = null;
        $this->photo = null;
        $this->returning = '';
        $this->showForm = false;
        $this->resetValidation();
    }

    /** @return array<string, list<mixed>> */
    private function photoRules(): array
    {
        return ['photo' => ['nullable', 'image', 'max:'.VisitorService::MAX_PHOTO_KB]];
    }

    /**
     * The "Show me how" walk-through, in the order the gate works.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'target' => '[data-guide="visitor-in"]',
                'title' => __('Write a visitor in'),
                'body' => __('Press Visitor in when someone comes to the gate. Type the mobile first: if they came before, the name fills itself.'),
            ],
            [
                'target' => '[data-guide="visitor-tabs"]',
                'title' => __('Who is inside'),
                'body' => __('Inside now shows the visitors who have not left yet. Today shows everyone who came today. All shows every visit.'),
            ],
            [
                'target' => '[data-guide="visitor-out"]',
                'title' => __('Mark them out'),
                'body' => __('When a visitor leaves, press Mark out. The time is written by itself.'),
            ],
            [
                'target' => '[data-guide="visitor-filters"]',
                'title' => __('Find a visit'),
                'body' => __('Search by name or mobile. Pick a purpose, or on All a date, to make the list shorter.'),
            ],
            [
                'target' => '[data-guide="visitor-print"]',
                'title' => __('Print the register'),
                'body' => __('Print today’s register prints every visit of the day on A4, with a column for the visitor to sign.'),
            ],
        ];
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function formGuideSteps(): array
    {
        return [
            [
                'target' => '[data-guide="visitor-form-main"]',
                'title' => __('The must-fill boxes'),
                'body' => __('Mobile, name, how many people, who the visitor is and why they came. The date and in time are now already.'),
            ],
            [
                'target' => '[data-guide="visitor-form-meet"]',
                'title' => __('Whom they meet'),
                'body' => __('Pick the staff member. When the visitor is a parent, the class, the section and the child show up: pick all three.'),
            ],
            [
                'target' => '[data-guide="visitor-form-id"]',
                'title' => __('ID and photo'),
                'body' => __('Only the last 4 digits of the ID are kept, never the full number. On a phone, Take photo opens the camera.'),
            ],
        ];
    }

    #[Layout('components.layouts.app')]
    public function render(VisitorService $visitors, LookupCatalogue $lookups)
    {
        $rows = $visitors->browse($this->tab, $this->search, $this->tab === VisitorService::TAB_ALL ? $this->date : null, $this->purpose)
            ->with(['meetStaff:id,first_name,middle_name,last_name', 'student:id,first_name,middle_name,last_name,is_rte,concession_type_id', 'purpose:id,code,name', 'visitorType:id,code,name'])
            ->paginate(25);

        $classId = ($this->form['class_id'] ?? '') !== '' ? (int) $this->form['class_id'] : null;
        $sectionId = ($this->form['section_id'] ?? '') !== '' ? (int) $this->form['section_id'] : null;
        $editing = $this->editingId ? Visitor::query()->find($this->editingId) : null;

        return view('livewire.front-desk.visitor-book', [
            'rows' => $rows,
            'counts' => $visitors->counts(),
            'purposes' => $lookups->options('visit_purpose'),
            'visitorTypes' => $lookups->options('visitor_type'),
            'formIsParent' => $this->showForm && $visitors->isParentType((string) ($this->form['visitor_type'] ?? '')),
            'admissionPurposes' => $visitors->admissionPurposeIds(),
            'canEnquire' => Gate::allows('admissions.enquiries') && Gate::allows('admissions.enquiries:add'),
            'canAdd' => Gate::allows('frontdesk.visitors:add'),
            'canEdit' => Gate::allows('frontdesk.visitors:edit'),
            'canDelete' => Gate::allows('frontdesk.visitors:delete'),
            'editing' => $editing,
            'staff' => $this->showForm ? $visitors->staffOptions($editing?->meet_staff_id) : [],
            'classes' => $this->showForm ? app(ClassSectionOptions::class)->classes() : [],
            'sections' => $this->showForm ? app(ClassSectionOptions::class)->sections($classId) : [],
            // The children once a section is picked (a parent's section is required).
            'students' => $this->showForm ? $visitors->studentOptions($sectionId ? $classId : null, $sectionId, $editing?->student_id) : [],
            'formIsAdmission' => $this->showForm && $visitors->isAdmission((string) ($this->form['purpose'] ?? '')),
            'removing' => $this->removingId ? Visitor::query()->find($this->removingId) : null,
            'today' => $visitors->today(),
            'guide' => $this->guideSteps(),
            'formGuide' => $this->formGuideSteps(),
        ])->title(__('Visitor book'));
    }
}
