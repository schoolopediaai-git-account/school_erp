<?php

namespace App\Models\Library;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A borrower of one library: a student or a member of staff
 * (LIBRARY_PLAN.md §6). The member ID shown everywhere is the admission
 * number or the employee code - memberId().
 *
 * A student of an auto-membership library is a member before this row
 * exists; LibraryMembershipService::memberFor() makes it when an issue or a
 * block needs it.
 *
 * @property int $id
 * @property int $school_id
 * @property int $library_id
 * @property string $member_type
 * @property int|null $student_id
 * @property int|null $staff_id
 * @property string $status
 * @property string|null $block_reason
 * @property Carbon|null $blocked_at
 * @property int|null $blocked_by
 * @property Carbon|null $joined_on
 */
class LibraryMember extends Model
{
    use BelongsToSchool;

    public const TYPE_STUDENT = 'student';

    public const TYPE_STAFF = 'staff';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_BLOCKED = 'blocked';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'blocked_at' => 'datetime',
            'joined_on' => 'date',
        ];
    }

    public function isStudent(): bool
    {
        return $this->member_type === self::TYPE_STUDENT;
    }

    public function isBlocked(): bool
    {
        return $this->status === self::STATUS_BLOCKED;
    }

    /** The person's name. */
    public function name(): string
    {
        return $this->isStudent() ? (string) $this->student?->fullName() : (string) $this->staff?->fullName();
    }

    /** Admission number or employee code - the member ID (plan §6). */
    public function memberId(): ?string
    {
        return $this->isStudent() ? $this->student?->admission_no : $this->staff?->employee_code;
    }

    /** @param  Builder<LibraryMember>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE);
    }

    /** @return BelongsTo<Library, $this> */
    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<User, $this> */
    public function blocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }

    /** @return HasMany<LibraryIssue, $this> */
    public function issues(): HasMany
    {
        return $this->hasMany(LibraryIssue::class);
    }

    /** @return HasMany<LibraryIssue, $this> the books they have now */
    public function openIssues(): HasMany
    {
        return $this->hasMany(LibraryIssue::class)->whereNull('returned_at')->whereNull('cancelled_at');
    }
}
