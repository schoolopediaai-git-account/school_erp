<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing somebody did (M01-21).
 *
 * Append-only, for the same reason the fee ledger is: a log that can be edited
 * afterwards proves nothing. The model refuses update and delete, and the
 * exception it throws is the ledger's, because reaching either is the same
 * kind of bug - code that went around the logger.
 *
 * Written only through ActivityLogger.
 */
class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    /** Something was made. */
    public const CREATED = 'created';

    /** A field moved. */
    public const UPDATED = 'updated';

    public const DELETED = 'deleted';

    public const RESTORED = 'restored';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'changed_fields' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (ActivityLog $row) {
            throw new LedgerIsAppendOnly("Activity log #{$row->id} cannot be changed.");
        });

        static::deleting(function (ActivityLog $row) {
            throw new LedgerIsAppendOnly("Activity log #{$row->id} cannot be deleted.");
        });
    }

    /** @return BelongsTo<User, $this> may be null - the user can be gone */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<School, $this> */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /** How many fields this row says moved. */
    public function changeCount(): int
    {
        return count($this->changed_fields ?? []);
    }

    /** Was this a money-moving action? Used to filter the fee audit (M08-15). */
    public function isFinancial(): bool
    {
        return str_starts_with($this->action, 'fee.') || str_starts_with($this->action, 'receipt.');
    }

    /** @param  Builder<ActivityLog>  $query */
    public function scopeFor(Builder $query, string $type, int $id): void
    {
        $query->where('subject_type', $type)->where('subject_id', $id);
    }
}
