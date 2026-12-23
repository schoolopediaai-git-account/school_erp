<?php

namespace App\Models;

use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One item on a user's to-do list - written by that user, or handed to a
 * member of staff by the principal or the admin (assigned_by, staff_id). A
 * task given to staff with no login yet has no user_id until they get one.
 *
 * Always reached through a relation on the signed-in user, which is the whole
 * access rule: $user->todos() for the person who does it, and
 * $user->assignedTodos() for the person who handed it out. There is no screen
 * that lists anybody else's items, so there is no query that could.
 */
class Todo extends Model
{
    use HasFactory, SoftDeletesKeepingKeys;

    public const PENDING = 'pending';

    public const IN_PROGRESS = 'in_progress';

    public const DONE = 'done';

    public const STATUSES = [self::PENDING, self::IN_PROGRESS, self::DONE];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'due_on' => 'date',
            'completed_at' => 'datetime',
            'status_changed_at' => 'datetime',
        ];
    }

    /** The person who does it. @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The member of staff it was given to. Set on every handed-over task,
     * login or not; user_id follows it once they have one.
     *
     * @return BelongsTo<Staff, $this>
     */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** Who handed it over, or null for a task the person wrote themselves. @return BelongsTo<User, $this> */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function isAssigned(): bool
    {
        return $this->assigned_by !== null;
    }

    public function isInProgress(): bool
    {
        return $this->status === self::IN_PROGRESS && ! $this->isDone();
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::IN_PROGRESS => __('In progress'),
            self::DONE => __('Done'),
            default => __('Not started'),
        };
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('completed_at');
    }

    public function scopeDone(Builder $query): Builder
    {
        return $query->whereNotNull('completed_at');
    }

    /**
     * Dated items first, soonest first, then the ones with no date. MySQL
     * sorts NULL first on ascending, which would put "someday" above "today".
     */
    public function scopeInDueOrder(Builder $query): Builder
    {
        return $query
            ->orderByRaw('due_on is null')
            ->orderBy('due_on')
            ->orderByRaw('due_at is null')
            ->orderBy('due_at')
            ->orderBy('id');
    }

    public function isDone(): bool
    {
        return $this->completed_at !== null;
    }

    public function isOverdue(): bool
    {
        return ! $this->isDone() && $this->due_on !== null && $this->due_on->lt(Carbon::today());
    }

    /** "14:30", or null. The column comes back as "14:30:00". */
    public function time(): ?string
    {
        return $this->due_at ? substr($this->due_at, 0, 5) : null;
    }
}
