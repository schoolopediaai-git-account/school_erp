<?php

namespace App\Livewire\Academics;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\ResultSetup;
use App\Models\SchoolClass;
use App\Models\SessionRollover;
use App\Models\SessionRolloverStudent;
use App\Services\RolloverService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Academics → Promotion (M07-03).
 *
 * The end of the year on one screen, in the order it actually happens: set the
 * rules, make the list, read it, change what is wrong, approve it, and only
 * then move everybody. Closing the year that is finished is the last step, and
 * it is here because it is the same afternoon's work.
 *
 * Thin by ADR-002: every rule is RolloverService's.
 */
class Rollover extends Component
{
    use InteractsWithToasts;

    /** The rollover being looked at, in the URL so a link reopens it. */
    #[Url(as: 'move')]
    public ?int $rolloverId = null;

    /** @var array{from_session: string, to_session: string, result_setup: string, compartment: string, no_result: string, copy_teachers: bool} */
    public array $form = [
        'from_session' => '',
        'to_session' => '',
        'result_setup' => '',
        'compartment' => SessionRolloverStudent::PROMOTE,
        'no_result' => SessionRolloverStudent::PROMOTE,
        'copy_teachers' => false,
    ];

    public bool $editing = false;

    /** Narrowing the list while reading it. */
    public string $classFilter = '';

    public string $decisionFilter = '';

    /** Rows ticked, for one decision on all of them. @var list<int> */
    public array $selected = [];

    /** What the ticked rows are given. @var array{decision: string, class: string, section: string} */
    public array $bulk = ['decision' => '', 'class' => '', 'section' => ''];

    public bool $confirmingExecute = false;

    public ?int $confirmingDelete = null;

    /** The session being closed or reopened, once the question is asked. */
    public ?int $confirmingClose = null;

    public ?int $confirmingReopen = null;

    public function mount(): void
    {
        if ($this->rolloverId === null && ($first = SessionRollover::query()->recent()->first())) {
            $this->rolloverId = $first->id;
        }
    }

    public function open(int $id): void
    {
        $this->rolloverId = $id;
        $this->editing = false;
        $this->selected = [];
        $this->classFilter = '';
        $this->decisionFilter = '';
        $this->resetErrorBag();
    }

    // ================================================== the rules of a move

    public function startAdding(): void
    {
        $this->authorizeManage();

        $sessions = AcademicSession::query()->orderByDesc('starts_on')->get();
        $from = $sessions->first(fn (AcademicSession $s) => ! $s->isClosed());
        $to = $from ? $sessions->first(fn (AcademicSession $s) => $s->starts_on->gt($from->starts_on)) : null;

        $this->rolloverId = null;
        $this->editing = true;
        $this->form = [
            'from_session' => (string) ($from?->id ?? ''),
            'to_session' => (string) ($to?->id ?? ''),
            'result_setup' => '',
            'compartment' => SessionRolloverStudent::PROMOTE,
            'no_result' => SessionRolloverStudent::PROMOTE,
            'copy_teachers' => false,
        ];
        $this->resetErrorBag();
    }

    public function edit(): void
    {
        $this->authorizeManage();
        $rollover = $this->rollover();

        if (! $rollover || $rollover->isDone()) {
            return;
        }

        $this->editing = true;
        $this->form = [
            'from_session' => (string) $rollover->from_session_id,
            'to_session' => (string) $rollover->to_session_id,
            'result_setup' => (string) ($rollover->result_setup_id ?? ''),
            'compartment' => $rollover->rule('compartment', SessionRolloverStudent::PROMOTE),
            'no_result' => $rollover->rule('no_result', SessionRolloverStudent::PROMOTE),
            'copy_teachers' => (bool) ($rollover->rules['copy_teachers'] ?? false),
        ];
        $this->resetErrorBag();
    }

    public function cancelEditing(): void
    {
        $this->editing = false;
        $this->resetErrorBag();
    }

    public function save(RolloverService $rollovers): void
    {
        $this->authorizeManage();

        $saved = $this->attempt(fn () => $rollovers->save($this->form, $this->rollover()));

        if ($saved) {
            $this->rolloverId = $saved->id;
            $this->editing = false;
            $this->toast(__('Saved. Make the list next, and read it before anybody moves.'));
        }
    }

    public function delete(RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $rollover = $this->confirmingDelete ? SessionRollover::find($this->confirmingDelete) : null;
        $this->confirmingDelete = null;

        if (! $rollover) {
            return;
        }

        if ($this->attempt(fn () => $rollovers->delete($rollover) ?? true)) {
            $this->rolloverId = SessionRollover::query()->recent()->value('id');
            $this->toast(__('Removed.'));
        }
    }

    // ========================================================== the list

    public function preview(RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $rollover = $this->rollover();

        if (! $rollover) {
            return;
        }

        $count = $this->attempt(fn () => $rollovers->preview($rollover));

        if ($count !== null) {
            $this->toast(trans_choice(
                '{0}Nobody is on the roll for that session.|{1}One student on the list. Nothing has moved yet.|[2,*]:count students on the list. Nothing has moved yet.',
                $count,
                ['count' => $count],
            ));
        }
    }

    // ============================================== one student at a time

    /** What happens to one student: promote, same class, passed out, left out. */
    public function setDecision(int $rowId, string $decision, RolloverService $rollovers): void
    {
        $this->decide($rowId, fn ($row) => $rollovers->override($row, $decision));
    }

    /** Promote into this class - the next one, or any other. */
    public function setClass(int $rowId, string $classId, RolloverService $rollovers): void
    {
        $this->decide($rowId, fn ($row) => $rollovers->override($row, SessionRolloverStudent::PROMOTE, (int) $classId ?: null));
    }

    public function setSection(int $rowId, string $sectionId, RolloverService $rollovers): void
    {
        $this->decide($rowId, fn ($row) => $rollovers->override($row, $row->decision, $row->to_class_id, (int) $sectionId ?: null));
    }

    /** Back to what the result decides. */
    public function resetRow(int $rowId, RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $rollover = $this->rollover();

        if ($rollover && $this->attempt(fn () => $rollovers->resetRows($rollover, [$rowId]))) {
            $this->toast(__('Back to what the result decides.'));
        }
    }

    // ====================================================== several at once

    /** Tick or untick every row the list is showing. */
    public function selectAll(bool $on): void
    {
        $this->selected = $on ? $this->visibleRows()->filter(fn ($r) => ! $r->isDone())->pluck('id')->all() : [];
    }

    public function updatedBulkClass(): void
    {
        $this->bulk['section'] = '';
    }

    public function applyBulk(RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $rollover = $this->rollover();

        if (! $rollover || $this->bulk['decision'] === '') {
            $this->toastError(__('Choose what happens to the ticked students.'));

            return;
        }

        $count = $this->attempt(fn () => $rollovers->overrideMany(
            $rollover,
            array_map('intval', $this->selected),
            $this->bulk['decision'],
            (int) $this->bulk['class'] ?: null,
            (int) $this->bulk['section'] ?: null,
        ));

        if ($count) {
            $this->selected = [];
            $this->toast(trans_choice('{1}1 student changed.|[2,*]:count students changed.', $count, ['count' => $count]));
        }
    }

    public function resetSelected(RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $rollover = $this->rollover();

        if (! $rollover) {
            return;
        }

        $count = $this->attempt(fn () => $rollovers->resetRows($rollover, array_map('intval', $this->selected)));

        if ($count !== null) {
            $this->selected = [];
            $this->toast(trans_choice('{0}None of them was changed by hand.|{1}1 student back to the result’s decision.|[2,*]:count students back to the result’s decision.', $count, ['count' => $count]));
        }
    }

    private function decide(int $rowId, callable $change): void
    {
        $this->authorizeManage();
        $row = $this->row($rowId);

        if ($row && ! $row->isDone()) {
            $this->attempt(fn () => $change($row));
        }
    }

    /** The rows the list shows: one class, and the decision filter. */
    private function visibleRows(): Collection
    {
        $rollover = $this->rollover();

        return $rollover
            ? $rollover->students()
                ->with(['student', 'fromClass', 'fromSection', 'toClass', 'toSection'])
                ->when($this->classFilter !== '', fn ($q) => $q->where('from_class_id', (int) $this->classFilter))
                ->when($this->decisionFilter !== '', fn ($q) => $q->where('decision', $this->decisionFilter))
                ->orderBy('from_section_id')
                ->get()
                ->sortBy(fn ($r) => [$r->fromSection?->name ?? '', $r->student?->first_name ?? ''])
                ->values()
            : collect();
    }

    // ================================================ approve, then move

    public function approve(RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $rollover = $this->rollover();

        if (! $rollover) {
            return;
        }

        if ($this->attempt(fn () => $rollovers->approve($rollover, auth()->user()) ?? true)) {
            $this->toast(__('Approved. The move can be run now.'));
        }
    }

    public function unapprove(RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $rollover = $this->rollover();

        if ($rollover && $this->attempt(fn () => $rollovers->unapprove($rollover) ?? true)) {
            $this->toast(__('Back to a draft.'));
        }
    }

    public function execute(RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $this->confirmingExecute = false;
        $rollover = $this->rollover();

        if (! $rollover) {
            return;
        }

        $counts = $this->attempt(fn () => $rollovers->execute($rollover, auth()->user()));

        if ($counts) {
            $this->toast(__(':moved students are in :session. :out passed out, :left left out.', [
                'moved' => $counts['moved'],
                'session' => $rollover->toSession?->name ?? '',
                'out' => $counts['passed_out'],
                'left' => $counts['left_out'],
            ]));
        }
    }

    // ====================================================== closing a year

    public function closeSession(RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $session = $this->confirmingClose ? AcademicSession::find($this->confirmingClose) : null;
        $this->confirmingClose = null;

        if ($session && $this->attempt(fn () => $rollovers->close($session, auth()->user()) ?? true)) {
            $this->toast(__(':name is closed. Its marks and results cannot change now.', ['name' => $session->name]));
        }
    }

    public function reopenSession(RolloverService $rollovers): void
    {
        abort_unless(Gate::allows(RolloverService::REOPEN), 403);
        $session = $this->confirmingReopen ? AcademicSession::find($this->confirmingReopen) : null;
        $this->confirmingReopen = null;

        if ($session && $this->attempt(fn () => $rollovers->reopen($session) ?? true)) {
            $this->toast(__(':name is open again.', ['name' => $session->name]));
        }
    }

    // ============================================================ internals

    private function rollover(): ?SessionRollover
    {
        return $this->rolloverId
            ? SessionRollover::with(['fromSession', 'toSession', 'resultSetup', 'approvedBy', 'executedBy'])->find($this->rolloverId)
            : null;
    }

    private function row(int $id): ?SessionRolloverStudent
    {
        return SessionRolloverStudent::with('student')
            ->where('session_rollover_id', $this->rolloverId)
            ->find($id);
    }

    private function attempt(callable $call): mixed
    {
        $this->resetErrorBag();

        try {
            return $call();
        } catch (DomainRefusal $e) {
            $e->field ? $this->addError('form.'.$e->field, $e->getMessage()) : $this->toastError($e->getMessage());

            return null;
        }
    }

    private function authorizeManage(): void
    {
        abort_unless(Gate::allows(RolloverService::ROLLOVER), 403);
    }

    #[Layout('components.layouts.app')]
    public function render(RolloverService $rollovers)
    {
        $all = $rollovers->rollovers();
        $rollover = $this->rolloverId ? $all->firstWhere('id', $this->rolloverId) : null;
        $sessions = AcademicSession::query()->with('closedBy')->orderByDesc('starts_on')->get();

        // One class at a time: every row has its own choices, and a whole
        // school of them on one page would be too heavy to use.
        $listed = $rollover ? $rollover->students()->distinct()->pluck('from_class_id') : collect();
        $listClasses = SchoolClass::query()->whereKey($listed)->ordered()->get();

        if ($rollover && ($this->classFilter === '' || ! $listClasses->contains('id', (int) $this->classFilter)) && $listClasses->isNotEmpty()) {
            $this->classFilter = (string) $listClasses->first()->id;
        }

        $rows = $this->visibleRows();
        $this->selected = array_values(array_intersect(array_map('intval', $this->selected), $rows->pluck('id')->all()));
        $choices = app(RolloverService::class)->classChoices();

        $counts = $rollover
            ? $rollover->students()->selectRaw('decision, count(*) as total')->groupBy('decision')->pluck('total', 'decision')
            : collect();

        return view('livewire.academics.rollover', [
            'rollovers' => $all,
            'rollover' => $rollover,
            'rows' => $rows,
            'counts' => $counts,
            'sessions' => $sessions,
            'setups' => $this->form['from_session'] !== ''
                ? ResultSetup::query()->where('academic_session_id', (int) $this->form['from_session'])->ordered()->get()
                : collect(),
            'classes' => SchoolClass::query()->ordered()->get(),
            'listClasses' => $listClasses,
            'classChoices' => $choices,
            'sectionsOf' => $choices->mapWithKeys(fn ($c) => [$c->id => $c->sections->sortBy('name')->pluck('name', 'id')->all()])->all(),
            'bulkSections' => (int) $this->bulk['class'] ? ($choices->firstWhere('id', (int) $this->bulk['class'])?->sections->sortBy('name')->pluck('name', 'id')->all() ?? []) : [],
            'choices' => RolloverService::CHOICES,
            'decisions' => SessionRolloverStudent::decisionLabels(),
            'canManage' => Gate::allows(RolloverService::ROLLOVER),
            'canReopen' => Gate::allows(RolloverService::REOPEN),
            'confirming' => $this->confirmingDelete ? $all->firstWhere('id', $this->confirmingDelete) : null,
        ])->title(__('Promotion'));
    }
}
