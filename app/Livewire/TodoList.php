<?php

namespace App\Livewire;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Staff;
use App\Models\Todo;
use App\Models\User;
use App\Services\TaskService;
use App\Support\Access\Abilities;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * The signed-in user's to-do list, in up to three views: "My list" (what they
 * wrote for themselves), "Given to you" (what the principal or the admin handed
 * them) and, for those who may hand tasks out, "Given by you".
 *
 * Every lookup goes through a relation on the current user - todos() for what
 * they hold, assignedTodos() for what they handed out - so an id posted from
 * someone else's list is simply not found. There is no separate ownership
 * check to forget. The rules themselves live in TaskService.
 */
class TodoList extends Component
{
    use InteractsWithToasts;

    /**
     * mine | received | assigned. "received" for anybody who can be given a
     * task; "assigned" only for someone who may hand tasks out.
     */
    #[Url]
    public string $view = 'mine';

    /**
     * A narrower slice of the view, opened from a figure on top, so the
     * number and the tasks behind it are one click apart. Empty for the
     * whole view; the slices each view has are in SLICES.
     */
    #[Url]
    public string $only = '';

    /**
     * The slices each view's figures open. Your own list and "given to you"
     * hold open tasks grouped by date; "given by you" is one list of what you
     * handed out.
     */
    private const SLICES = [
        'mine' => ['overdue', 'done_today'],
        'received' => ['started', 'done_today'],
        'assigned' => ['waiting', 'started', 'done'],
    ];

    /** @var array<string, mixed> */
    public array $form = [];

    public ?int $confirmingDelete = null;

    public ?int $confirmingWithdraw = null;

    /** The task whose status is being updated, and what is being written. */
    public ?int $updating = null;

    /** @var array{status: string, note: string} */
    public array $statusForm = ['status' => Todo::PENDING, 'note' => ''];

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->view = $this->allowedView($this->view);
        $this->only = $this->allowedSlice($this->only);

        $this->resetForm();
    }

    public function resetForm(): void
    {
        // Today by default: most things written down here are for today, and
        // an undated item of your own never reaches the dashboard.
        $this->form = [
            // "0" is "myself": the picker drops an empty option, so it needs a
            // real value to come back to.
            'assign_to' => '0',
            'title' => '',
            'due_on' => Carbon::today()->toDateString(),
            'due_at' => '',
            'note' => '',
        ];
        $this->resetValidation();
    }

    public function show(string $view): void
    {
        $this->view = $this->allowedView($view);
        // A slice belongs to the view it was opened from.
        $this->only = '';
    }

    /** The views this person has, in tab order. @return list<string> */
    private function views(): array
    {
        return array_values(array_filter([
            'mine',
            $this->canReceive() ? 'received' : null,
            $this->canAssign() ? 'assigned' : null,
        ]));
    }

    private function allowedView(string $view): string
    {
        return in_array($view, $this->views(), true) ? $view : 'mine';
    }

    /** A slice this view has, or none - a stale or hand-typed one is ignored. */
    private function allowedSlice(string $only): string
    {
        return in_array($only, self::SLICES[$this->view] ?? [], true) ? $only : '';
    }

    /**
     * Narrow the open tasks, or what one person handed out, to the slice.
     *
     * @param  Collection<int, Todo>  $tasks
     * @return Collection<int, Todo>
     */
    private function slice(Collection $tasks, string $only): Collection
    {
        return match ($only) {
            'overdue' => $tasks->filter(fn (Todo $t) => $t->isOverdue()),
            'started' => $tasks->filter(fn (Todo $t) => $t->isInProgress()),
            'waiting' => $tasks->filter(fn (Todo $t) => ! $t->isDone() && ! $t->isInProgress()),
            'done' => $tasks->filter(fn (Todo $t) => $t->isDone()),
            // Only the finished ones are asked for: nothing still open.
            'done_today' => $tasks->take(0),
            default => $tasks,
        };
    }

    #[Can('todo.use:add')]
    public function add(TaskService $tasks): void
    {
        $this->validate([
            'form.assign_to' => ['nullable', 'integer'],
            'form.title' => ['required', 'string', 'max:160'],
            'form.due_on' => ['nullable', 'date', 'required_with:form.due_at'],
            'form.due_at' => ['nullable', 'date_format:H:i'],
            'form.note' => ['nullable', 'string', 'max:120'],
        ], [
            'form.due_on.required_with' => __('A time needs a date to go with it.'),
        ], [
            'form.assign_to' => __('person'),
            'form.title' => __('task'),
            'form.due_on' => 'date',
            'form.due_at' => __('time'),
        ]);

        $data = [
            'title' => trim($this->form['title']),
            'due_on' => $this->form['due_on'] ?: null,
            'due_at' => $this->form['due_at'] ?: null,
            'note' => trim((string) $this->form['note']) ?: null,
        ];

        $assignTo = (int) ($this->form['assign_to'] ?: 0);

        if ($assignTo === 0) {
            $todo = $this->todos()->create($data + ['status' => Todo::PENDING]);
            $this->resetForm();
            $this->toast(__('Added “:title”.', ['title' => $todo->title]));

            return;
        }

        try {
            $todo = $tasks->assign(auth()->user(), $assignTo, $data);
        } catch (RuntimeException $e) {
            $this->addError('form.assign_to', $e->getMessage());

            return;
        }

        $this->resetForm();
        $this->view = 'assigned';
        $this->only = '';
        $this->toast($todo->user_id
            ? __('Gave “:title” to :name. They have been told.', ['title' => $todo->title, 'name' => $tasks->holderOf($todo)])
            : __('Gave “:title” to :name. They have no login yet, so it waits on their list until they do.', ['title' => $todo->title, 'name' => $tasks->holderOf($todo)]));
    }

    /** Tick it off, or put it back on the list. */
    #[Can('todo.use:edit')]
    public function toggle(int $id, TaskService $tasks): void
    {
        $todo = $tasks->toggle($this->todos()->findOrFail($id));

        $todo->isDone()
            ? $this->toast(__('Marked “:title” done.', ['title' => $todo->title]))
            : $this->toastInfo(__('“:title” is back on your list.', ['title' => $todo->title]));
    }

    public function editStatus(int $id): void
    {
        $todo = $this->todos()->findOrFail($id);

        $this->updating = $todo->id;
        $this->statusForm = ['status' => $todo->status, 'note' => (string) $todo->status_note];
        $this->resetValidation();
    }

    #[Can('todo.use:edit')]
    public function saveStatus(TaskService $tasks): void
    {
        $this->validate([
            'statusForm.status' => ['required', 'in:'.implode(',', Todo::STATUSES)],
            'statusForm.note' => ['nullable', 'string', 'max:255'],
        ], [], ['statusForm.status' => 'status', 'statusForm.note' => 'note']);

        $todo = $tasks->setStatus(
            $this->todos()->findOrFail($this->updating),
            $this->statusForm['status'],
            $this->statusForm['note'],
        );

        $this->updating = null;
        $this->toast($todo->isAssigned()
            ? __('“:title” is now :status. :name has been told.', [
                'title' => $todo->title,
                'status' => mb_strtolower(Todo::statusLabel($todo->status)),
                'name' => $tasks->nameOf($todo->assigner),
            ])
            : __('“:title” is now :status.', ['title' => $todo->title, 'status' => mb_strtolower(Todo::statusLabel($todo->status))]));
    }

    #[Can('todo.use:delete')]
    public function delete(TaskService $tasks): void
    {
        $todo = $this->todos()->findOrFail($this->confirmingDelete);
        $this->confirmingDelete = null;

        try {
            $tasks->deleteOwn($todo);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__('Removed “:title”.', ['title' => $todo->title]));
    }

    /** Take back a task this person handed out. */
    #[Can('todo.use:delete')]
    public function withdraw(TaskService $tasks): void
    {
        $todo = auth()->user()->assignedTodos()->with('staff', 'user.staff')->findOrFail($this->confirmingWithdraw);
        $todo->delete();

        $this->confirmingWithdraw = null;
        $this->toast(__('Took back “:title” from :name.', ['title' => $todo->title, 'name' => $tasks->holderOf($todo)]));
    }

    /** @return HasMany<Todo, User> */
    private function todos(): HasMany
    {
        return auth()->user()->todos();
    }

    private function canAssign(): bool
    {
        return Abilities::allows(auth()->user(), 'todo.assign');
    }

    /**
     * Whether a "Given to you" tab makes sense: this person can be handed a
     * task, or already holds one (a role that changed since, for instance).
     */
    private function canReceive(): bool
    {
        $user = auth()->user();

        return ($user->role && ! $user->role->isSuperAdmin() && Abilities::allows($user, TaskService::RECEIVE))
            || $this->todos()->whereNotNull('assigned_by')->exists();
    }

    /**
     * Open items bucketed the way a person reads a list: what is late, what is
     * today, what is coming, and what has no date.
     *
     * @param  Collection<int, Todo>  $own
     * @return array<string, array{label: string, items: Collection<int, Todo>}>
     */
    private function group(Collection $own): array
    {
        $today = Carbon::today();

        $groups = [
            'overdue' => ['label' => __('Overdue'), 'items' => $own->filter(fn (Todo $t) => $t->isOverdue())],
            'today' => ['label' => __('Today'), 'items' => $own->filter(fn (Todo $t) => $t->due_on?->isSameDay($today))],
            'upcoming' => ['label' => __('Coming up'), 'items' => $own->filter(fn (Todo $t) => $t->due_on?->gt($today))],
            'someday' => ['label' => __('No date'), 'items' => $own->filter(fn (Todo $t) => $t->due_on === null)],
        ];

        return array_filter($groups, fn (array $group) => $group['items']->isNotEmpty());
    }

    #[Layout('components.layouts.app')]
    public function render(TaskService $tasks)
    {
        $user = auth()->user();
        $canAssign = $this->canAssign();
        $open = $this->todos()->open()->with('assigner.staff')->inDueOrder()->get();
        [$received, $own] = $open->partition(fn (Todo $t) => $t->isAssigned());
        $showing = $this->view === 'received' ? $received : $own;
        $only = $this->allowedSlice($this->only);

        // The last few finished in this view, newest first - enough to undo a
        // slip, not an archive. "Done today" opens all of today's, however
        // many; a slice of open tasks shows none.
        $done = in_array($only, ['overdue', 'started'], true)
            ? collect()
            : $this->todos()->done()->with('assigner.staff')
                ->when($this->view === 'received', fn ($q) => $q->whereNotNull('assigned_by'), fn ($q) => $q->whereNull('assigned_by'))
                ->when($only === 'done_today', fn ($q) => $q->where('completed_at', '>=', Carbon::today()), fn ($q) => $q->limit(15))
                ->latest('completed_at')->get();

        // What this person handed out: still open first, then the recently
        // finished, so "is it done yet" is answered without scrolling.
        $given = $canAssign
            ? $user->assignedTodos()->with('staff', 'user.staff')
                ->orderByRaw('completed_at is not null')
                ->orderByDesc('completed_at')
                ->inDueOrder()
                ->limit(50)
                ->get()
            : collect();

        return view('livewire.todo-list', [
            'tasks' => $tasks,
            'canAssign' => $canAssign,
            'views' => $this->views(),
            'assignees' => $canAssign
                ? $tasks->assignees($user)->mapWithKeys(fn (Staff $s) => [$s->id => $tasks->label($s)])->all()
                : [],
            // The figures count the whole view; only the lists narrow.
            'only' => $only,
            'onlyLabel' => match ($only) {
                'overdue' => __('Only the overdue tasks'),
                'started' => __('Only the tasks in progress'),
                'waiting' => __('Only the tasks not started yet'),
                'done' => __('Only the finished tasks'),
                'done_today' => __('Only what was done today'),
                default => null,
            },
            'groups' => $this->group($this->slice($showing, $only)),
            'givenShown' => $this->slice($given, $only),
            'openCount' => $showing->count(),
            'mineOpen' => $own->count(),
            'receivedOpen' => $received->count(),
            'receivedStarted' => $received->filter(fn (Todo $t) => $t->isInProgress())->count(),
            'overdueCount' => $showing->filter(fn (Todo $t) => $t->isOverdue())->count(),
            'done' => $done,
            'doneToday' => $this->todos()->done()
                ->when($this->view === 'received', fn ($q) => $q->whereNotNull('assigned_by'), fn ($q) => $q->whereNull('assigned_by'))
                ->where('completed_at', '>=', Carbon::today())->count(),
            'given' => $given,
            'givenOpen' => $given->reject(fn (Todo $t) => $t->isDone())->count(),
            'givenStarted' => $given->filter(fn (Todo $t) => $t->isInProgress())->count(),
            'givenDone' => $given->filter(fn (Todo $t) => $t->isDone())->count(),
            'confirmDelete' => $this->confirmingDelete ? $this->todos()->find($this->confirmingDelete) : null,
            'confirmWithdraw' => $this->confirmingWithdraw ? $user->assignedTodos()->with('staff', 'user.staff')->find($this->confirmingWithdraw) : null,
            'updatingTodo' => $this->updating ? $this->todos()->with('assigner.staff')->find($this->updating) : null,
            'statusOptions' => collect(Todo::STATUSES)->mapWithKeys(fn (string $s) => [$s => Todo::statusLabel($s)])->all(),
        ]);
    }
}
