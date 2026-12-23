<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\StaffLocationEvent;
use App\Models\StaffLocationSetting;
use App\Services\StaffLocation\SchoolGeo;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;

/**
 * The office's side of staff attendance by location
 * (staff-location-attendance-contract.md §5): saving Settings -> Attendance
 * by location, and the optional note against an out on the staff register.
 *
 * The rules the phone's events run through are StaffLocationEventService's;
 * this only stores what the office decides.
 */
class StaffLocationSettingService
{
    /** The fields the settings form edits, in the order they are saved. */
    public const FIELDS = [
        'is_enabled', 'allowed_distance_m', 'exit_buffer_m', 'out_after_minutes',
        'school_start_time', 'school_end_time',
        'grace_minutes', 'mark_late', 'half_day_after', 'half_day_if_checkout_before', 'keep_location_days',
        // The face kiosk (staff-face-kiosk-contract.md 6).
        'method', 'face_desk_threshold', 'face_desk_margin', 'face_desk_support', 'face_live_check',
        'face_repeat_minutes', 'face_out_gap_minutes', 'keep_face_photos_days',
    ];

    private const BOOLEANS = ['is_enabled', 'mark_late', 'face_live_check'];

    private const DECIMALS = ['face_desk_threshold', 'face_desk_margin', 'face_desk_support'];

    private const TIMES = ['school_start_time', 'school_end_time', 'half_day_after', 'half_day_if_checkout_before'];

    public function __construct(private readonly SchoolContext $context) {}

    /**
     * The school's settings as the form shows them: times as "HH:MM",
     * numbers as strings (a box the browser sends back).
     *
     * @return array<string, mixed>
     */
    public function form(?StaffLocationSetting $setting = null): array
    {
        $setting ??= StaffLocationSetting::current();
        $form = [];

        foreach (self::FIELDS as $field) {
            $value = $setting->{$field};
            $form[$field] = match (true) {
                in_array($field, self::BOOLEANS, true) => (bool) $value,
                in_array($field, self::TIMES, true) => $value ? StaffLocationSetting::hm((string) $value) : '',
                in_array($field, self::DECIMALS, true) => number_format((float) $value, 3, '.', ''),
                $field === 'method' => (string) ($value ?: StaffLocationSetting::METHOD_LOCATION),
                default => (string) $value,
            };
        }

        return $form;
    }

    /** Whether the school's point on the map is saved (School details). */
    public function schoolHasPoint(): bool
    {
        $school = $this->context->school();

        return $school !== null && SchoolGeo::hasPoint($school);
    }

    /**
     * Save the settings (already validated by StaffLocationSettingsRequest).
     * Refused, with nothing saved: the switch on without the school's point,
     * or timings out of order.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(array $data, ?int $userId): StaffLocationSetting
    {
        return DB::transaction(function () use ($data, $userId) {
            $setting = StaffLocationSetting::current();
            $values = [];

            foreach (self::FIELDS as $field) {
                if (! array_key_exists($field, $data)) {
                    continue;
                }
                $value = $data[$field];
                $values[$field] = match (true) {
                    in_array($field, self::BOOLEANS, true) => (bool) $value,
                    in_array($field, self::TIMES, true) => ($value === null || $value === '') ? null : substr((string) $value, 0, 5).':00',
                    in_array($field, self::DECIMALS, true) => round((float) $value, 3),
                    $field === 'method' => in_array($value, StaffLocationSetting::METHODS, true) ? (string) $value : StaffLocationSetting::METHOD_LOCATION,
                    default => (int) $value,
                };
            }

            $setting->fill($values);

            if ($setting->is_enabled && ! $this->schoolHasPoint()) {
                throw DomainRefusal::forField('is_enabled', __('Save the school location on School details first. Attendance by location cannot be switched on without it.'));
            }

            if (($errors = $setting->timingErrors()) !== []) {
                throw DomainRefusal::forField('timings', implode(' ', $errors));
            }

            $setting->updated_by = $userId;
            $setting->save();

            return $setting->refresh();
        });
    }

    /**
     * The office's reason against an out ("went to the bank for school
     * work"). It changes nothing in the attendance; blank takes it away.
     */
    public function saveNote(int $eventId, ?string $note, ?int $userId): StaffLocationEvent
    {
        return DB::transaction(function () use ($eventId, $note, $userId) {
            /** @var StaffLocationEvent|null $event */
            $event = StaffLocationEvent::query()->lockForUpdate()->find($eventId);

            if ($event === null) {
                throw new DomainRefusal(__('That in / out entry is no longer there. Reload the page.'));
            }

            if ($event->kind !== StaffLocationEvent::KIND_OUT) {
                throw DomainRefusal::forField('note', __('A note can be written only against an out.'));
            }

            $note = trim((string) $note);
            if (mb_strlen($note) > 255) {
                throw DomainRefusal::forField('note', __('Keep the note to 255 letters.'));
            }

            $event->forceFill($note === ''
                ? ['note' => null, 'noted_by' => null, 'noted_at' => null]
                : ['note' => $note, 'noted_by' => $userId, 'noted_at' => now()])->save();

            return $event;
        });
    }
}
