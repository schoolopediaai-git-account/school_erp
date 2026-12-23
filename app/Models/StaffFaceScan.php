<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One face scan, accepted or not (staff-face-kiosk-contract.md 2.6,
 * staff-face-desk-contract.md 4.3). Written only through
 * FaceDeskService::scan().
 *
 * @property int $id
 * @property int $school_id
 * @property int|null $academic_session_id
 * @property int|null $device_id
 * @property int $user_id the taker (the kiosk's login)
 * @property int|null $staff_id who the face matched, null when nobody
 * @property int|null $face_profile_id the Face ID it matched, null when none
 * @property int|null $staff_attendance_id
 * @property string|null $kind in / out
 * @property string $result accepted / ignored / refused
 * @property string|null $reason
 * @property string|null $score
 * @property string|null $second_score
 * @property string|null $spoof_score the desk's real-face score, 0..1
 * @property int|null $blinks blinks the desk counted
 * @property bool $live_check
 * @property string|null $photo_path
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string|null $accuracy_m
 * @property int|null $distance_m
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string $nonce
 * @property Carbon $scanned_at
 */
class StaffFaceScan extends Model
{
    use BelongsToSchool;

    public const KIND_IN = 'in';

    public const KIND_OUT = 'out';

    public const RESULT_ACCEPTED = 'accepted';

    public const RESULT_IGNORED = 'ignored';

    public const RESULT_REFUSED = 'refused';

    public const RESULTS = [self::RESULT_ACCEPTED, self::RESULT_IGNORED, self::RESULT_REFUSED];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'scanned_at' => 'datetime',
            'live_check' => 'boolean',
            'score' => 'decimal:4',
            'second_score' => 'decimal:4',
            'spoof_score' => 'decimal:4',
            'blinks' => 'integer',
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

    /** @return BelongsTo<StaffFaceProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(StaffFaceProfile::class, 'face_profile_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<StaffFaceDevice, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(StaffFaceDevice::class, 'device_id');
    }

    /** @return BelongsTo<StaffAttendance, $this> */
    public function attendance(): BelongsTo
    {
        return $this->belongsTo(StaffAttendance::class, 'staff_attendance_id');
    }
}
