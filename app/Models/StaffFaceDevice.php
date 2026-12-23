<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Something that takes staff face attendance, under one login:
 *
 *  - kind `desktop`: a Face Desk computer (staff-face-desk-contract.md 1,
 *    4.1), known by its desk key. Pending until someone with Face
 *    attendance desks approves it; Stop ends it until it asks again.
 *  - kind `phone`: the old phone kiosk, one row per phone per day. The kiosk
 *    is switched off; its rows stay for the log.
 *
 * @property int $id
 * @property int $school_id
 * @property int $user_id
 * @property string $kind phone / desktop
 * @property string|null $desk_key
 * @property string|null $name the computer's name
 * @property string|null $app_version
 * @property Carbon|null $valid_on phones only
 * @property string|null $session_id phones only
 * @property Carbon $linked_at
 * @property Carbon|null $last_scan_at
 * @property Carbon|null $last_seen_at
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int|null $distance_m
 * @property Carbon|null $approved_at
 * @property int|null $approved_by
 * @property Carbon|null $stopped_at
 * @property int|null $stopped_by
 */
class StaffFaceDevice extends Model
{
    use BelongsToSchool;

    public const KIND_PHONE = 'phone';

    public const KIND_DESKTOP = 'desktop';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_STOPPED = 'stopped';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'valid_on' => 'date',
            'linked_at' => 'datetime',
            'last_scan_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'approved_at' => 'datetime',
            'stopped_at' => 'datetime',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'distance_m' => 'integer',
        ];
    }

    /** A phone linked for today and not stopped, or an approved desk not stopped. */
    public function isActive(): bool
    {
        if ($this->stopped_at !== null) {
            return false;
        }

        if ($this->kind === self::KIND_DESKTOP) {
            return $this->approved_at !== null;
        }

        return $this->valid_on !== null && $this->valid_on->isSameDay(Carbon::today());
    }

    /** A desk's state: pending, approved or stopped. */
    public function deskStatus(): string
    {
        return match (true) {
            $this->stopped_at !== null => self::STATUS_STOPPED,
            $this->approved_at !== null => self::STATUS_APPROVED,
            default => self::STATUS_PENDING,
        };
    }

    /**
     * @param  Builder<StaffFaceDevice>  $query
     * @return Builder<StaffFaceDevice>
     */
    public function scopeDesks(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_DESKTOP);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function stoppedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stopped_by');
    }

    /** @return HasMany<StaffFaceScan, $this> */
    public function scans(): HasMany
    {
        return $this->hasMany(StaffFaceScan::class, 'device_id');
    }
}
