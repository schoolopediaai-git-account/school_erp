<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One staff member, one day. Written only through AttendanceService and,
 * for attendance by location, StaffLocationEventService, and for the face
 * kiosk, FaceKioskService.
 *
 * @property string $source manual / location / import / biometric / face
 * @property bool $check_out_auto check-out put in at school end by the daily task
 * @property bool $check_in_sent_late
 * @property bool $check_out_sent_late
 */
class StaffAttendance extends Model
{
    use BelongsToSchool, BelongsToSession;

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_LOCATION = 'location';

    public const SOURCE_IMPORT = 'import';

    public const SOURCE_BIOMETRIC = 'biometric';

    /** Built from the face attendance kiosk's scans (staff-face-kiosk-contract.md 2.7). */
    public const SOURCE_FACE = 'face';

    public const SOURCES = [self::SOURCE_MANUAL, self::SOURCE_LOCATION, self::SOURCE_IMPORT, self::SOURCE_BIOMETRIC, self::SOURCE_FACE];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'check_out_auto' => 'boolean',
            'check_in_sent_late' => 'boolean',
            'check_out_sent_late' => 'boolean',
        ];
    }

    /**
     * The day's in / out log, oldest first.
     *
     * @return HasMany<StaffLocationEvent, $this>
     */
    public function locationEvents(): HasMany
    {
        return $this->hasMany(StaffLocationEvent::class)->orderBy('event_time')->orderBy('id');
    }

    /**
     * The day's face scans on the kiosk, oldest first.
     *
     * @return HasMany<StaffFaceScan, $this>
     */
    public function faceScans(): HasMany
    {
        return $this->hasMany(StaffFaceScan::class)->orderBy('scanned_at')->orderBy('id');
    }

    /**
     * History of manual changes to this day.
     *
     * @return HasMany<StaffAttendanceChange, $this>
     */
    public function changes(): HasMany
    {
        return $this->hasMany(StaffAttendanceChange::class)->orderBy('changed_at')->orderBy('id');
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** "09:05", or null. The column comes back as "09:05:00". */
    public function checkIn(): ?string
    {
        return $this->check_in ? substr($this->check_in, 0, 5) : null;
    }

    public function checkOut(): ?string
    {
        return $this->check_out ? substr($this->check_out, 0, 5) : null;
    }
}
