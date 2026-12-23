<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A parent's appointment with the school (docs/design/appointments-plan.md).
 * Written only through AppointmentService, which keeps every rule.
 *
 * waiting -> confirmed (again, on a reschedule) -> done | no_show;
 * waiting | confirmed -> declined (the desk) | cancelled (the parent).
 *
 * @property int $id
 * @property int $school_id
 * @property int|null $academic_session_id
 * @property int $student_id
 * @property int|null $guardian_id
 * @property int|null $requested_by
 * @property int $meet_with_id
 * @property int|null $slot_id
 * @property Carbon $asked_on
 * @property string $reason
 * @property string $status
 * @property Carbon|null $confirmed_on
 * @property string|null $confirmed_time "HH:MM:SS"
 * @property int|null $meet_staff_id
 * @property string|null $note_to_parent
 * @property int|null $decline_reason_id
 * @property string|null $decline_note
 * @property string $source
 * @property int|null $visitor_id
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon|null $reminded_at
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Appointment extends Model
{
    use BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    public const WAITING = 'waiting';

    public const CONFIRMED = 'confirmed';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const DONE = 'done';

    public const NO_SHOW = 'no_show';

    /** Fixed: the code branches on these (a CHECK in the table). */
    public const STATUSES = [self::WAITING, self::CONFIRMED, self::DECLINED, self::CANCELLED, self::DONE, self::NO_SHOW];

    /** Still going to happen: a parent may cancel these, the desk act on them. */
    public const OPEN = [self::WAITING, self::CONFIRMED];

    public const SOURCE_APP = 'app';

    public const SOURCE_DESK = 'desk';

    public const SOURCES = [self::SOURCE_APP, self::SOURCE_DESK];

    /** The longest reason or note anybody may write, in letters. */
    public const MAX_TEXT = 500;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'asked_on' => 'date',
            'confirmed_on' => 'date',
            'decided_at' => 'datetime',
            'reminded_at' => 'datetime',
        ];
    }

    /** The words a screen or the app shows for a status. */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::WAITING => __('Waiting'),
            self::CONFIRMED => __('Confirmed'),
            self::DECLINED => __('Declined'),
            self::CANCELLED => __('Cancelled'),
            self::DONE => __('Done'),
            self::NO_SHOW => __('Did not come'),
            default => $status,
        };
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** The day it is for: the confirmed day once there is one, else the day asked. */
    public function day(): Carbon
    {
        return ($this->confirmed_on ?? $this->asked_on)->copy();
    }

    /**
     * The time it is for: the confirmed time ("10:30 AM") once there is one,
     * else the slot the parent picked ("9–10"); '' with neither.
     */
    public function timeLabel(): string
    {
        if ($this->confirmed_time) {
            return Carbon::createFromFormat('H:i:s', strlen($this->confirmed_time) === 5 ? $this->confirmed_time.':00' : $this->confirmed_time)->format('h:i A');
        }

        return (string) ($this->slot?->name ?? '');
    }

    /** "HH:MM" of the confirmed time, or null. */
    public function confirmedHm(): ?string
    {
        return $this->confirmed_time ? substr($this->confirmed_time, 0, 5) : null;
    }

    public function activityLabel(): string
    {
        return __('Appointment for :name', ['name' => $this->student?->fullName() ?? '#'.$this->student_id]);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Guardian, $this> */
    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    /** The parent's login that asked; null for one written at the desk. @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<Lookup, $this> */
    public function meetWith(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'meet_with_id');
    }

    /** @return BelongsTo<Lookup, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'slot_id');
    }

    /** @return BelongsTo<Lookup, $this> */
    public function declineReason(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'decline_reason_id');
    }

    /** Who will meet the parent, when the desk named somebody. @return BelongsTo<Staff, $this> */
    public function meetStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'meet_staff_id');
    }

    /** Who confirmed, declined or closed it last. @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<Visitor, $this> */
    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The history, oldest first. @return HasMany<AppointmentUpdate, $this> */
    public function updates(): HasMany
    {
        return $this->hasMany(AppointmentUpdate::class)->orderBy('id');
    }
}
