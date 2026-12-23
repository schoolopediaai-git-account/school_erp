<?php

namespace App\Models\FrontDesk;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of a complaint's history: a note, a status change, or "given to".
 * Insert only - the history is what happened, so a wrong note is answered
 * by a new one. Changing or deleting a row throws.
 */
class ComplaintUpdate extends Model
{
    use BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (ComplaintUpdate $update) {
            throw new LogicException("A complaint update cannot be changed (#{$update->id}). Write a new one instead.");
        });

        static::deleting(function (ComplaintUpdate $update) {
            throw new LogicException("A complaint update cannot be deleted (#{$update->id}). Write a new one instead.");
        });
    }

    public function changedStatus(): bool
    {
        return $this->status_from !== null && $this->status_from !== $this->status_to;
    }

    /** @return BelongsTo<Complaint, $this> */
    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'assigned_staff_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
