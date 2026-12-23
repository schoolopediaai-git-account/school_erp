<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\FeeAssignment;
use App\Models\FeeGroup;
use App\Models\SchoolClass;
use App\Services\FeeChartService;
use App\Services\FeeGroupService;
use App\Services\FeeOverviewExportService;
use App\Services\FeeOverviewService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fee setup → Who pays what: every student this session with the fee groups
 * and heads they carry, what that bills in the year, what is paid and what
 * is due now.
 *
 * One change can be made here: a fee given by mistake comes off (owner,
 * 2026-09-26) - a whole group, or a head given on its own, or an old price
 * list - but only while nothing has been collected from the student this
 * session. After a payment it stays until the receipt is cancelled in
 * Collect fees; FeeOverviewService::unassign() refuses it either way.
 *
 * The question it answers is the office's "who has which fees?" - by class
 * and section, by group, or just "who has nothing assigned yet?" (Show: No
 * fees assigned), which is the list a clerk works through in April.
 *
 * Paging: a list that is one section (a section picked, or a class that runs
 * no sections) is shown whole - it is at most a register's worth, and a clerk
 * checking a section wants it on one screen. Anything wider pages at 50, to
 * keep a request inside the payload budget (R-9, section 8.2).
 *
 * Many at once (owner, 2026-10-15): a tick before each student, a tick for
 * the page, then a fee group to Assign to the ticked students or Unassign
 * from them - behind one confirm. Each student goes through the same path as
 * one at a time (FeeGroupService::giveToStudents, FeeOverviewService::
 * unassign), so a student who has paid, already has the group, or is in a
 * class the group is not for is skipped and named, never half done.
 *
 * Thin (ADR-002): the rows and the totals come from FeeOverviewService, the
 * group options from FeeGroupService, and unassigning is the service's too.
 * This class holds the filters, the sort and the fee waiting on a yes.
 */
class FeeOverview extends Component
{
    use InteractsWithToasts, WithPagination;

    public const PER_PAGE = 50;

    private const SORTS = ['name', 'class', 'roll', 'billed', 'paid', 'due'];

    private const SHOWS = ['all', 'none', 'some'];

    /** Filters that list a different set of students; each starts at page 1. */
    private const FILTERS = ['class', 'section', 'group', 'show', 'search'];

    #[Url]
    public ?int $class = null;

    /** A section of the chosen class; none until a class is picked. */
    #[Url]
    public ?int $section = null;

    /** A fee group: only the students who carry it. */
    #[Url]
    public ?int $group = null;

    /** all | none (no fees assigned) | some (with fees). */
    #[Url]
    public string $show = 'all';

    #[Url]
    public string $search = '';

    #[Url]
    public string $sort = 'class';

    #[Url]
    public string $dir = 'asc';

    /** The fee waiting on the Unassign confirm: whose, and which assignment. */
    #[Locked]
    public ?int $unassignStudent = null;

    #[Locked]
    public ?int $unassignAssignment = null;

    /** @var list<string> the ticked students' ids */
    public array $picked = [];

    /** The fee group the ticked students get, or lose. */
    public string $bulkGroup = '';

    /** 'assign' or 'unassign' while its confirm is open. */
    #[Locked]
    public string $bulkAction = '';

    /** @var Collection<int, array<string, mixed>>|null rows read this request - never sent to the browser */
    private ?Collection $rows = null;

    /** @var array<int, string>|null */
    private ?array $groupNames = null;

    /** @var array<int, array<int, string>> class id => its sections, read this request */
    private array $sectionNames = [];

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        if ($this->class === null) {
            $this->section = null;
        }

        $this->tidy();
    }

    public function updated(string $property): void
    {
        if (in_array($property, self::FILTERS, true)) {
            $this->tidy();
            $this->resetPage();
            // A tick on a student the list no longer shows would act unseen.
            $this->picked = [];
        }
    }

    /** A new class brings its own sections; the old one's is dropped. */
    public function updatedClass(): void
    {
        $this->section = null;
        $this->resetPage();
    }

    public function sortOn(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'group', 'show', 'search']);
        $this->resetPage();
    }

    /**
     * The tick in the heading: every student on this page, or none of them.
     *
     * @param  list<int|string>  $ids  the page's students, as the view lists them
     */
    public function pickPage(bool $on, array $ids): void
    {
        $ids = array_map('strval', array_filter(array_map('intval', $ids), fn (int $id) => $id > 0));

        $this->picked = $on
            ? array_values(array_unique([...$this->picked, ...$ids]))
            : array_values(array_diff($this->picked, $ids));
    }

    public function clearPicked(): void
    {
        $this->reset(['picked', 'bulkAction']);
    }

    /** Assign or Unassign under the ticks: checked here, then asked. */
    public function askBulk(string $action): void
    {
        $session = $this->session();
        $ability = ['assign' => 'fees.setup:add', 'unassign' => 'fees.setup:delete'][$action] ?? null;

        if ($ability === null || $session === null || $session->isClosed() || ! Gate::allows($ability)) {
            return;
        }

        if ($this->pickedIds() === []) {
            $this->toastError(__('Tick the students first.'));

            return;
        }

        if (! array_key_exists((int) $this->bulkGroup, $this->groupOptions())) {
            $this->addError('bulkGroup', __('Pick the fee group.'));

            return;
        }

        $this->resetErrorBag('bulkGroup');
        $this->bulkAction = $action;
    }

    public function cancelBulk(): void
    {
        $this->bulkAction = '';
    }

    public function runBulk(FeeGroupService $groups, FeeOverviewService $overview): void
    {
        $action = $this->bulkAction;
        $this->bulkAction = '';
        $session = $this->session();
        $ids = $this->pickedIds();
        $group = FeeGroup::query()->active()->with('classes')->find((int) $this->bulkGroup);

        $ability = ['assign' => 'fees.setup:add', 'unassign' => 'fees.setup:delete'][$action] ?? null;
        abort_unless($ability !== null && Gate::allows($ability), 403);

        if ($session === null || $session->isClosed() || $ids === [] || $group === null) {
            return;
        }

        try {
            [$done, $skipped, $refused] = $action === 'assign'
                ? $this->assignMany($groups, $session, $group, $ids)
                : $this->unassignMany($overview, $session, $group, $ids);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->rows = null;
        $this->picked = [];

        $message = $action === 'assign'
            ? trans_choice('{0}:group was not given to anybody new.|{1}:group given to 1 student.|[2,*]:group given to :count students.', $done, ['group' => $group->name, 'count' => $done])
            : trans_choice('{0}:group was not taken off anybody.|{1}:group unassigned from 1 student.|[2,*]:group unassigned from :count students.', $done, ['group' => $group->name, 'count' => $done]);

        if ($skipped > 0) {
            $message .= ' '.trans_choice(
                $action === 'assign' ? '{1}1 already had it.|[2,*]:count already had it.' : '{1}1 did not have it.|[2,*]:count did not have it.',
                $skipped,
                ['count' => $skipped],
            );
        }

        $done > 0 ? $this->toast($message) : $this->toastInfo($message);

        if ($refused !== []) {
            $this->toastError(__('Some students were left out: :list', [
                'list' => collect($refused)->take(5)->map(fn (array $r) => $r['student'].' - '.$r['reason'])->implode('; ')
                    .(count($refused) > 5 ? ' '.__('and :count more.', ['count' => count($refused) - 5]) : ''),
            ]));
        }
    }

    /** × on a chip: ask first, naming the fee, the student and the money. */
    public function confirmUnassign(int $studentId, int $assignmentId): void
    {
        $session = $this->session();

        if ($session === null || ! Gate::allows('fees.setup:delete')) {
            return;
        }

        $row = $this->studentRow($session, $studentId);

        if ($row === null || $this->target($row, $assignmentId) === null) {
            $this->toastError(__('That fee is not on this student this session any more.'));

            return;
        }

        $this->unassignStudent = $studentId;
        $this->unassignAssignment = $assignmentId;
    }

    public function cancelUnassign(): void
    {
        $this->reset(['unassignStudent', 'unassignAssignment']);
    }

    #[Can('fees.setup:delete')]
    public function unassign(FeeOverviewService $overview): void
    {
        $session = $this->session();
        [$studentId, $assignmentId] = [$this->unassignStudent, $this->unassignAssignment];
        $this->cancelUnassign();

        if ($session === null || $studentId === null || $assignmentId === null) {
            return;
        }

        $row = $this->studentRow($session, $studentId);

        try {
            $done = $overview->unassign($session, $studentId, $assignmentId);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        // Read again: the student's chips and figures have changed.
        $this->rows = null;

        $this->toast(trans_choice(
            '{1}:fee unassigned from :student — 1 head.|[2,*]:fee unassigned from :student — :count heads.',
            $done['removed'],
            ['fee' => $done['label'], 'student' => $row === null ? __('the student') : $row['student']->first_name, 'count' => $done['removed']],
        ));
    }

    /** Everybody the filters leave - every page, not only this one - as Excel. */
    public function export(FeeOverviewExportService $export): StreamedResponse
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        $session = $this->session();
        abort_if($session === null, 404);

        return $export->download($this->sorted($this->read($session)), 'fees-who-pays-what-'.now()->format('Y-m-d').'.xlsx');
    }

    public function render()
    {
        $session = $this->session();
        $this->tidy();

        $rows = $session === null ? collect() : $this->sorted($this->read($session));
        $whole = $this->oneSection();
        $page = $whole ? 1 : max(1, $this->getPage());
        $size = $whole ? max(1, $rows->count()) : self::PER_PAGE;

        $paged = new LengthAwarePaginator(
            $rows->forPage($page, $size)->values(),
            $rows->count(),
            $size,
            $page,
            ['path' => route('fees.setup'), 'pageName' => 'page'],
        );

        $overview = $session === null ? null : app(FeeOverviewService::class);
        $totals = $overview?->totals($session, $this->class, $this->section, $this->search, $this->group);

        return view('livewire.fees.fee-overview', [
            'session' => $session,
            'rows' => $paged,
            // The fee chart each student on the page follows (owner,
            // 2026-11-01), when the school has two or more.
            'feeCharts' => app(FeeChartService::class)->chartNames(collect($paged->items())->map(fn (array $r) => $r['enrollment'] ?? null)),
            'whole' => $whole,
            'totals' => $totals,
            // Across the session, with no filter: "nobody has fees yet" is a
            // different empty state from "nobody matches". Read again only
            // when the filtered figure cannot already say so.
            'anyAssigned' => $overview !== null && ((int) ($totals['with_fees'] ?? 0) > 0 || (int) ($overview->totals($session)['with_fees'] ?? 0) > 0),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => $this->sectionOptions(),
            'groups' => $this->groupOptions(),
            'shows' => [
                'all' => __('All students'),
                'none' => __('No fees assigned'),
                'some' => __('With fees'),
            ],
            'canCollect' => Gate::allows('fees.collect'),
            // The ticks and the bar under them: somebody who may assign or
            // unassign, in a session still open.
            'canBulkAssign' => $session !== null && ! $session->isClosed() && Gate::allows('fees.setup:add'),
            'canBulkUnassign' => $session !== null && ! $session->isClosed() && Gate::allows('fees.setup:delete'),
            'bulkGroupName' => $this->groupOptions()[(int) $this->bulkGroup] ?? null,
            // × on the chips: a user who may delete, in a session still open.
            'canUnassign' => $session !== null && ! $session->isClosed() && Gate::allows('fees.setup:delete'),
            'unassigning' => $this->pendingUnassign($session),
            'filtered' => $this->class !== null || $this->group !== null || $this->show !== 'all' || $this->search !== '',
        ]);
    }

    // -------------------------------------------------------------- internal

    /**
     * A student's row as the list reads it - searched for among everybody,
     * not only the filtered list, so a confirm survives a filter change.
     *
     * @return array<string, mixed>|null
     */
    private function studentRow(AcademicSession $session, int $studentId): ?array
    {
        $find = fn (Collection $rows) => $rows->first(fn (array $r) => (int) $r['student']->id === $studentId);

        return $find($this->read($session)) ?? $find(app(FeeOverviewService::class)->rows($session));
    }

    /**
     * What the confirm names: the fee, the student, and the charges that
     * come off with it.
     *
     * @return array{label: string, student: string, amount: float, heads: int}|null
     */
    private function pendingUnassign(?AcademicSession $session): ?array
    {
        if ($session === null || $this->unassignStudent === null || $this->unassignAssignment === null) {
            return null;
        }

        $row = $this->studentRow($session, $this->unassignStudent);

        return $row === null ? null : $this->target($row, $this->unassignAssignment);
    }

    /**
     * One fee on a student's row, as its × names it: a group comes off whole,
     * so every head it brought is counted; a head given on its own, or an old
     * price list, comes off as that one assignment.
     *
     * @param  array<string, mixed>  $row
     * @return array{label: string, student: string, amount: float, heads: int}|null
     */
    private function target(array $row, int $assignmentId): ?array
    {
        $heads = collect($row['heads'] ?? []);
        $picked = $heads->first(fn (array $h) => (int) ($h['assignment_id'] ?? 0) === $assignmentId);

        if ($picked === null) {
            return null;
        }

        $groupId = $picked['group_id'] ?? null;
        $lines = $groupId !== null
            ? $heads->filter(fn (array $h) => ($h['group_id'] ?? null) === $groupId)
            : $heads->filter(fn (array $h) => (int) ($h['assignment_id'] ?? 0) === $assignmentId);

        return [
            'label' => $groupId === null && $picked['via'] === FeeOverviewService::GIVEN_ON_ITS_OWN
                ? (string) $picked['head']
                : (string) $picked['via'],
            'student' => $row['student']->fullName(),
            'amount' => (float) $lines->sum(fn (array $h) => (float) $h['amount']),
            'heads' => $lines->count(),
        ];
    }

    /** @return list<int> */
    private function pickedIds(): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $this->picked), fn (int $id) => $id > 0)));
    }

    /**
     * The group to the ticked students. A group kept for some classes goes
     * only to students in them; the rest are named, not given it.
     *
     * @param  list<int>  $ids
     * @return array{0: int, 1: int, 2: list<array{student: string, reason: string}>} given, already had it, left out
     */
    private function assignMany(FeeGroupService $groups, AcademicSession $session, FeeGroup $group, array $ids): array
    {
        $refused = [];
        $classIds = $group->classes->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($classIds !== []) {
            $keep = [];

            foreach ($ids as $id) {
                $row = $this->studentRow($session, $id);
                $classId = (int) ($row['enrollment']?->school_class_id ?? 0);

                if ($row !== null && in_array($classId, $classIds, true)) {
                    $keep[] = $id;
                } else {
                    $refused[] = [
                        'student' => $row === null ? __('A student') : $row['student']->fullName(),
                        'reason' => __('this fee group is not for :class', ['class' => $row['enrollment']?->schoolClass?->name ?? __('their class')]),
                    ];
                }
            }

            $ids = $keep;
        }

        if ($ids === []) {
            return [0, 0, $refused];
        }

        $done = $groups->giveToStudents($session, $group, $ids);

        return [$done['added'], $done['unchanged'], [...$refused, ...$done['refused']]];
    }

    /**
     * The group off the ticked students, one at a time, as its own Unassign
     * would: a student who has paid this session is named and keeps it.
     *
     * @param  list<int>  $ids
     * @return array{0: int, 1: int, 2: list<array{student: string, reason: string}>} taken off, did not have it, left out
     */
    private function unassignMany(FeeOverviewService $overview, AcademicSession $session, FeeGroup $group, array $ids): array
    {
        [$done, $without, $refused] = [0, 0, []];

        foreach ($ids as $id) {
            $assignmentId = FeeAssignment::query()
                ->where('academic_session_id', $session->id)
                ->where('student_id', $id)
                ->where('fee_group_id', $group->id)
                ->active()
                ->value('id');

            if ($assignmentId === null) {
                $without++;

                continue;
            }

            try {
                $overview->unassign($session, $id, (int) $assignmentId);
                $done++;
            } catch (DomainRefusal) {
                $row = $this->studentRow($session, $id);
                $refused[] = ['student' => $row === null ? __('A student') : $row['student']->fullName(), 'reason' => __('paid already, so it stays')];
            }
        }

        return [$done, $without, $refused];
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }

    /**
     * Whatever the URL or the browser sent, the filters and the sort hold
     * values this screen knows.
     */
    private function tidy(): void
    {
        if (! in_array($this->show, self::SHOWS, true)) {
            $this->show = 'all';
        }

        if (! in_array($this->sort, self::SORTS, true)) {
            $this->sort = 'class';
        }

        if (! in_array($this->dir, ['asc', 'desc'], true)) {
            $this->dir = 'asc';
        }

        if ($this->group !== null && ! array_key_exists($this->group, $this->groupOptions())) {
            $this->group = null;
        }

        if ($this->class !== null && ! SchoolClass::query()->whereKey($this->class)->exists()) {
            $this->class = null;
        }

        if ($this->section !== null && ! array_key_exists($this->section, $this->sectionOptions())) {
            $this->section = null;
        }
    }

    /** @return Collection<int, array<string, mixed>> */
    private function read(AcademicSession $session): Collection
    {
        return $this->rows ??= app(FeeOverviewService::class)
            ->rows($session, $this->class, $this->section, $this->search, $this->group, $this->show);
    }

    /**
     * One section on screen: a section picked, or a class that runs none.
     * Such a list is shown whole.
     */
    private function oneSection(): bool
    {
        return $this->class !== null && ($this->section !== null || $this->sectionOptions() === []);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function sorted(Collection $rows): Collection
    {
        $key = $this->sort;
        $desc = $this->dir === 'desc';

        $roll = function (array $row) {
            $roll = $row['enrollment']?->roll_no;

            return $roll === null || $roll === '' ? null : (ctype_digit((string) $roll) ? (int) $roll : (string) $roll);
        };

        $value = fn (array $row) => match ($key) {
            'name' => mb_strtolower($row['student']->fullName()),
            // Numbers as numbers: 2 before 10.
            'roll' => $roll($row),
            // Money compared in paise, so float noise never reorders two equal sums.
            // The Payable column (the URL keeps its old name, "billed").
            'billed' => (int) round((float) $row['payable'] * 100),
            'paid' => (int) round((float) $row['paid'] * 100),
            'due' => (int) round((float) $row['due'] * 100),
            // Class order, then section, then roll - the register's order.
            default => [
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

    /**
     * The sections the chosen class runs, read once per request.
     *
     * @return array<int, string>
     */
    private function sectionOptions(): array
    {
        if (! $this->class) {
            return [];
        }

        return $this->sectionNames[$this->class] ??= app(ClassSectionOptions::class)->sections($this->class);
    }

    /** @return array<int, string> */
    private function groupOptions(): array
    {
        return $this->groupNames ??= app(FeeGroupService::class)->groups()
            ->mapWithKeys(fn (array $g) => [(int) $g['id'] => (string) $g['name']])
            ->all();
    }
}
