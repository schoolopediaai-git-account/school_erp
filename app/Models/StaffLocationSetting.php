<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Support\Content\Words;
use App\Support\Context\SchoolContext;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * A school's Attendance by location settings, one row
 * (staff-location-attendance-plan.md §7.1). Read with current(), which makes
 * the row with the defaults the first time.
 *
 * @property int $id
 * @property int $school_id
 * @property bool $is_enabled the school switch for automatic staff attendance (app and kiosk)
 * @property string $method location / face / both (staff-face-kiosk-contract.md 2.1)
 * @property string $face_match_threshold lowest match score a face is accepted at
 * @property string $face_match_margin how far the best match must beat the next staff member
 * @property bool $face_live_check whether the live person check (blinks) is required
 * @property string $face_desk_threshold Face Desk: lowest SFace cosine a face is accepted at
 * @property string $face_desk_margin Face Desk: how far the best Face ID must beat the next one
 * @property string $face_desk_support Face Desk: lowest cosine of a second photo of the same Face ID
 * @property int $face_repeat_minutes a scan this soon after the last one is ignored
 * @property int $face_out_gap_minutes a check-out counts only this long after the check-in
 * @property int $keep_face_photos_days scan photos are deleted after this
 * @property int $allowed_distance_m radius of the school area around the school point
 * @property int $exit_buffer_m an out needs the phone beyond allowed distance + this
 * @property int $out_after_minutes how long outside before the app sends an out
 * @property string $school_start_time "08:00:00"
 * @property string $school_end_time "14:30:00"
 * @property int $grace_minutes
 * @property bool $mark_late
 * @property string $half_day_after "10:00:00"
 * @property string|null $half_day_if_checkout_before
 * @property int $keep_location_days lat / lng in the log are cleared after this
 * @property int|null $updated_by
 */
class StaffLocationSetting extends Model
{
    use BelongsToSchool, RecordsActivity;

    public const MIN_DISTANCE_M = 30;

    public const MAX_DISTANCE_M = 2000;

    /** A reading less accurate than this (metres) is refused. */
    public const MAX_ACCURACY_M = 100;

    /** An event arriving later than this after its own time is "sent late". */
    public const LATE_AFTER_SECONDS = 120;

    /** A late event older than this is refused. */
    public const MAX_LATE_DAYS = 7;

    public const MAX_EVENTS_PER_CALL = 50;

    /** How staff attendance is taken (staff-face-kiosk-contract.md 2.1). */
    public const METHOD_LOCATION = 'location';

    public const METHOD_FACE = 'face';

    public const METHOD_BOTH = 'both';

    public const METHODS = [self::METHOD_LOCATION, self::METHOD_FACE, self::METHOD_BOTH];

    /** What the settings page calls each method. */
    #[Words]
    public const METHOD_LABELS = [
        self::METHOD_LOCATION => 'By location (staff app)',
        self::METHOD_FACE => 'By face (kiosk phone)',
        self::METHOD_BOTH => 'Both (face decides the day)',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'mark_late' => 'boolean',
            'allowed_distance_m' => 'integer',
            'exit_buffer_m' => 'integer',
            'out_after_minutes' => 'integer',
            'grace_minutes' => 'integer',
            'keep_location_days' => 'integer',
            'face_live_check' => 'boolean',
            'face_match_threshold' => 'decimal:3',
            'face_match_margin' => 'decimal:3',
            'face_desk_threshold' => 'decimal:3',
            'face_desk_margin' => 'decimal:3',
            'face_desk_support' => 'decimal:3',
            'face_repeat_minutes' => 'integer',
            'face_out_gap_minutes' => 'integer',
            'keep_face_photos_days' => 'integer',
        ];
    }

    /** This school's row, made with the defaults when there is none yet. */
    public static function current(): self
    {
        $row = self::query()->firstOrCreate(
            ['school_id' => app(SchoolContext::class)->schoolId()],
        );

        // firstOrCreate leaves the database defaults off a new model.
        return $row->wasRecentlyCreated ? $row->refresh() : $row;
    }

    /** The staff app's in / out events are taken (By location or Both). */
    public function usesLocation(): bool
    {
        return $this->is_enabled && in_array($this->method, [self::METHOD_LOCATION, self::METHOD_BOTH], true);
    }

    /** The face kiosk is taken (By face or Both). */
    public function usesFace(): bool
    {
        return $this->is_enabled && in_array($this->method, [self::METHOD_FACE, self::METHOD_BOTH], true);
    }

    /** The staff app's events build the day (By location only; with Both the face decides). */
    public function locationMarksDays(): bool
    {
        return $this->is_enabled && $this->method === self::METHOD_LOCATION;
    }

    /**
     * What is wrong with the timings, as messages for the settings form.
     * Start < Half day after < End; Half day if check-out before (when set)
     * between start and end.
     *
     * @return list<string>
     */
    public function timingErrors(): array
    {
        $start = self::hm($this->school_start_time);
        $end = self::hm($this->school_end_time);
        $half = self::hm($this->half_day_after);
        $before = $this->half_day_if_checkout_before ? self::hm($this->half_day_if_checkout_before) : null;

        $errors = [];
        if (! ($start < $half && $half < $end)) {
            $errors[] = __('Half day after must be after School start time and before School end time.');
        }
        if ($start >= $end) {
            $errors[] = __('School end time must be after School start time.');
        }
        if ($before !== null && ! ($start < $before && $before < $end)) {
            $errors[] = __('Half day if check-out before must be between School start time and School end time.');
        }

        return $errors;
    }

    /**
     * When an **in** counts on that day: from midnight to school end time.
     * An in after school end is ignored, so a staff member who lives near
     * the school is never marked in at night. An **out** counts all day
     * (StaffLocationEventService::ignoral()), so staying late is recorded.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function windowFor(Carbon $date): array
    {
        return [
            Carbon::instance($date)->copy()->startOfDay(),
            $this->timeOn($date, $this->school_end_time),
        ];
    }

    /**
     * The badges a day's times earn against the school timings: in before
     * school start = Early in; a real out (not the automatic one) before
     * school end = Early out, after it = Late out.
     *
     * @return array{early_in: bool, early_out: bool, late_out: bool}
     */
    public function timeBadges(?StaffAttendance $mark): array
    {
        $in = $mark?->checkIn();
        $out = $mark && ! $mark->check_out_auto ? $mark->checkOut() : null;
        $start = self::hm($this->school_start_time);
        $end = self::hm($this->school_end_time);

        return [
            'early_in' => $in !== null && $in < $start,
            'early_out' => $out !== null && $out < $end,
            'late_out' => $out !== null && $out > $end,
        ];
    }

    /** That day at a "HH:MM[:SS]" column's time. */
    public function timeOn(CarbonInterface $date, string $time): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return Carbon::instance($date)->copy()->setTime($h, $m, 0);
    }

    /** "08:00:00" -> "08:00", for comparing and showing. */
    public static function hm(string $time): string
    {
        return substr($time, 0, 5);
    }

    public function activityLabel(): string
    {
        return __('Staff attendance settings');
    }
}
