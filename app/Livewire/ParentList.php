<?php

namespace App\Livewire;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksDistricts;
use App\Models\Family;
use App\Models\Guardian;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Forms\PrefixedRules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Parents, one row per family (Parent ID). Change a father's number or the
 * home address here and every brother and sister has it - nobody opens each
 * child's record for it.
 *
 * Thin (ADR-002): the rules are the student form's own (StudentRequest), and
 * the write is StudentService::updateFamily.
 */
class ParentList extends Component
{
    use InteractsWithToasts, PicksDistricts, WithFileUploads, WithPagination;

    /** What the parents' side of the family is: the fields this page edits. */
    public const FIELDS = [
        'father_name', 'father_mobile', 'father_email', 'father_occupation', 'father_annual_income',
        'mother_name', 'mother_mobile', 'mother_email', 'mother_occupation',
        'permanent_address', 'permanent_city', 'permanent_district_id', 'permanent_state_code', 'permanent_pin',
    ];

    /** The columns a heading can sort the list by (sorted()). */
    private const SORTS = ['code', 'father', 'mother'];

    #[Url]
    public string $search = '';

    #[Url]
    public int $perPage = 15;

    /**
     * The column the list is sorted by, one of SORTS. Newest Parent ID first
     * by default: the family admitted last is the one somebody comes to fix.
     */
    #[Url]
    public string $sort = 'code';

    #[Url]
    public string $dir = 'desc';

    /** The family open in the side panel, in the URL so a link reopens it. */
    #[Url(as: 'parent')]
    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** A district being added to the chosen state's list ("+ Add a district"). */
    public array $newDistrict = ['permanent' => ''];

    /**
     * Photographs chosen in the panel, keyed FATHER / MOTHER. Stored on save,
     * with the rest of the family's details.
     *
     * @var array<string, mixed>
     */
    public array $photos = [];

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        if ($this->editingId) {
            $this->edit($this->editingId);
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    /**
     * A heading clicked: sort by it, or turn the direction round when it is
     * already the one in use.
     */
    public function sortOn(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function edit(int $id): void
    {
        $family = $this->visible()->with(['father', 'mother', 'students'])->find($id);

        if (! $family) {
            $this->closeEdit();

            return;
        }

        $child = $family->latestChild();

        $this->editingId = $family->id;
        $this->form = [
            'father_name' => $family->father?->name,
            'father_mobile' => $family->father?->mobile,
            'father_email' => $family->father?->email,
            'father_occupation' => $family->father?->occupation,
            'father_annual_income' => $family->father?->annual_income,
            'mother_name' => $family->mother?->name,
            'mother_mobile' => $family->mother?->mobile,
            'mother_email' => $family->mother?->email,
            'mother_occupation' => $family->mother?->occupation,
            // The home the children share, from the child admitted last.
            'permanent_address' => $child?->permanent_address,
            'permanent_city' => $child?->permanent_city,
            'permanent_district_id' => $child?->permanent_district_id,
            'permanent_state_code' => $child?->permanent_state_code,
            'permanent_pin' => $child?->permanent_pin,
        ];

        $this->resetValidation();
    }

    /** Take a parent's photograph off, straight away. */
    #[Can('parents.view:edit')]
    public function removePhoto(string $relationship, StudentService $students): void
    {
        abort_unless(in_array($relationship, ['FATHER', 'MOTHER'], true), 404);

        $family = $this->visible()->findOrFail($this->editingId);

        try {
            $students->removeParentPhoto($family, $relationship);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        unset($this->photos[$relationship]);
        $this->toast(__('Photograph removed.'));
    }

    /** A new state brings its own districts: the old one is cleared. */
    public function updatedForm(mixed $value, string $key): void
    {
        $this->stateChanged($key);
    }

    /** @return list<string> */
    protected function districtAddresses(): array
    {
        return ['permanent'];
    }

    public function closeEdit(): void
    {
        $this->editingId = null;
        $this->form = [];
        $this->photos = [];
        $this->resetValidation();
    }

    #[Can('parents.view:edit')]
    public function save(StudentService $students): void
    {
        $family = $this->visible()->findOrFail($this->editingId);

        $this->validate(
            $this->rules() + [
                'photos.FATHER' => ['nullable', 'image', 'max:4096'],
                'photos.MOTHER' => ['nullable', 'image', 'max:4096'],
            ],
            PrefixedRules::messages(StudentRequest::messagesFor()) + [
                'photos.*.image' => __('A photograph is an image — JPG, PNG or WebP.'),
                'photos.*.max' => __('The photograph must be under 4 MB.'),
            ],
            PrefixedRules::attributes(StudentRequest::rulesFor(), StudentRequest::attributeNames()),
        );

        try {
            $family = $students->updateFamily($family, array_intersect_key($this->form, array_flip(self::FIELDS)), auth()->id());

            foreach (['FATHER', 'MOTHER'] as $relationship) {
                if (! empty($this->photos[$relationship])) {
                    $students->setParentPhoto($family, $relationship, $this->photos[$relationship]);
                }
            }
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(trans_choice(
            '{1}Parent :code saved — their child has it now.|[2,*]Parent :code saved — all :count children have it now.',
            $family->students->count(),
            ['code' => $family->code, 'count' => $family->students->count()],
        ));

        $this->closeEdit();
    }

    /** The student form's rules for the fields this page edits. */
    private function rules(): array
    {
        // The district is picked from the chosen state's list, as on the
        // student form - an id, checked to belong to that state.
        $all = StudentRequest::rulesFor(null, 'form.');

        return collect(self::FIELDS)
            ->filter(fn (string $field) => isset($all[$field]))
            ->mapWithKeys(fn (string $field) => ["form.{$field}" => $all[$field]])
            ->all();
    }

    /**
     * The families this person may see: those with a child enrolled in the
     * session picked in the top bar (families carry no session of their own,
     * so they follow their children - owner, 2026-12-06), and for a teacher
     * only those with such a child in a class they teach (TeachingScope).
     */
    private function visible(): Builder
    {
        return Family::query()->whereHas('students', $this->children());
    }

    /**
     * The children shown: enrolled in the selected session, and for a teacher
     * only those in their own classes.
     */
    private function children(): \Closure
    {
        $scope = app(TeachingScope::class);
        $sessionId = app(SchoolContext::class)->sessionId();

        return fn ($q) => $scope->onStudents($q, auth()->user())
            ->whereHas('enrollments', fn ($e) => $e->where('academic_session_id', $sessionId));
    }

    /**
     * The order the headings ask for. The Parent ID by its running number
     * (SPH-PAR-00002 before SPH-PAR-00010), the parents' names through
     * subqueries so the search's whereHas stays as it is. A blank name goes
     * last either way; the Parent ID breaks every tie.
     *
     * @param  Builder<Family>  $query
     */
    private function sorted(Builder $query): void
    {
        $dir = $this->dir === 'desc' ? 'desc' : 'asc';
        $sort = in_array($this->sort, self::SORTS, true) ? $this->sort : 'code';

        if ($sort !== 'code') {
            $name = Guardian::query()
                ->select('name')
                ->whereColumn('guardians.family_id', 'families.id')
                ->where('relationship_id', app(LookupCatalogue::class)->id('relationship', strtoupper($sort)))
                ->limit(1);

            $query->orderByRaw("nullif(({$name->toSql()}), '') IS NULL", $name->getBindings())
                ->orderBy($name, $dir);
        }

        $codeDir = $sort === 'code' ? $dir : 'asc';

        $query->orderByRaw("cast(substring_index(families.code, '-', -1) as unsigned) {$codeDir}")
            ->orderBy('families.code', $codeDir)
            ->orderBy('families.id', $codeDir);
    }

    /** @return Builder<Family> the families as the search and the headings leave them, children loaded */
    private function filtered(): Builder
    {
        $term = trim($this->search);
        $digits = (string) preg_replace('/\D/', '', $term);

        $children = $this->children();

        return $this->visible()
            ->with([
                'father', 'mother',
                'students' => fn ($q) => $children($q)->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])->orderBy('id'),
            ])
            ->when($term !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('code', 'like', "%{$term}%")
                ->orWhereHas('guardians', fn ($g) => $g
                    ->where('name', 'like', "%{$term}%")
                    ->when(strlen($digits) >= 4, fn ($g) => $g->orWhere('mobile', 'like', '%'.substr($digits, -10).'%')))
                ->orWhereHas('students', fn ($s) => $s->search($term))))
            ->tap(fn (Builder $query) => $this->sorted($query));
    }

    /**
     * The "Show me how" walk-through. Balloons about what this person may not
     * do - change a family, Parent logins - are left out; the row menu's is
     * skipped by the guide while no family is on the list.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $canEdit = Gate::allows('parents.view:edit');
        $canLogins = Abilities::allows(auth()->user(), 'parents.logins');

        return array_values(array_filter([
            [
                'title' => __('One row per family'),
                'body' => __('Each row is one family with its own Parent ID. Brothers and sisters share the same father and mother here.'),
            ],
            [
                'target' => '[data-guide="search"]',
                'title' => __('Find a family'),
                'body' => __("Type a Parent ID, a parent's name or mobile number, or a child's name. The list changes as you type. Clear shows every family again."),
            ],
            [
                'target' => '[data-guide="row-actions"]',
                'title' => $canEdit ? __("Change a parent's details") : __('See a family'),
                'body' => $canEdit
                    ? __('Click a row, or Edit under Actions. Change the details and press Save for all children.')
                    : __("Click a row, or View under Actions, to see the parents' details and the home address."),
            ],
            $canLogins ? [
                'target' => '[data-guide="row-actions"]',
                'title' => __('Login access'),
                'body' => __("Login access in Actions opens the family's logins for the School ERP and the parents app."),
            ] : null,
            $canLogins ? [
                'target' => '[data-guide="parent-logins"]',
                'title' => __('Logins for the app'),
                'body' => __('Parent logins is where each family gets its user name and password for the parents app.'),
            ] : null,
        ]));
    }

    /**
     * The walk-through of the panel that shows one family. Somebody without
     * Edit reads the family there; their guide says so and names no Save.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function familyGuideSteps(): array
    {
        $canEdit = Gate::allows('parents.view:edit');

        return array_values(array_filter([
            [
                'target' => '[data-guide="family-father"]',
                'title' => __('Father and mother'),
                'body' => $canEdit
                    ? __("Type the father's and the mother's details. The mother's are just below the father's.")
                    : __("The father's and the mother's details. You can only read them here."),
            ],
            $canEdit ? [
                'target' => '[data-guide="family-photo"]',
                'title' => __('Photographs'),
                'body' => __('Choose a file to add or change a photograph. It is stored when you save. Remove photograph takes it off after asking you.'),
            ] : null,
            [
                'target' => '[data-guide="family-address"]',
                'title' => __('Home address'),
                'body' => $canEdit
                    ? __('The address is saved on every child of the family. Pick the State first, then the District.')
                    : __('The home address all the children share.'),
            ],
            [
                'target' => '[data-guide="family-children"]',
                'title' => __('Children'),
                'body' => __('Press a child to open their record in a new tab.'),
            ],
            $canEdit ? [
                'target' => '[data-guide="family-save"]',
                'title' => __('Save for all children'),
                'body' => __('Saves the changes for every brother and sister and closes the panel. Cancel closes it without saving.'),
            ] : [
                'target' => '[data-guide="family-close"]',
                'title' => __('Close'),
                'body' => __('Close shuts this panel and takes you back to the list.'),
            ],
        ]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $children = $this->children();

        $families = $this->filtered()->paginate($this->perPage);

        return view('livewire.parent-list', [
            'families' => $families,
            'guide' => $this->guideSteps(),
            'familyGuide' => $this->editingId ? $this->familyGuideSteps() : [],
            'canManageLogins' => Abilities::allows(auth()->user(), 'parents.logins'),
            'editing' => $this->editingId ? $this->visible()->with([
                'father', 'mother',
                'students' => fn ($q) => $children($q)->with(['currentEnrollment.schoolClass', 'currentEnrollment.section']),
            ])->find($this->editingId) : null,
            'states' => app(LookupCatalogue::class)->options('state'),
            'districts' => $this->editingId ? $this->allDistrictOptions() : [],
            'districtHelpers' => $this->editingId
                ? $this->districtHelpers($this->visible()->find($this->editingId)?->latestChild())
                : [],
        ]);
    }
}
