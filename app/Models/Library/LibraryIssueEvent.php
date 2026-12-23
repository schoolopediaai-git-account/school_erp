<?php

namespace App\Models\Library;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One step of an issue - issued, renewed, returned, lost, damaged,
 * cancelled, fine waived - and who took it. Written once, never changed or
 * removed: the history of a book has to survive a mistake being corrected.
 *
 * @property int $id
 * @property int $school_id
 * @property int $library_issue_id
 * @property string $action
 * @property int|null $user_id
 * @property string|null $note
 * @property Carbon $created_at
 */
class LibraryIssueEvent extends Model
{
    use BelongsToSchool;

    public const ACTION_ISSUED = 'issued';

    public const ACTION_RENEWED = 'renewed';

    public const ACTION_RETURNED = 'returned';

    public const ACTION_LOST = 'lost';

    public const ACTION_DAMAGED = 'damaged';

    public const ACTION_CANCELLED = 'cancelled';

    public const ACTION_FINE_WAIVED = 'fine_waived';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (LibraryIssueEvent $event) {
            throw new LedgerIsAppendOnly("A library history entry cannot be changed (event #{$event->id}).");
        });

        static::deleting(function (LibraryIssueEvent $event) {
            throw new LedgerIsAppendOnly("A library history entry is never deleted (event #{$event->id}).");
        });
    }

    /** @return BelongsTo<LibraryIssue, $this> */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(LibraryIssue::class, 'library_issue_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
