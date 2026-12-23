<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Staff;
use App\Models\Todo;
use App\Models\User;
use App\Notifications\TaskAssigned;
use App\Notifications\TaskStatusChanged;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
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
     * Who can be handed a task: the "Can be given tasks" tick (owner,
     * 2026-12-11). Every staff role starts with it but admin and principal
     * (Abilities::defaults); until then those three roles were left out by
     * name. Super admin is never given tasks.
     */
    public const RECEIVE = 'todo.receive';

    /** Staff statuses that are still on the roll, the same pair attendance uses. */
    private const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    /**
     * Who a task can be given to: everybody on the staff roll, read from the
     * staff directory - not only the ones who happen to have a login yet.
     * Only those who can be given tasks (mayReceive), never the person
     * handing it out.
     *
     * @return Collection<int, Staff>
     */
    public function assignees(User $assigner): Collection
    {
        return Staff::query()
            ->whereIn('status', self::ON_ROLL)
            ->with(['role', 'user.role'])
            ->get()
            ->reject(fn (Staff $staff) => $staff->user_id !== null && $staff->user_id === $assigner->id)
            ->filter(fn (Staff $staff) => $this->mayReceive($staff))
            ->sortBy(fn (Staff $staff) => mb_strtolower($staff->fullName()))
            ->values();
    }

    /**
     * The login's own ticks (its role and Login access); somebody with no
     * login yet follows the role on their staff record.
     */
    public function mayReceive(Staff $staff): bool
    {
        if ($staff->user !== null) {
            $role = $staff->user->role;

            return $role !== null && ! $role->isSuperAdmin() && Abilities::allows($staff->user, self::RECEIVE);
        }

        $role = $staff->role;

        return $role === null
            || (! $role->isSuperAdmin() && in_array(self::RECEIVE, app(RoleAbilities::class)->forRole($role), true));
    }

    /** "Anita Sharma · PGT · Maths" - what a picker shows. */
    public function label(Staff $staff): string
    {
        $post = $staff->lookupLabel('designation_code') ?: $staff->role?->name;
        $label = $post ? $staff->fullName().' · '.$post : $staff->fullName();

        return $staff->user_id ? $label : $label.' · '.__('no login yet');
    }

    public function nameOf(?User $user): string
    {
        if (! $user) {
            return __('Somebody');
        }

        return $user->staff?->fullName() ?: $user->name;
    }

    /** Who holds a task: the staff record it was given to, else the login. */
    public function holderOf(Todo $todo): string
    {
        return $todo->staff?->fullName() ?: $this->nameOf($todo->user);
    }

    /**
     * @param  array{title: string, due_on?: ?string, due_at?: ?string, note?: ?string}  $data
     */
    public function assign(User $assigner, int $staffId, array $data): Todo
    {
        if (! Abilities::allows($assigner, 'todo.assign')) {
            throw new DomainRefusal(__('You cannot hand tasks to other people.'));
        }

        $staff = $this->assignees($assigner)->firstWhere('id', $staffId);

        if (! $staff) {
            throw new DomainRefusal(__('Tasks can be given only to staff on the roll who are allowed to be given tasks.'), 'form.assign_to');
        }

        $todo = DB::transaction(fn () => Todo::create([
            'staff_id' => $staff->id,
            'user_id' => $staff->user_id,
            'assigned_by' => $assigner->id,
            'title' => $data['title'],
            'due_on' => $data['due_on'] ?? null,
            'due_at' => $data['due_at'] ?? null,
            'note' => $data['note'] ?? null,
            'status' => Todo::PENDING,
        ]));

        // Somebody with no login yet is told nothing now; the task is on
        // their list the day they get one.
        $staff->user?->notify(new TaskAssigned($todo, $this->nameOf($assigner)));

        return $todo->setRelation('staff', $staff);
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
            $todo->assigner?->notify(new TaskStatusChanged($todo, $this->holderOf($todo)));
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
