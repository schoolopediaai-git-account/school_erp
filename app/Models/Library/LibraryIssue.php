<?php

namespace App\Models\Library;

use App\Models\AcademicSession;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A copy lent to a member (LIBRARY_PLAN.md §7). Open while it is neither
 * returned nor cancelled. Written only through LibraryCirculationService,
 * which logs every step in library_issue_events.
 *
 * It is not scoped by session (BelongsToSession): a book lent in March and
 * returned in May crosses the year, and the librarian's list must still show
 * it. `academic_session_id` records the year it went out, for the reports.
 *
 * @property int $id
 * @property int $school_id
 * @property int $library_id
 * @property int $academic_session_id
 * @property int $library_copy_id
 * @property int $library_member_id
 * @property Carbon $issued_at
 * @property Carbon $due_on
 * @property Carbon|null $returned_at
 * @property int $renew_count
 * @property int|null $issued_by
 * @property int|null $returned_by
 * @property string|null $return_condition
 * @property string|null $return_note
 * @property string|null $override_reason
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property int|null $open_copy_id
 */
class LibraryIssue extends Model
{
    use BelongsToSchool;

    public const CONDITION_OK = 'ok';

    public const CONDITION_DAMAGED = 'damaged';

    public const CONDITION_LOST = 'lost';

    public const CONDITIONS = [self::CONDITION_OK, self::CONDITION_DAMAGED, self::CONDITION_LOST];

    protected $guarded = ['open_copy_id'];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'due_on' => 'date',
            'returned_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'renew_count' => 'integer',
        ];
    }

    public function isOpen(): bool
    {
        return $this->returned_at === null && $this->cancelled_at === null;
    }

    /** Whole days past the due date today; 0 when not late or already back. */
    public function daysLate(?Carbon $on = null): int
    {
        if (! $this->isOpen()) {
            return 0;
        }

        $on = ($on ?? today())->copy()->startOfDay();

        return $on->greaterThan($this->due_on) ? (int) $this->due_on->diffInDays($on) : 0;
    }

    /** @param  Builder<LibraryIssue>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('returned_at'))->whereNull($query->qualifyColumn('cancelled_at'));
    }

    /** @param  Builder<LibraryIssue>  $query open and past the due date */
    public function scopeOverdue(Builder $query, ?Carbon $on = null): void
    {
        $query->whereNull($query->qualifyColumn('returned_at'))
            ->whereNull($query->qualifyColumn('cancelled_at'))
            ->where($query->qualifyColumn('due_on'), '<', ($on ?? today())->toDateString());
    }

    /** @return BelongsTo<Library, $this> */
    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /** @return BelongsTo<LibraryCopy, $this> */
    public function copy(): BelongsTo
    {
        // A removed copy still names the book it was.
        return $this->belongsTo(LibraryCopy::class, 'library_copy_id')->withTrashed();
    }

    /** @return BelongsTo<LibraryMember, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'library_member_id');
    }

    /** @return BelongsTo<User, $this> */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    /** @return HasMany<LibraryIssueEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(LibraryIssueEvent::class)->orderBy('created_at')->orderBy('id');
    }
}
