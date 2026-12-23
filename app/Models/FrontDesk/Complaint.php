<?php

namespace App\Models\FrontDesk;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Models\Guardian;
use App\Models\Lookup;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A complaint made at the front desk (front-desk-module.md §6). Written only
 * through ComplaintService; read through ComplaintScope.
 *
 * @property string $status
 * @property string $complainant_type
 * @property Carbon|null $complained_on
 * @property Carbon|null $closed_at
 */
class Complaint extends Model
{
    use BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    public const OPEN = 'OPEN';

    public const IN_PROGRESS = 'IN_PROGRESS';

    public const RESOLVED = 'RESOLVED';

    public const CLOSED = 'CLOSED';

    /** Fixed: the code branches on these. Their words are statusLabel()'s. */
    public const STATUSES = [self::OPEN, self::IN_PROGRESS, self::RESOLVED, self::CLOSED];

    /** Still being worked on - "open for N days" counts for these. */
    public const ACTIVE = [self::OPEN, self::IN_PROGRESS];

    public const PARENT = 'PARENT';

    public const STAFF = 'STAFF';

    public const STUDENT = 'STUDENT';

    public const OTHER = 'OTHER';

    public const COMPLAINANT_TYPES = [self::PARENT, self::STUDENT, self::STAFF, self::OTHER];

    /** Open this many days or more and the list shows it in red. */
    public const LATE_DAYS = 7;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'complained_on' => 'date',
            'closed_at' => 'datetime',
        ];
    }

    /** The words the screen shows for a status code. */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::OPEN => __('Open'),
            self::IN_PROGRESS => __('Being worked on'),
            self::RESOLVED => __('Solved'),
            self::CLOSED => __('Closed'),
            default => $status,
        };
    }

    public static function complainantLabel(string $type): string
    {
        return match ($type) {
            self::PARENT => __('Parent'),
            self::STUDENT => __('Student'),
            self::STAFF => __('Staff'),
            self::OTHER => __('Someone else'),
            default => $type,
        };
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /**
     * Whole days since it was made, for a complaint still open or being
     * worked on; null once it is solved or closed.
     */
    public function daysOpen(?Carbon $today = null): ?int
    {
        if (! $this->isActive() || $this->complained_on === null) {
            return null;
        }

        $today ??= Carbon::today();

        return max(0, (int) $this->complained_on->copy()->startOfDay()->diffInDays($today->copy()->startOfDay()));
    }

    public function isLate(?Carbon $today = null): bool
    {
        return ($this->daysOpen($today) ?? 0) >= self::LATE_DAYS;
    }

    public function activityLabel(): string
    {
        return __('Complaint from :name', ['name' => $this->complainant_name]);
    }

    /** @return BelongsTo<Lookup, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'type_id');
    }

    /** @return BelongsTo<Lookup, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'source_id');
    }

    /** @return BelongsTo<Staff, $this> */
    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'assigned_staff_id');
    }

    /** @return BelongsTo<Guardian, $this> */
    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function complainantStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'complainant_staff_id');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<ComplaintUpdate, $this> newest first */
    public function updates(): HasMany
    {
        return $this->hasMany(ComplaintUpdate::class)->orderByDesc('id');
    }

    /** @return HasMany<ComplaintFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(ComplaintFile::class)->orderBy('id');
    }
}
