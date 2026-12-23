<?php

namespace App\Livewire\Academics;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\ResultSetup;
use App\Models\SchoolClass;
use App\Models\SessionRollover;
use App\Models\SessionRolloverStudent;
use App\Services\RolloverService;
use App\Support\Academics\ClassSectionOptions;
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
        abort_unless(Gate::allows(RolloverService::ROLLOVER.':add'), 403);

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
        abort_unless(Gate::allows(RolloverService::ROLLOVER.':edit'), 403);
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
        if ($this->denies($this->rolloverId ? 'sessions.rollover:edit' : 'sessions.rollover:add')) {
            return;
        }

        $this->authorizeManage();

        $saved = $this->attempt(fn () => $rollovers->save($this->form, $this->rollover()));

        if ($saved) {
            $this->rolloverId = $saved->id;
            $this->editing = false;
            $this->toast(__('Saved. Make the list next, and read it before anybody moves.'));
        }
    }

    #[Can('sessions.rollover:delete')]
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

    #[Can('sessions.rollover:edit')]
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
    #[Can('sessions.rollover:edit')]
    public function setDecision(int $rowId, string $decision, RolloverService $rollovers): void
    {
        $this->decide($rowId, fn ($row) => $rollovers->override($row, $decision));
    }

    /** Promote into this class - the next one, or any other. */
    #[Can('sessions.rollover:edit')]
    public function setClass(int $rowId, string $classId, RolloverService $rollovers): void
    {
        $this->decide($rowId, fn ($row) => $rollovers->override($row, SessionRolloverStudent::PROMOTE, (int) $classId ?: null));
    }

    #[Can('sessions.rollover:edit')]
    public function setSection(int $rowId, string $sectionId, RolloverService $rollovers): void
    {
        $this->decide($rowId, fn ($row) => $rollovers->override($row, $row->decision, $row->to_class_id, (int) $sectionId ?: null));
    }

    /** Back to what the result decides. */
    #[Can('sessions.rollover:edit')]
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

    /** A new class (or a new decision, which changes the class) starts with no section chosen. */
    public function updatedBulk(mixed $value, ?string $key = null): void
    {
        if (in_array($key, ['class', 'decision'], true)) {
            $this->bulk['section'] = '';
        }
    }

    #[Can('sessions.rollover:edit')]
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

    #[Can('sessions.rollover:edit')]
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

    #[Can('sessions.rollover:edit')]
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

    #[Can('sessions.rollover:edit')]
    public function unapprove(RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $rollover = $this->rollover();

        if ($rollover && $this->attempt(fn () => $rollovers->unapprove($rollover) ?? true)) {
            $this->toast(__('Back to a draft.'));
        }
    }

    #[Can('sessions.rollover:edit')]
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

    #[Can('sessions.rollover:edit')]
    public function closeSession(RolloverService $rollovers): void
    {
        $this->authorizeManage();
        $session = $this->confirmingClose ? AcademicSession::find($this->confirmingClose) : null;
        $this->confirmingClose = null;

        if ($session && $this->attempt(fn () => $rollovers->close($session, auth()->user()) ?? true)) {
            $this->toast(__(':name is closed. Its marks and results cannot change now.', ['name' => $session->name]));
        }
    }

    #[Can('sessions.rollover:edit')]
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
        // Sections of the year the students move into.
        $choices = app(RolloverService::class)->classChoices($rollover?->to_session_id);
        $sectionsOf = $choices->mapWithKeys(fn ($c) => [$c->id => $c->sections->where('pivot.is_active', true)->pluck('name', 'id')->all()])->all();
        $options = app(ClassSectionOptions::class);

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
            'listClasses' => $listClasses,
            // The classes a student can move into (the running ones), and
            // the sections each runs now.
            'classChoices' => array_intersect_key($options->classes(), $choices->keyBy('id')->all()),
            'sectionsOf' => $sectionsOf,
            'bulkSections' => $sectionsOf[(int) $this->bulk['class']] ?? [],
            'choices' => array_map(fn (string $label) => __($label), RolloverService::CHOICES),
            'decisions' => SessionRolloverStudent::decisionLabels(),
            // The page's own actions (Settings -> Permissions): View alone
            // reads the moves; Add starts one, Edit works the list and
            // closes a year, Delete removes a draft.
            'canAdd' => Gate::allows(RolloverService::ROLLOVER.':add'),
            'canManage' => Gate::allows(RolloverService::ROLLOVER.':edit'),
            'canDelete' => Gate::allows(RolloverService::ROLLOVER.':delete'),
            'canReopen' => Gate::allows(RolloverService::REOPEN),
            'confirming' => $this->confirmingDelete ? $all->firstWhere('id', $this->confirmingDelete) : null,
            'guideId' => $this->guideId($rollover),
            'guide' => $this->guideSteps($rollover),
            'dialogGuides' => $this->dialogGuides(),
        ])->title(__('Promotion'));
    }

    /**
     * Which walk-through the page is on: the rules being written, a move
     * being worked through, or nothing set up yet. A different key for each,
     * so each one shows once by itself.
     */
    private function guideId(?SessionRollover $rollover): string
    {
        return match (true) {
            $this->editing => 'promotion-rules',
            $rollover !== null => 'promotion',
            default => 'promotion-start',
        };
    }

    /**
     * The "Show me how" walk-through for the state the page is in, in the
     * order the work is done, with every button on it. Each balloon names a
     * real thing on the page (`data-guide`); one that is not on screen -
     * "Approve the list" before the list is made - is skipped. Somebody who
     * may only look is walked through reading the move, not through buttons
     * their role does not have.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(?SessionRollover $rollover): array
    {
        $canAdd = Gate::allows(RolloverService::ROLLOVER.':add');
        $canManage = Gate::allows(RolloverService::ROLLOVER.':edit');
        $canDelete = Gate::allows(RolloverService::ROLLOVER.':delete');

        $intro = [
            'title' => __('Move students up'),
            'body' => __('At the end of the year, this page moves every student into their next class. Nothing moves until the list is approved.'),
        ];

        if ($this->editing) {
            return [
                [
                    'target' => '[data-guide="years"]',
                    'title' => __('Check the years'),
                    'body' => __('The year that is ending and the year students move into are filled in for you. Check that both are right.'),
                ],
                [
                    'target' => '[data-guide="result"]',
                    'title' => __('Which result decides'),
                    'body' => __('Pick the result that decides who passes. Leave it empty if everybody moves up.'),
                ],
                [
                    'target' => '[data-guide="result-rules"]',
                    'title' => __('Compartment and no result'),
                    'body' => __('Choose what happens to a student with a compartment, and to one with no result: Promote, Keep in the same class, or Leave out of the rollover.'),
                ],
                [
                    'target' => '[data-guide="copy-teachers"]',
                    'title' => __('Copy the teachers'),
                    'body' => __('Tick this to start the new year with this year’s class and subject teachers.'),
                ],
                [
                    'target' => '[data-guide="cancel-rules"]',
                    'title' => __('Cancel'),
                    'body' => __('Press Cancel to close this box without saving anything.'),
                ],
                [
                    'target' => '[data-guide="save-rules"]',
                    'title' => __('Save'),
                    'body' => __('Press Save. Then you make the list of students.'),
                ],
            ];
        }

        $sessions = $canManage
            ? [
                'target' => '[data-guide="sessions"]',
                'title' => __('Close the year'),
                'body' => Gate::allows(RolloverService::REOPEN)
                    ? __('When everybody has moved, press Close the year beside the old year. A closed year cannot be changed; Reopen opens it again for a correction.')
                    : __('When everybody has moved, close the old year here. A closed year cannot be changed.'),
            ]
            : [
                'target' => '[data-guide="sessions"]',
                'title' => __('The school years'),
                'body' => __('Every school year is listed here. A closed year cannot be changed.'),
            ];

        $moves = [
            'target' => '[data-guide="moves"]',
            'title' => __('Which move'),
            'body' => __('Each button is one move from one year to the next. Press one to open it.'),
        ];

        if ($rollover === null) {
            return [
                $intro,
                ...($canAdd ? [[
                    'target' => '[data-guide="new-move"]',
                    'title' => __('Start a move'),
                    'body' => __('Press Set one up to choose the year that is ending and the year students move into.'),
                ]] : []),
                $sessions,
            ];
        }

        if (! $canManage) {
            return [
                $intro,
                $moves,
                [
                    'target' => '[data-guide="move"]',
                    'title' => __('The years'),
                    'body' => __('This box shows the year that is ending, the year students move into, and how far the move has got.'),
                ],
                [
                    'target' => '[data-guide="list"]',
                    'title' => __('Read the list'),
                    'body' => __('Pick a class to see what happens to each student next year. Tap a count at the top to see only those students.'),
                ],
                $sessions,
            ];
        }

        return [
            $intro,
            ...($canAdd ? [[
                'target' => '[data-guide="new-move"]',
                'title' => __('A new move'),
                'body' => __('Press New move to set up another move, from one year to the next.'),
            ]] : []),
            $moves,
            [
                'target' => '[data-guide="move"]',
                'title' => __('Check the years'),
                'body' => $canDelete
                    ? __('This box shows the year that is ending and the year students move into. Its menu has Edit the rules, and Remove to throw this move away.')
                    : __('This box shows the year that is ending and the year students move into. If it is wrong, open its menu and press Edit the rules.'),
            ],
            [
                'target' => '[data-guide="make-list"]',
                'title' => __('Make the list'),
                'body' => __('Press Make the list. Each student is given their next class, using the result. Press it again after the rules change.'),
            ],
            [
                'target' => '[data-guide="list"]',
                'title' => __('Check each student'),
                'body' => __('Pick a class and read its rows. If something is wrong, change What happens, Class next year or Section. It saves at once; undo puts a row back.'),
            ],
            [
                'target' => '[data-guide="tick-all"]',
                'title' => __('Many at once'),
                'body' => __('Tick students to give them all the same choice. A bar opens: pick What happens and press Apply to the ticked.'),
            ],
            [
                'target' => '[data-guide="approve"]',
                'title' => __('Approve the list'),
                'body' => __('When the list is right, press Approve the list. Nobody has moved yet.'),
            ],
            [
                'target' => '[data-guide="move-all"]',
                'title' => __('Move everybody'),
                'body' => __('Press Move everybody to give each student their class in the new year. Back to a draft lets you change the list first.'),
            ],
            $sessions,
        ];
    }

    /**
     * The walk-throughs inside the four questions this page asks, each with
     * its own "Show me how". A question somebody's role never sees gets none.
     * The buttons belong to x-confirm, so they are found from the page's own
     * marker just above them.
     *
     * @return array{execute: list<array{target?: string, title: string, body: string}>, delete: list<array{target?: string, title: string, body: string}>, close: list<array{target?: string, title: string, body: string}>, reopen: list<array{target?: string, title: string, body: string}>}
     */
    private function dialogGuides(): array
    {
        $canManage = Gate::allows(RolloverService::ROLLOVER.':edit');

        $dialog = fn (string $marker, string $title, string $body, string $confirm) => [
            ['title' => $title, 'body' => $body],
            ['target' => '[data-guide="'.$marker.'"] + div > button:last-child', 'title' => __('Yes'), 'body' => $confirm],
            ['target' => '[data-guide="'.$marker.'"] + div > button:first-child', 'title' => __('Cancel'), 'body' => __('Press Cancel to close this box. Nothing changes.')],
        ];

        return [
            'execute' => $canManage ? $dialog(
                'execute-dialog',
                __('Move everybody?'),
                __('This box asks before every student on the list goes into their class for the new year.'),
                __('Press Move them to move every student now. Marks and results stay with the old year. This cannot be undone here.'),
            ) : [],
            'delete' => Gate::allows(RolloverService::ROLLOVER.':delete') ? $dialog(
                'delete-dialog',
                __('Remove this move?'),
                __('This box asks before the move and its list are thrown away.'),
                __('Press Remove to delete the move and its list. Students who already moved stay where they are.'),
            ) : [],
            'close' => $canManage ? $dialog(
                'close-dialog',
                __('Close the year?'),
                __('This box asks before the year is closed.'),
                __('Press Close the year. Its marks, results and exams can no longer be changed.'),
            ) : [],
            'reopen' => $canManage && Gate::allows(RolloverService::REOPEN) ? $dialog(
                'reopen-dialog',
                __('Reopen the year?'),
                __('This box asks before a closed year is opened again.'),
                __('Press Reopen so marks and results of that year can be changed again.'),
            ) : [],
        ];
    }
}
