<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\Student;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\HeadAssignmentService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\PageActions;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Fee setup → Assign to students, one fees group at a time.
 *
 * The school's old "Fees Assign" screen, carried over (owner, 2026-09-25):
 * pick one fees group - "CLASS (I-V) FEE" - and its heads, amounts and
 * instalments are shown, read only; pick a class (and section, category,
 * house), and every student in it is listed with a tick box. Students who
 * already have the group start ticked. Ticking gives a student every head of
 * the group at the group's amounts; unticking takes them off. Save does both
 * at once, for exactly the students on screen, after a confirm that names
 * them.
 *
 * Nothing is typed here: the amounts and the dates belong to the group - set
 * on the class fee chart for a class's group, and under "Groups given by
 * ticks" below (TickGroups) for one with no class.
 *
 * Thin (ADR-002): the groups, the summary, the roster and the sync all come
 * from FeeGroupService; one student's heads in the side panel come from
 * HeadAssignmentService. This class only keeps the ticks.
 *
 * Buttons follow the page's actions (Settings → Permissions): ticking a new
 * student is Add, unticking one who has the group is Delete. A tick somebody
 * may not change is disabled on screen and ignored on the server. A closed
 * session is shown, never changed.
 */
class FeeAssignments extends Component
{
    use InteractsWithToasts;

    private const SORTS = ['name', 'admission', 'class', 'roll', 'father', 'category', 'gender', 'status'];

    /**
     * Filters that list a different set of students; changing one starts the
     * ticks afresh. Group and class have hooks of their own.
     */
    private const ROSTER_FILTERS = ['section', 'category', 'house', 'search'];

    // ----------------------------------------------------------- the group

    #[Url]
    public ?int $group = null;

    // --------------------------------------------------------- the filters

    #[Url]
    public ?int $class = null;

    /** A section of the chosen class; none until a class is picked. */
    #[Url]
    public ?int $section = null;

    /** A `category` lookup code - the URL and the screen speak codes (ADR-017). */
    #[Url]
    public ?string $category = null;

    /** A `house` lookup code. */
    #[Url]
    public ?string $house = null;

    #[Url]
    public string $search = '';

    #[Url]
    public string $sort = 'class';

    #[Url]
    public string $dir = 'asc';

    // ------------------------------------------------------------ the ticks

    /** @var list<int> students ticked, of those on screen */
    public array $ticked = [];

    public bool $confirming = false;

    /**
     * What the last Save did - kept on screen, not only toasted, because the
     * names of the students it could not change are the useful part.
     *
     * @var array{added: int, removed: int, unchanged: int, refused: list<array{student: string, reason: string}>}|null
     */
    public ?array $outcome = null;

    // ---------------------------------------------------------- side panel

    public ?int $panelId = null;

    /** @var array<string, Collection<int, array<string, mixed>>> rosters read this request - never sent to the browser */
    private array $rosters = [];

    /** @var Collection<int, array<string, mixed>>|null */
    private ?Collection $groupList = null;

    /** The head assignment being taken off, awaiting a reason. */
    public ?int $removingId = null;

    public string $removeReason = '';

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        $this->group = $this->readyGroup($this->group);

        if ($this->class === null) {
            $this->section = null;
        }

        $this->startTicks();
    }

    public function updated(string $property): void
    {
        if (in_array($property, self::ROSTER_FILTERS, true)) {
            $this->startTicks();
        }
    }

    /** A group that is not ready yet cannot be picked, whatever the browser sent. */
    public function updatedGroup(): void
    {
        $this->group = $this->readyGroup($this->group);
        $this->outcome = null;
        $this->startTicks();
    }

    /** A new class brings its own sections; the old one's is dropped. */
    public function updatedClass(): void
    {
        $this->section = null;
        $this->startTicks();
    }

    public function sortOn(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
    }

    /**
     * The heading's All box: tick every row that may change, or untick them
     * all when every one already is. A locked row, and a row this person may
     * not change, keeps its tick either way.
     */
    public function toggleAll(): void
    {
        $session = $this->session();

        if ($session === null) {
            return;
        }

        $rows = $this->roster($session);
        $free = $rows->filter(fn (array $row) => $this->mayChange($row, $session))
            ->map(fn (array $row) => $this->studentId($row))
            ->values()
            ->all();

        $ticked = $this->normalised($rows, $session);
        $allOn = array_diff($free, $ticked) === [];

        $this->ticked = $allOn
            ? array_values(array_diff($ticked, $free))
            : array_values(array_unique(array_merge($ticked, $free)));
    }

    /** Back to what is saved: every tick as the student stands now. */
    public function undo(): void
    {
        $this->startTicks();
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'category', 'house', 'search']);
        $this->startTicks();
    }

    public function dismissOutcome(): void
    {
        $this->outcome = null;
    }

    // ---------------------------------------------------------------- save

    /** Save: first the names, spelled out, then the change. */
    public function review(): void
    {
        $session = $this->session();

        if ($session === null || $this->group === null || $this->closedRefused($session)) {
            return;
        }

        $pending = $this->pending($this->roster($session), $session);

        if ($pending['add'] === [] && $pending['remove'] === []) {
            $this->toastInfo(__('Nothing has changed. Tick or untick a student first.'));

            return;
        }

        if (! $this->mayDo($pending)) {
            return;
        }

        $this->confirming = true;
    }

    public function cancel(): void
    {
        $this->confirming = false;
    }

    public function save(): void
    {
        $this->confirming = false;
        $session = $this->session();

        if ($session === null || $this->group === null || $this->closedRefused($session)) {
            return;
        }

        // Exactly the students on screen, read again now - not a list the
        // browser sent. Anybody not listed is left as they are.
        $rows = $this->roster($session);
        $pending = $this->pending($rows, $session);

        if (! $this->mayDo($pending)) {
            return;
        }

        $listed = $rows->map(fn (array $row) => $this->studentId($row))->values()->all();

        try {
            $outcome = $this->groups()->syncGroup($session, (int) $this->group, $listed, $this->normalised($rows, $session));
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->outcome = [
            'added' => (int) $outcome['added'],
            'removed' => (int) $outcome['removed'],
            'unchanged' => (int) $outcome['unchanged'],
            'refused' => array_values(array_map(
                fn (array $r) => ['student' => (string) $r['student'], 'reason' => (string) $r['reason']],
                $outcome['refused'],
            )),
        ];

        // The table reads again, so the ticks are the new truth.
        $this->forgetReads();
        $this->startTicks();

        $line = $this->outcomeLine($this->outcome);
        $this->outcome['refused'] === [] ? $this->toast($line) : $this->toastInfo($line);
    }

    // ---------------------------------------------------------- side panel

    public function open(int $studentId): void
    {
        $this->closePanel();
        $this->panelId = $studentId;
    }

    public function closePanel(): void
    {
        $this->reset(['panelId', 'removingId', 'removeReason']);
        $this->resetErrorBag();
    }

    public function startRemove(int $assignmentId): void
    {
        $this->removingId = $assignmentId;
        $this->removeReason = '';
        $this->resetErrorBag('removeReason');
    }

    public function keepHead(): void
    {
        $this->reset(['removingId', 'removeReason']);
        $this->resetErrorBag('removeReason');
    }

    public function removeHead(): void
    {
        $session = $this->session();

        if ($session === null || $this->removingId === null || $this->closedRefused($session) || $this->denies('fees.setup:delete')) {
            return;
        }

        $this->validate(
            ['removeReason' => ['required', 'string', 'max:200']],
            ['removeReason.required' => __('Say why it is being taken off — it is kept with the student’s fee record.')],
        );

        $held = $this->panelId
            ? $this->heads()->headsFor($session, $this->panelId)->firstWhere('assignment_id', $this->removingId)
            : null;

        try {
            $this->heads()->removeHead($session, $this->removingId, $this->removeReason);
        } catch (DomainRefusal $refusal) {
            // Said beside the head, where the clerk is looking: usually
            // "money has been taken on it - refund it first".
            $this->addError('removeReason', $refusal->getMessage());

            return;
        }

        $this->keepHead();
        $this->forgetReads();
        // A student missing one head of the group no longer "has it" on the table.
        $this->startTicks();
        $this->toast(__('“:head” is off, and its unpaid charges were reversed.', ['head' => $held['head'] ?? __('The head')]));
    }

    public function render()
    {
        $session = $this->session();
        $lookups = app(LookupCatalogue::class);

        $groups = $this->groupList($session);
        $summary = $session && $this->group ? $this->summary($session) : null;
        $listing = $session !== null && $this->group !== null && $this->class !== null;

        $rows = $listing ? $this->sorted($this->withNewTag($this->roster($session), $session)) : collect();
        $ticked = $listing ? $this->normalised($rows, $session) : [];
        $pending = $listing ? $this->pending($rows, $session) : ['add' => [], 'remove' => [], 'unchanged' => 0];

        $free = $listing
            ? $rows->filter(fn (array $row) => $this->mayChange($row, $session))->map(fn (array $row) => $this->studentId($row))->values()->all()
            : [];

        return view('livewire.fees.fee-assignments', [
            'session' => $session,
            'readOnly' => $session === null || $session->isClosed(),
            'groups' => $groups,
            'summary' => $summary,
            'listing' => $listing,
            'rows' => $rows,
            'tickedNow' => $ticked,
            'free' => $free,
            'allOn' => $free !== [] && array_diff($free, $ticked) === [],
            'pending' => $pending,
            'canAdd' => Gate::allows('fees.setup:add'),
            'canDelete' => Gate::allows('fees.setup:delete'),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'categories' => $lookups->options('category'),
            'houses' => $lookups->options('house'),
            'panel' => $this->panelId && $session ? $this->panel($session, $rows, $summary['name'] ?? null) : null,
            'outcomeLine' => $this->outcome ? $this->outcomeLine($this->outcome) : null,
            'canCollect' => Gate::allows('fees.collect'),
        ]);
    }

    // -------------------------------------------------------------- internal

    private function groups(): FeeGroupService
    {
        return app(FeeGroupService::class);
    }

    private function heads(): HeadAssignmentService
    {
        return app(HeadAssignmentService::class);
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }

    private function denies(string $ability): bool
    {
        if (Gate::allows($ability)) {
            return false;
        }

        $this->toastError(__('You do not have permission to :action here. Ask the admin to give it on Settings → Permissions.', [
            'action' => mb_strtolower(PageActions::actionLabel($ability)),
        ]));

        return true;
    }

    private function closedRefused(AcademicSession $session): bool
    {
        if (! $session->isClosed()) {
            return false;
        }

        $this->toastError(__('The :session session is closed. Its fees can no longer change.', ['session' => $session->name]));

        return true;
    }

    /** The group asked for, if it exists and is ready to give; otherwise none. */
    private function readyGroup(?int $id): ?int
    {
        if ($id === null) {
            return null;
        }

        $group = $this->groupList($this->session())->firstWhere('id', $id);

        return $group !== null && ($group['ready'] ?? false) ? (int) $group['id'] : null;
    }

    /** @return array<string, mixed>|null */
    private function summary(AcademicSession $session): ?array
    {
        try {
            return $this->groups()->groupSummary($session, (int) $this->group);
        } catch (DomainRefusal) {
            return null;
        }
    }

    /**
     * The students the filters list, for the group picked. Nobody is listed
     * until a group and a class are picked.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function roster(AcademicSession $session): Collection
    {
        if ($this->group === null || $this->class === null) {
            return collect();
        }

        $args = [
            $session,
            (int) $this->group,
            $this->class,
            $this->section,
            $this->category ?: null,
            app(LookupCatalogue::class)->find('house', $this->house),
            $this->search,
        ];

        // One read per request: a hook, the ticks and the render all ask.
        $key = json_encode(array_slice($args, 1)).'@'.$session->id;

        return $this->rosters[$key] ??= $this->groups()->groupRoster(...$args);
    }

    /**
     * Every group, read once per request.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function groupList(?AcademicSession $session): Collection
    {
        return $this->groupList ??= $this->groups()->groups($session);
    }

    /** A group made, changed or deleted under "Groups given by ticks": read the list again. */
    #[On('fee-groups-changed')]
    public function groupsChanged(): void
    {
        $this->forgetReads();
    }

    /** After a write, the next read goes to the database again. */
    private function forgetReads(): void
    {
        $this->rosters = [];
        $this->groupList = null;
    }

    /**
     * The "New admission" tag. groupRoster() does not carry it, so it is
     * asked of the ledger - the same rule that decides who pays a head for
     * new admissions only.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function withNewTag(Collection $rows, AcademicSession $session): Collection
    {
        $ledger = app(FeeLedgerService::class);

        return $rows->map(fn (array $row) => $row + ['is_new' => $ledger->isNewAdmission($row['student'], $session)]);
    }

    /** Ticks as they are saved: whoever has the group. */
    private function startTicks(): void
    {
        $this->confirming = false;
        $session = $this->session();

        $this->ticked = $session === null
            ? []
            : $this->roster($session)->filter(fn (array $row) => (bool) $row['has'])->map(fn (array $row) => $this->studentId($row))->values()->all();
    }

    /** @param array<string, mixed> $row */
    private function studentId(array $row): int
    {
        return (int) $row['student']->id;
    }

    /**
     * May this person change this row's tick? Not on a closed session, not a
     * locked row, not adding without Add or removing without Delete.
     *
     * @param  array<string, mixed>  $row
     */
    private function mayChange(array $row, AcademicSession $session): bool
    {
        if ($session->isClosed() || $row['locked']) {
            return false;
        }

        return $row['has'] ? Gate::allows('fees.setup:delete') : Gate::allows('fees.setup:add');
    }

    /**
     * The ticks as they may stand: a row this person may not change keeps
     * what is saved, whatever the browser sent.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<int>
     */
    private function normalised(Collection $rows, AcademicSession $session): array
    {
        $ticked = array_map('intval', $this->ticked);

        return $rows
            ->filter(fn (array $row) => $this->mayChange($row, $session)
                ? in_array($this->studentId($row), $ticked, true)
                : (bool) $row['has'])
            ->map(fn (array $row) => $this->studentId($row))
            ->values()
            ->all();
    }

    /**
     * What Save would do.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array{add: list<array<string, mixed>>, remove: list<array<string, mixed>>, unchanged: int}
     */
    private function pending(Collection $rows, AcademicSession $session): array
    {
        $ticked = $this->normalised($rows, $session);
        $add = [];
        $remove = [];

        foreach ($rows as $row) {
            $on = in_array($this->studentId($row), $ticked, true);

            if ($on && ! $row['has']) {
                $add[] = $row;
            } elseif (! $on && $row['has']) {
                $remove[] = $row;
            }
        }

        return ['add' => $add, 'remove' => $remove, 'unchanged' => $rows->count() - count($add) - count($remove)];
    }

    /** @param array{add: list<mixed>, remove: list<mixed>, unchanged: int} $pending */
    private function mayDo(array $pending): bool
    {
        if ($pending['add'] !== [] && $this->denies('fees.setup:add')) {
            return false;
        }

        return ! ($pending['remove'] !== [] && $this->denies('fees.setup:delete'));
    }

    /**
     * Everything the side panel shows for one student.
     *
     * A head that came with the group picked is marked, so the panel says
     * "untick them on the list" instead of offering a Remove the service
     * refuses (a group is given and taken off whole).
     *
     * @param  Collection<int, array<string, mixed>>  $rows  the students on screen
     * @return array<string, mixed>|null
     */
    private function panel(AcademicSession $session, Collection $rows, ?string $groupName): ?array
    {
        $student = Student::query()->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'photo'])->find($this->panelId);

        if ($student === null) {
            return null;
        }

        $row = $rows->first(fn (array $r) => $this->studentId($r) === (int) $student->id);
        $fromGroup = array_map('intval', $row['assignment_ids'] ?? []);

        $has = $this->heads()->headsFor($session, $student->id)
            ->map(fn (array $head) => $head + ['in_group' => in_array((int) $head['assignment_id'], $fromGroup, true)]);

        return [
            'student' => $student,
            'heads' => $has,
            'group' => $groupName,
            'removing' => $this->removingId ? $has->firstWhere('assignment_id', $this->removingId) : null,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function sorted(Collection $rows): Collection
    {
        $key = in_array($this->sort, self::SORTS, true) ? $this->sort : 'class';
        $desc = $this->dir === 'desc';

        $roll = function (array $row) {
            $roll = $row['enrollment']?->roll_no;

            return $roll === null || $roll === '' ? null : (ctype_digit((string) $roll) ? (int) $roll : (string) $roll);
        };

        $text = fn (mixed $value) => $value === null || $value === '' ? null : mb_strtolower((string) $value);

        $value = fn (array $row) => match ($key) {
            'name' => mb_strtolower($row['student']->fullName()),
            'admission' => $text($row['student']->admission_no),
            // Numbers as numbers: 2 before 10.
            'roll' => $roll($row),
            'father' => $text($row['father'] ?? null),
            'category' => $text($row['category'] ?? null),
            'gender' => $text($row['gender'] ?? null),
            // Those who have it first, then those who have part of it, then the rest.
            'status' => $row['has'] ? (($row['partial'] ?? false) ? 1 : 0) : 2,
            // Class order, then section, then roll - the register's order.
            'class' => [
                (int) ($row['enrollment']?->schoolClass?->sequence ?? PHP_INT_MAX),
                (string) ($row['enrollment']?->section?->name ?? ''),
                $roll($row) ?? PHP_INT_MAX,
            ],
        };

        // Blanks last either way; the name breaks every tie, so the order
        // never reshuffles between loads.
        return $rows->sort(function (array $a, array $b) use ($value, $desc) {
            [$x, $y] = [$value($a), $value($b)];

            if (($x === null) !== ($y === null)) {
                return $x === null ? 1 : -1;
            }

            $order = $x <=> $y;

            if ($desc) {
                $order = -$order;
            }

            return $order !== 0 ? $order : [mb_strtolower($a['student']->fullName()), $a['student']->id] <=> [mb_strtolower($b['student']->fullName()), $b['student']->id];
        })->values();
    }

    /** @param array{added: int, removed: int, unchanged: int, refused: list<array<string, string>>} $outcome */
    private function outcomeLine(array $outcome): string
    {
        $parts = [
            trans_choice('{0}None added|{1}1 added|[2,*]:count added', $outcome['added'], ['count' => $outcome['added']]),
            trans_choice('{0}none removed|{1}1 removed|[2,*]:count removed', $outcome['removed'], ['count' => $outcome['removed']]),
        ];

        $line = implode(', ', $parts);

        if ($outcome['refused'] !== []) {
            $line .= '; '.trans_choice('{1}1 couldn’t be changed|[2,*]:count couldn’t be changed', count($outcome['refused']), ['count' => count($outcome['refused'])]);
        }

        return $line.'.';
    }
}
