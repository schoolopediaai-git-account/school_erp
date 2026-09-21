<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Todo;
use App\Models\User;
use App\Notifications\TaskAssigned;
use App\Notifications\TaskStatusChanged;
use App\Support\Access\Abilities;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Handing tasks to staff, and moving a task through its status.
 *
 * The screen and a future API both come through here (ADR-002), so "who may
 * be given a task" and "who hears about a change" are answered once.
 *
 * A task is always a row on the assignee's own list. Whoever handed it over
 * can follow it and withdraw it; whoever holds it can start it, finish it and
 * say something about it, but not delete it - it was not theirs to drop.
 */
class TaskService
{
    /**
     * The accounts that hand tasks out rather than receive them. Admin is a
     * staff-scoped role like any other, so scope alone cannot say this.
     */
    public const NOT_ASSIGNABLE = ['super_admin', 'admin', 'principal'];

    /**
     * Who a task can be given to: staff with a login, never the admin or
     * principal accounts, never the person handing it out.
     *
     * @return Collection<int, User>
     */
    public function assignees(User $assigner): Collection
    {
        return User::query()
            ->whereKeyNot($assigner->id)
            ->whereHas('role', fn ($q) => $q->where('scope', 'staff')->whereNotIn('code', self::NOT_ASSIGNABLE))
            ->with(['role', 'staff'])
            ->get()
            ->sortBy(fn (User $user) => mb_strtolower($this->nameOf($user)))
            ->values();
    }

    /** "Anita Sharma · Teacher" - what a picker shows. */
    public function label(User $user): string
    {
        $post = $user->staff?->postLabel() ?: $user->role?->name;

        return $post ? $this->nameOf($user).' · '.$post : $this->nameOf($user);
    }

    public function nameOf(?User $user): string
    {
        if (! $user) {
            return __('Somebody');
        }

        return $user->staff?->fullName() ?: $user->name;
    }

    /**
     * @param  array{title: string, due_on?: ?string, due_at?: ?string, note?: ?string}  $data
     */
    public function assign(User $assigner, int $assigneeId, array $data): Todo
    {
        if (! Abilities::allows($assigner, 'todo.assign')) {
            throw new DomainRefusal(__('You cannot hand tasks to other people.'));
        }

        $assignee = $this->assignees($assigner)->firstWhere('id', $assigneeId);

        if (! $assignee) {
            throw new DomainRefusal(__('Tasks can be given to teachers and other staff, not to admin accounts.'), 'form.assign_to');
        }

        $todo = DB::transaction(fn () => $assignee->todos()->create([
            'assigned_by' => $assigner->id,
            'title' => $data['title'],
            'due_on' => $data['due_on'] ?? null,
            'due_at' => $data['due_at'] ?? null,
            'note' => $data['note'] ?? null,
            'status' => Todo::PENDING,
        ]));

        $assignee->notify(new TaskAssigned($todo, $this->nameOf($assigner)));

        return $todo;
    }

    /**
     * Move a task to a status. Only the person who holds it calls this - the
     * caller found the row through $user->todos().
     */
    public function setStatus(Todo $todo, string $status, ?string $note = null): Todo
    {
        if (! in_array($status, Todo::STATUSES, true)) {
            throw new DomainRefusal(__('That is not a status a task can have.'));
        }

        $note = trim((string) $note) ?: null;
        $changed = $status !== $todo->status;

        $todo->update([
            'status' => $status,
            'completed_at' => $status === Todo::DONE ? ($todo->completed_at ?? now()) : null,
            // A note belongs to the status it was written with.
            'status_note' => $changed ? $note : ($note ?? $todo->status_note),
            'status_changed_at' => $changed ? now() : $todo->status_changed_at,
        ]);

        if ($todo->isAssigned() && ($changed || $note !== null)) {
            $todo->assigner?->notify(new TaskStatusChanged($todo, $this->nameOf($todo->user)));
        }

        return $todo;
    }

    /** Tick a task off, or put it back to not started. */
    public function toggle(Todo $todo): Todo
    {
        return $this->setStatus($todo, $todo->isDone() ? Todo::PENDING : Todo::DONE);
    }

    /** The person who holds a task may remove it only if they wrote it. */
    public function deleteOwn(Todo $todo): void
    {
        if ($todo->isAssigned()) {
            throw new DomainRefusal(__('This task was given to you, so only the person who gave it can remove it. Mark it done instead.'));
        }

        $todo->delete();
    }
}
