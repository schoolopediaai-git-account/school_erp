<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeHead;
use App\Models\Student;
use App\Services\FeeConcessionService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Concessions: the rules, who has them, and what they cost (M08-25).
 *
 * Three steps, in the order the work is done (owner, 2026-10-15: "step ke
 * hisab se, taki normal user ko samjhne main easy ho"):
 *
 *   1. rules    - make the kinds of concession, once a year, by the office;
 *   2. give     - give one to a student;
 *   3. register - approve what is waiting, and see who has what and the
 *                 total the school is giving up, the number trustees ask for
 *                 at audit and the one the legacy system could never produce.
 *
 * Granting never touches the ledger from here. It records a decision; the
 * calculation service posts the entries, and reverses them if the decision is
 * taken back.
 */
class Concessions extends Component
{
    use InteractsWithToasts, WithPagination;

    /** The step open: 'rules' (1), 'give' (2) or 'register' (3). */
    #[Url]
    public string $tab = 'register';

    public const STEPS = ['rules', 'give', 'register'];

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = '';

    /**
     * The column the register is sorted by, one of
     * FeeConcessionService::REGISTER_SORTS; none, the grant made last first.
     */
    #[Url]
    public string $sort = '';

    #[Url]
    public string $dir = 'asc';

    /** How many grants a page holds. The register is read, not scrolled. */
    public int $perPage = 25;

    /** The rule being added or edited. */
    public array $form = [
        'code' => '', 'name' => '', 'amount' => '', 'cap_amount' => '',
        'reason_code' => 'SIBLING', 'requires_approval' => true, 'head_ids' => [],
    ];

    public ?int $editingId = null;

    public bool $showForm = false;

    /** Granting: who, which rule, from when. */
    public string $grantSearch = '';

    /** Narrow the student list to a class, and a section of it. */
    public ?int $grantClass = null;

    public ?int $grantSection = null;

    /** How many students the pick list shows at once - a whole section fits. */
    public const GRANT_LIST_SIZE = 60;

    public ?int $grantStudentId = null;

    public ?int $grantConcessionId = null;

    public string $grantFrom = '';

    public string $grantReason = '';

    public bool $showGrant = false;

    /** The grant being revoked, and why. */
    public ?int $revokingId = null;

    public string $revokeReason = '';

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->grantFrom = $this->defaultGrantFrom();

        if (! in_array($this->tab, self::STEPS, true)) {
            $this->tab = 'register';
        }

        // A school with no kind of concession yet starts at step 1: nothing
        // can be given before there is something to give.
        if (request()->query('tab') === null && ! FeeConcession::query()->where('is_active', true)->exists()) {
            $this->tab = 'rules';
        }
    }

    /** A step of the bar, or Back / Continue under it. */
    public function goToStep(string $step): void
    {
        if (! in_array($step, self::STEPS, true)) {
            return;
        }

        $this->tab = $step;
        $this->showForm = false;
        $this->revokingId = null;
        $this->resetValidation();
    }

    /**
     * Narrowing the register puts you back on page one.
     *
     * Without this, searching a name from page four asks for page four of two
     * results and the screen goes blank, which reads as "no such student".
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    /**
     * A heading clicked: sort by it, or turn the direction round when it is
     * already the one in use.
     */
    public function sortOn(string $column): void
    {
        if (! in_array($column, FeeConcessionService::REGISTER_SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    // --------------------------------------------------------------- rules

    public function newRule(): void
    {
        $this->editingId = null;
        $this->form = [
            'code' => '', 'name' => '', 'amount' => '', 'cap_amount' => '',
            'reason_code' => 'SIBLING', 'requires_approval' => true, 'head_ids' => [],
        ];
        $this->showForm = true;
        $this->resetValidation();
    }

    public function editRule(int $id): void
    {
        $rule = FeeConcession::with('heads')->findOrFail($id);

        $this->editingId = $rule->id;
        $this->form = [
            'code' => $rule->code,
            'name' => $rule->name,
            'amount' => (string) (float) $rule->amount,
            'cap_amount' => $rule->cap_amount !== null ? (string) (float) $rule->cap_amount : '',
            'reason_code' => $rule->reason_code,
            'requires_approval' => (bool) $rule->requires_approval,
            'head_ids' => $rule->heads->pluck('id')->all(),
        ];
        $this->showForm = true;
        $this->resetValidation();
    }

    public function saveRule(): void
    {
        if ($this->denies($this->editingId ? 'fees.concession:edit' : 'fees.concession:add')) {
            return;
        }

        abort_unless(auth()->user()?->can('fees.concession'), 403);

        $this->validate([
            'form.code' => ['required', 'string', 'max:20'],
            'form.name' => ['required', 'string', 'max:80'],
            'form.amount' => ['required', 'numeric', 'min:1'],
            'form.reason_code' => ['required', 'string'],
        ], attributes: [
            'form.code' => __('code'), 'form.name' => __('name'),
            'form.amount' => __('amount'), 'form.reason_code' => __('reason'),
        ]);

        $this->guard(function () {
            app(FeeConcessionService::class)->save(
                $this->form,
                $this->editingId ? FeeConcession::find($this->editingId) : null,
            );

            $this->showForm = false;
            $this->editingId = null;
            $this->toast(__('Concession saved.'));
        });
    }

    #[Can('fees.concession:delete')]
    public function retireRule(int $id): void
    {
        abort_unless(auth()->user()?->can('fees.concession'), 403);

        app(FeeConcessionService::class)->retire(FeeConcession::findOrFail($id));
        $this->toast(__('Concession retired. Grants already given keep working until they are revoked.'));
    }

    // -------------------------------------------------------------- grants

    /** Step 2, with an empty form. */
    public function openGrant(): void
    {
        $this->tab = 'give';
        $this->showGrant = true;
        $this->reset(['grantSearch', 'grantClass', 'grantSection', 'grantStudentId', 'grantConcessionId', 'grantReason']);
        $this->grantFrom = $this->defaultGrantFrom();
        $this->resetValidation();
    }

    /**
     * The days a concession may start on: the current session's, no earlier
     * (owner, 2026-10-15) - an older date would reach into a session whose
     * bills are already settled. Nulls when no session is set.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function grantFromRange(): array
    {
        $session = app(SchoolContext::class)->session();

        return [$session?->starts_on?->toDateString(), $session?->ends_on?->toDateString()];
    }

    /** Today, kept inside the session. */
    private function defaultGrantFrom(): string
    {
        [$from, $to] = $this->grantFromRange();
        $today = now()->toDateString();

        return match (true) {
            $from !== null && $today < $from => $from,
            $to !== null && $today > $to => $to,
            default => $today,
        };
    }

    /**
     * The student is picked by id. The search, class and section stay, so
     * Change goes back to the same list.
     */
    public function chooseStudent(int $id): void
    {
        $this->grantStudentId = $id;
    }

    /** A new class always starts with no section chosen. */
    public function updatedGrantClass(): void
    {
        $this->grantSection = null;
    }

    #[Can('fees.concession:add')]
    public function grant(): void
    {
        abort_unless(auth()->user()?->can('fees.concession'), 403);

        $this->validate([
            'grantStudentId' => ['required', 'integer'],
            'grantConcessionId' => ['required', 'integer'],
            'grantFrom' => array_filter(['required', 'date',
                ($from = $this->grantFromRange()[0]) ? 'after_or_equal:'.$from : null,
                ($to = $this->grantFromRange()[1]) ? 'before_or_equal:'.$to : null,
            ]),
        ], messages: [
            'grantStudentId.required' => __('Pick a student.'),
            'grantConcessionId.required' => __('Pick a concession.'),
            'grantFrom.after_or_equal' => __('Pick a date in this session. It cannot be before the session starts.'),
            'grantFrom.before_or_equal' => __('Pick a date in this session. It cannot be after the session ends.'),
        ]);

        $this->guard(function () {
            $grant = app(FeeConcessionService::class)->grant(
                Student::findOrFail($this->grantStudentId),
                FeeConcession::findOrFail($this->grantConcessionId),
                $this->grantFrom,
                reason: $this->grantReason ?: null,
            );

            $this->showGrant = false;
            $this->tab = 'register';

            $this->toast($grant->status === FeeConcessionGrant::PENDING
                ? __('Granted — waiting for approval.')
                : __('Concession granted and applied.'));
        });
    }

    #[Can('fees.concession:edit')]
    public function approve(int $id): void
    {
        abort_unless(auth()->user()?->can('fees.concession.approve'), 403);

        $this->guard(function () use ($id) {
            app(FeeConcessionService::class)->approve(FeeConcessionGrant::findOrFail($id));
            $this->toast(__('Approved and applied to what is already billed.'));
        });
    }

    public function startRevoke(int $id): void
    {
        $this->revokingId = $id;
        $this->revokeReason = '';
        $this->resetValidation();
    }

    #[Can('fees.concession:delete')]
    public function revoke(): void
    {
        abort_unless(auth()->user()?->can('fees.concession'), 403);

        $this->validate(
            ['revokeReason' => ['required', 'string', 'min:3', 'max:200']],
            attributes: ['revokeReason' => __('reason')],
        );

        $this->guard(function () {
            app(FeeConcessionService::class)->revoke(
                FeeConcessionGrant::findOrFail($this->revokingId),
                $this->revokeReason,
            );

            $this->revokingId = null;
            $this->revokeReason = '';
            $this->toast(__('Concession revoked, and what it had given is reversed.'));
        });
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $register = app(FeeConcessionService::class)->register([
            'search' => $this->search ?: null,
            'status' => $this->status ?: null,
            'sort' => $this->sort,
            'dir' => $this->dir,
        ], perPage: max(10, min(100, $this->perPage)));

        $rules = FeeConcession::with(['reason', 'heads'])->orderBy('name')->get();

        return view('livewire.fees.concessions', [
            'rules' => $rules,
            'register' => $register,
            'reasons' => app(LookupCatalogue::class)->options('concession_reason'),
            'heads' => FeeHead::where('is_active', true)->chargeable()->orderBy('sort_order')->get(),
            'matches' => $this->tab === 'give' ? $this->studentMatches() : collect(),
            'grantClasses' => $this->tab === 'give' ? app(ClassSectionOptions::class)->classes() : [],
            'grantSections' => $this->tab === 'give' ? app(ClassSectionOptions::class)->sections($this->grantClass) : [],
            'grantStudent' => $this->grantStudentId ? Student::find($this->grantStudentId) : null,
            'statuses' => [
                FeeConcessionGrant::PENDING => __('Waiting for approval'),
                FeeConcessionGrant::ACTIVE => __('In force'),
                FeeConcessionGrant::REVOKED => __('Revoked'),
            ],
            'guide' => $this->guideSteps($rules->where('is_active', true)->isNotEmpty()),
        ]);
    }

    /** The walk-through for the step open - each step its own guide id. */
    public function guideId(): string
    {
        return match ($this->tab) {
            'rules' => 'concessions-types',
            'give' => 'concessions-give',
            default => 'concessions-check',
        };
    }

    /**
     * The "Show me how" balloons for the step open. Each names a real thing
     * on the page (`data-guide`); one not on screen - an Approve button with
     * nothing waiting, an Edit on an empty list - is skipped by x-guide. A
     * step about a button this person may not press is left out, with the
     * same checks the view makes, so no viewer's step names a button they
     * are not shown.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $hasRules): array
    {
        $canAdd = Gate::allows('fees.concession:add');
        $canEdit = Gate::allows('fees.concession:edit');
        $canDelete = Gate::allows('fees.concession:delete');
        $canApprove = $canEdit && Gate::allows('fees.concession.approve');

        $bar = '[data-guide="concession-steps"]';
        $next = '[data-guide="concession-next"]';

        if ($this->tab === 'rules') {
            $steps = [
                ['target' => $bar, 'title' => __('Three steps'), 'body' => __('First make the kinds of concession. Then give one to a student. Then approve the waiting ones and check the total. Press a step to open it.')],
                ['target' => '[data-guide="concession-rules"]', 'title' => __('Your kinds of concession'), 'body' => __('Each row is one kind, like a discount for a brother or sister. It shows the rupees off for the whole year, and which fees it comes off.')],
            ];

            if ($canAdd) {
                $steps[] = ['target' => '[data-guide="concession-new"]', 'title' => __('Make a new one'), 'body' => __('Press New concession. Type a name, a short code and the rupees off for the year. Tick the fees it comes off, or none for all fees. Then press Save.')];
            }

            if ($canEdit || $canDelete) {
                $steps[] = ['target' => '[data-guide="concession-edit"]', 'title' => __('Change or stop one'), 'body' => match (true) {
                    $canEdit && $canDelete => __('Press Edit on a row to change it. Press Retire to stop giving it. Students who already have it keep it until it is taken back.'),
                    $canEdit => __('Press Edit on a row to change it.'),
                    default => __('Press Retire on a row to stop giving it. Students who already have it keep it until it is taken back.'),
                }];
            }

            $steps[] = ['target' => $next, 'title' => __('Next: give to a student'), 'body' => __('Press Continue to give a concession to a student.')];

            return $steps;
        }

        if ($this->tab === 'give') {
            $steps = [
                ['target' => $bar, 'title' => __('Step 2 · Give to a student'), 'body' => __('Here you give one student a concession. Press Make concession types to go back to step 1.')],
            ];

            if ($canAdd && $hasRules) {
                array_push(
                    $steps,
                    ['target' => '[data-guide="grant-filters"]', 'title' => __('Find the student'), 'body' => __('Type two letters of the name or the admission number. Or choose a class, then a section, to list their students.')],
                    ['target' => '[data-guide="grant-student"]', 'title' => __('Pick the student'), 'body' => __('Press the right student in the list. Their name shows at the top. Press Change to pick somebody else.')],
                    ['target' => '[data-guide="grant-concession"]', 'title' => __('Pick the concession'), 'body' => __('Choose which concession this student gets. The rupees off for the year are shown next to its name.')],
                    ['target' => '[data-guide="grant-from"]', 'title' => __('From when'), 'body' => __('Choose the date it starts from. In Note, write in one line why this student gets it.')],
                    ['target' => '[data-guide="grant-give"]', 'title' => __('Save it'), 'body' => __('Press Give. If this concession needs approval, it waits in step 3 and the bill does not change yet. If not, it comes off the bill at once.')],
                );
            } else {
                $steps[] = $canAdd
                    ? ['target' => '[data-guide="grant-none"]', 'title' => __('Make one first'), 'body' => __('There is nothing to give yet. Go back to step 1 and make a kind of concession.')]
                    : ['target' => '[data-guide="grant-none"]', 'title' => __('You can only look'), 'body' => __('You do not have the Add permission on Concession setup, so you cannot give one. You can see who has one in step 3.')];
            }

            $steps[] = ['target' => $next, 'title' => __('Next: approve and check'), 'body' => __('Press Continue to see who has a concession and approve the waiting ones.')];

            return $steps;
        }

        $steps = [
            ['target' => $bar, 'title' => __('Step 3 · Approve and check'), 'body' => __('Here you approve the waiting ones and see who has a concession. Press a step above to go back to it.')],
            ['target' => '[data-guide="concession-totals"]', 'title' => __('The totals'), 'body' => __('Given up this session is the money the school does not take this year. Press a box to see the students behind it.')],
            ['target' => '[data-guide="concession-filters"]', 'title' => __('Find a student'), 'body' => __('Type a name or admission number in Search. Choose Waiting for approval in Status to see only the ones still waiting.')],
        ];

        if ($canAdd && $hasRules) {
            $steps[] = ['target' => '[data-guide="concession-give"]', 'title' => __('Give one more'), 'body' => __('Press Give a concession to go to step 2.')];
        }

        if ($canApprove) {
            $steps[] = ['target' => '[data-guide="concession-approve"]', 'title' => __('Approve'), 'body' => __('Press Approve on a waiting row. The concession then comes off the student’s bill, also on fees already billed.')];
        }

        if ($canDelete) {
            $steps[] = ['target' => '[data-guide="concession-revoke"]', 'title' => __('Take one back'), 'body' => __('Press Revoke on a row, type why, then press Revoke again. The money it took off is put back on the student’s bill.')];
        }

        return $steps;
    }

    // -------------------------------------------------------------- internal

    /**
     * The students to pick from: this session's, narrowed by what is typed
     * (two letters or more) and the class and section. Nothing until a class
     * is chosen or a name is typed - a whole school is not a pick list. One
     * more than GRANT_LIST_SIZE is read, so the view can say there are more.
     *
     * @return Collection<int, Student>
     */
    private function studentMatches()
    {
        $typed = mb_strlen(trim($this->grantSearch)) >= 2;

        if (! $typed && ! $this->grantClass) {
            return collect();
        }

        $term = '%'.trim($this->grantSearch).'%';
        $sessionId = app(SchoolContext::class)->sessionId();

        return Student::query()
            ->when($typed, fn ($query) => $query->where(fn ($q) => $q->where('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term)
                ->orWhere('admission_no', 'like', $term)))
            ->whereHas('enrollments', fn ($e) => $e
                ->where('academic_session_id', $sessionId)
                ->when($this->grantClass, fn ($e) => $e->where('school_class_id', $this->grantClass))
                ->when($this->grantClass && $this->grantSection, fn ($e) => $e->where('section_id', $this->grantSection)))
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id')
            ->limit(self::GRANT_LIST_SIZE + 1)
            ->get();
    }

    private function guard(callable $work): void
    {
        try {
            $work();
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }
}
