<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\FeeHead;
use App\Services\HeadAssignmentService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Fee setup → "Pick students" on a head that is for chosen students
 * only (owner, 2026-10-13: "yha pe hi ek option do assign to student ka").
 *
 * Transport, hostel, bus: some students of a class pay it, so it is never
 * given by class. This drawer lists the students (class, section, search),
 * ticked where they already have the head, and Save gives it to the newly
 * ticked and takes it off the unticked - after a confirm that names the
 * counts.
 *
 * Thin (ADR-002): the roster and the save are HeadAssignmentService's
 * headRoster() and sync(), the same path as Assign to students; this class
 * only keeps the ticks. Ticking a new student is Add, unticking one is
 * Delete (Settings → Permissions), the same split FeeAssignments makes. A
 * locked row (money taken, came with a group, an old price list) and a closed
 * session are shown, never changed.
 */
class PickHeadStudents extends Component
{
    use InteractsWithToasts;

    #[Locked]
    public int $headId;

    public ?int $class = null;

    /** A section of the chosen class; none until a class is picked. */
    public ?int $section = null;

    public string $search = '';

    /** @var list<int> students ticked, of those listed */
    public array $ticked = [];

    public bool $confirming = false;

    /** @var array<string, Collection<int, array<string, mixed>>> rosters read this request - never sent to the browser */
    private array $rosters = [];

    public function mount(int $headId): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        $head = FeeHead::query()->where('is_active', true)->find($headId);
        abort_if($head === null || ! $head->isForChosen(), 404);

        $this->headId = (int) $head->id;
        $this->startTicks();
    }

    /** A new class brings its own sections; the old one's is dropped. */
    public function updatedClass(): void
    {
        $this->section = null;
        $this->startTicks();
    }

    public function updatedSection(): void
    {
        $this->startTicks();
    }

    public function updatedSearch(): void
    {
        $this->startTicks();
    }

    /**
     * The All box: tick every listed row that may change, or untick them all
     * when every one already is. A locked row keeps its tick either way.
     */
    public function toggleAll(): void
    {
        $session = $this->session();

        if ($session === null) {
            return;
        }

        $rows = $this->roster($session);
        $free = $this->free($rows, $session);
        $ticked = $this->normalised($rows, $session);

        $this->ticked = array_diff($free, $ticked) === []
            ? array_values(array_diff($ticked, $free))
            : array_values(array_unique(array_merge($ticked, $free)));
    }

    /** Back to what is saved. */
    public function undo(): void
    {
        $this->startTicks();
    }

    /** Save, first: the counts, in the app's own confirm. */
    public function review(): void
    {
        $session = $this->session();

        if ($session === null || $this->closedRefused($session)) {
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

        if ($session === null || $this->closedRefused($session)) {
            return;
        }

        // The students listed, read again now - not a list the browser sent.
        $rows = $this->roster($session);
        $pending = $this->pending($rows, $session);

        if (! $this->mayDo($pending)) {
            return;
        }

        $listed = $rows->map(fn (array $row) => (int) $row['student']->id)->values()->all();

        try {
            $done = app(HeadAssignmentService::class)->sync($session, $this->headId, $listed, $this->normalised($rows, $session));
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->rosters = [];
        $this->startTicks();

        $line = implode(', ', [
            trans_choice('{0}None added|{1}1 added|[2,*]:count added', $done['added'], ['count' => $done['added']]),
            trans_choice('{0}none removed|{1}1 removed|[2,*]:count removed', $done['removed'], ['count' => $done['removed']]),
        ]).'.';

        $done['refused'] === [] ? $this->toast($line) : $this->toastInfo($line);

        if ($done['refused'] !== []) {
            $this->toastError(__('Not changed: :list', [
                'list' => collect($done['refused'])->take(5)->map(fn (array $r) => $r['student'].' - '.$r['reason'])->implode('; ')
                    .(count($done['refused']) > 5 ? ' '.__('and :count more.', ['count' => count($done['refused']) - 5]) : ''),
            ]));
        }

        // The strip under the chart counts "Pick students (12)" again.
        $this->dispatch('head-students-saved');
    }

    /** The drawer slid away: Fee setup forgets which head was open. */
    public function close(): void
    {
        $this->dispatch('pick-students-closed');
    }

    public function render()
    {
        $session = $this->session();
        $heads = app(HeadAssignmentService::class);

        $rows = $session === null ? collect() : $this->roster($session);
        $ticked = $session === null ? [] : $this->normalised($rows, $session);
        $canAdd = Gate::allows('fees.setup:add');
        $canDelete = Gate::allows('fees.setup:delete');
        $readOnly = $session === null || $session->isClosed();

        return view('livewire.fees.pick-head-students', [
            'summary' => $session === null ? null : $heads->headSummary($session, $this->headId),
            'readOnly' => $readOnly,
            'sessionName' => $session?->name,
            'rows' => $rows,
            'tickedNow' => $ticked,
            'free' => $session === null ? [] : $this->free($rows, $session),
            'pending' => $session === null ? ['add' => [], 'remove' => []] : $this->pending($rows, $session),
            'canAdd' => $canAdd,
            'canDelete' => $canDelete,
            'guide' => $this->guideSteps(! $readOnly && ($canAdd || $canDelete)),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'listing' => $this->listing(),
            'holders' => $session === null ? 0 : ($heads->holderCounts($session, [$this->headId])[$this->headId] ?? 0),
        ]);
    }

    /**
     * The drawer's walk-through, started by its own "Show me how" (the
     * page's walk-through never runs it). Ticking and saving are steps only
     * for whoever can change who pays.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $canChange): array
    {
        $steps = [
            [
                'target' => '[data-guide="pick-find"]',
                'title' => __('Pick the class'),
                'body' => __('Pick a class and a section, or type a name. The students are listed below.'),
            ],
            [
                'target' => '[data-guide="pick-tick"]',
                'title' => $canChange ? __('Tick who pays') : __('Who pays'),
                'body' => $canChange
                    ? __('A tick shows who has this fee. Tick a student to give it, untick to take it off. A locked row says why it cannot change.')
                    : __('A tick shows who already has this fee.'),
            ],
        ];

        if ($canChange) {
            $steps[] = [
                'target' => '[data-guide="pick-all"]',
                'title' => __('Tick everybody'),
                'body' => __('The All box ticks every student on the list.'),
            ];
            $steps[] = [
                'target' => '[data-guide="pick-save"]',
                'title' => __('Save'),
                'body' => __('Press Save. You see the names and the money first, and nothing changes until you say yes.'),
            ];
        }

        $steps[] = [
            'target' => '[data-guide="pick-notes"]',
            'title' => __('Good to know'),
            'body' => __('Only the students ticked here pay this fee. Students in other classes do not change when you save.'),
        ];

        return $steps;
    }

    // -------------------------------------------------------------- internal

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }

    private function closedRefused(AcademicSession $session): bool
    {
        if (! $session->isClosed()) {
            return false;
        }

        $this->toastError(__('The :session session is closed. Its fees can no longer change.', ['session' => $session->name]));

        return true;
    }

    /**
     * The students the filters list. Nobody until a class is picked or two
     * letters of a name are typed - the whole school's roll would be a
     * thousand rows nobody reads.
     */
    private function listing(): bool
    {
        return $this->class !== null || mb_strlen(trim($this->search)) >= 2;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function roster(AcademicSession $session): Collection
    {
        if (! $this->listing()) {
            return collect();
        }

        $key = json_encode([$this->class, $this->section, trim($this->search)]).'@'.$session->id;

        try {
            return $this->rosters[$key] ??= app(HeadAssignmentService::class)
                ->headRoster($session, $this->headId, $this->class, $this->section, null, null, trim($this->search));
        } catch (DomainRefusal) {
            // The head was removed while the drawer was open.
            return collect();
        }
    }

    /** Ticks as they are saved: whoever has the head. */
    private function startTicks(): void
    {
        $this->confirming = false;
        $session = $this->session();

        $this->ticked = $session === null
            ? []
            : $this->roster($session)->filter(fn (array $row) => (bool) $row['has'])->map(fn (array $row) => (int) $row['student']->id)->values()->all();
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
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<int>
     */
    private function free(Collection $rows, AcademicSession $session): array
    {
        return $rows->filter(fn (array $row) => $this->mayChange($row, $session))
            ->map(fn (array $row) => (int) $row['student']->id)
            ->values()
            ->all();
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
                ? in_array((int) $row['student']->id, $ticked, true)
                : (bool) $row['has'])
            ->map(fn (array $row) => (int) $row['student']->id)
            ->values()
            ->all();
    }

    /**
     * What Save would do.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array{add: list<array<string, mixed>>, remove: list<array<string, mixed>>}
     */
    private function pending(Collection $rows, AcademicSession $session): array
    {
        $ticked = $this->normalised($rows, $session);
        $add = [];
        $remove = [];

        foreach ($rows as $row) {
            $on = in_array((int) $row['student']->id, $ticked, true);

            if ($on && ! $row['has']) {
                $add[] = $row;
            } elseif (! $on && $row['has']) {
                $remove[] = $row;
            }
        }

        return ['add' => $add, 'remove' => $remove];
    }

    /** @param array{add: list<mixed>, remove: list<mixed>} $pending */
    private function mayDo(array $pending): bool
    {
        if ($pending['add'] !== [] && $this->denies('fees.setup:add')) {
            return false;
        }

        return ! ($pending['remove'] !== [] && $this->denies('fees.setup:delete'));
    }
}
