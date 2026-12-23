<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One in or out the staff app sent - the in / out log
 * (staff-location-attendance-plan.md §7.1). Written only through
 * StaffLocationEventService; the office may add a note later.
 *
 * @property int $id
 * @property int $school_id
 * @property int|null $academic_session_id
 * @property int $staff_id
 * @property int|null $staff_attendance_id
 * @property int $user_id
 * @property string $kind in / out
 * @property Carbon $event_time
 * @property Carbon $received_at
 * @property bool $sent_late
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string|null $accuracy_m
 * @property int|null $distance_m
 * @property bool $is_mock_location
 * @property string|null $device_model
 * @property string|null $os_version
 * @property string|null $app_version
 * @property string|null $device_id
 * @property string|null $ip_address
 * @property string $source geofence / app_open
 * @property string $result accepted / ignored / refused
 * @property string|null $reason
 * @property string $nonce
 * @property string|null $note
 * @property int|null $noted_by
 * @property Carbon|null $noted_at
 */
class StaffLocationEvent extends Model
{
    use BelongsToSchool;

    public const KIND_IN = 'in';

    public const KIND_OUT = 'out';

    public const KINDS = [self::KIND_IN, self::KIND_OUT];

    public const SOURCE_GEOFENCE = 'geofence';

    public const SOURCE_APP_OPEN = 'app_open';

    public const SOURCES = [self::SOURCE_GEOFENCE, self::SOURCE_APP_OPEN];

    public const RESULT_ACCEPTED = 'accepted';

    public const RESULT_IGNORED = 'ignored';

    public const RESULT_REFUSED = 'refused';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'event_time' => 'datetime',
            'received_at' => 'datetime',
            'noted_at' => 'datetime',
            'sent_late' => 'boolean',
            'is_mock_location' => 'boolean',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'accuracy_m' => 'decimal:1',
            'distance_m' => 'integer',
        ];
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<StaffAttendance, $this> */
    public function attendance(): BelongsTo
    {
        return $this->belongsTo(StaffAttendance::class, 'staff_attendance_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function notedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'noted_by');
    }
}
