<?php

namespace App\Http\Requests\Attendance;

use App\Models\StaffLocationSetting;
use App\Support\Content\Words;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Settings -> Staff attendance settings (staff-location-attendance-contract.md
 * §5, staff-face-kiosk-contract.md 6): the school switch, how attendance is
 * taken (By location / By face / Both), the allowed distance (range), the
 * dwell and buffer against GPS jumps, the face kiosk's boxes and the school
 * timings. The screen
 * uses the same rules through rulesFor(), so any surface refuses the same
 * input. The cross-field rules (start < half day after < end, the switch
 * needing the school point) are StaffLocationSettingService's.
 */
class StaffLocationSettingsRequest extends FormRequest
{
    /** Bounds of the number boxes, so the form's min / max and the rules agree. */
    public const BOUNDS = [
        'allowed_distance_m' => [StaffLocationSetting::MIN_DISTANCE_M, StaffLocationSetting::MAX_DISTANCE_M],
        'exit_buffer_m' => [10, 500],
        'out_after_minutes' => [1, 60],
        'grace_minutes' => [0, 120],
        'keep_location_days' => [7, 730],
        // The face kiosk (staff-face-kiosk-contract.md 6).
        'face_repeat_minutes' => [1, 60],
        'face_out_gap_minutes' => [5, 480],
        'keep_face_photos_days' => [7, 730],
    ];

    /**
     * Bounds of the decimal boxes: Face Desk's match strictness, the gap to
     * the next person and the second photo's lowest match (SFace cosine,
     * staff-face-desk-contract.md 5).
     */
    public const DECIMAL_BOUNDS = [
        'face_desk_threshold' => [0.30, 0.80],
        'face_desk_margin' => [0.00, 0.30],
        'face_desk_support' => [0.20, 0.80],
    ];

    public function authorize(): bool
    {
        return $this->user()?->can('attendance.location-settings') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::messagesFor();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::attributesFor();
    }

    /** @return array<string, mixed> */
    public static function rulesFor(string $prefix = ''): array
    {
        $rules = [
            'is_enabled' => ['boolean'],
            'mark_late' => ['boolean'],
            'school_start_time' => ['required', 'date_format:H:i'],
            'school_end_time' => ['required', 'date_format:H:i'],
            'half_day_after' => ['required', 'date_format:H:i'],
            'half_day_if_checkout_before' => ['nullable', 'date_format:H:i'],
            // The face fields may be left out (an older form, the app): the
            // saved value stays (StaffLocationSettingService::save()).
            'method' => ['sometimes', 'required', Rule::in(StaffLocationSetting::METHODS)],
            'face_live_check' => ['boolean'],
        ];

        foreach (self::BOUNDS as $field => [$min, $max]) {
            $rules[$field] = [...(str_starts_with($field, 'face_') || $field === 'keep_face_photos_days' ? ['sometimes'] : []), 'required', 'integer', 'min:'.$min, 'max:'.$max];
        }

        foreach (self::DECIMAL_BOUNDS as $field => [$min, $max]) {
            $rules[$field] = ['sometimes', 'required', 'numeric', 'min:'.$min, 'max:'.$max];
        }

        return self::prefixed($rules, $prefix);
    }

    /** @return array<string, string> */
    public static function messagesFor(string $prefix = ''): array
    {
        $messages = [];
        foreach (self::BOUNDS as $field => [$min, $max]) {
            $text = __(':field must be from :min to :max.', ['field' => __(self::LABELS[$field]), 'min' => number_format($min), 'max' => number_format($max)]);
            $messages[$field.'.min'] = $text;
            $messages[$field.'.max'] = $text;
        }

        foreach (self::DECIMAL_BOUNDS as $field => [$min, $max]) {
            $text = __(':field must be from :min to :max.', ['field' => __(self::LABELS[$field]), 'min' => number_format($min, 2), 'max' => number_format($max, 2)]);
            $messages[$field.'.min'] = $text;
            $messages[$field.'.max'] = $text;
            $messages[$field.'.numeric'] = $text;
        }

        $messages['method.in'] = __('Choose how staff attendance is taken.');
        $messages['method.required'] = __('Choose how staff attendance is taken.');

        foreach (['school_start_time', 'school_end_time', 'half_day_after', 'half_day_if_checkout_before'] as $field) {
            $messages[$field.'.date_format'] = __('Pick a time for :field.', ['field' => __(self::LABELS[$field])]);
        }

        return self::prefixed($messages, $prefix);
    }

    /** @return array<string, string> */
    public static function attributesFor(string $prefix = ''): array
    {
        return self::prefixed(array_map(fn (string $label) => __($label), self::LABELS), $prefix);
    }

    /** The field names as the screen shows them. */
    #[Words]
    public const LABELS = [
        'is_enabled' => 'Attendance by location',
        'allowed_distance_m' => 'Allowed distance (range)',
        'exit_buffer_m' => 'Extra distance for out',
        'out_after_minutes' => 'Out after',
        'school_start_time' => 'School start time',
        'school_end_time' => 'School end time',
        'grace_minutes' => 'Grace minutes',
        'mark_late' => 'Mark Late',
        'half_day_after' => 'Half day after',
        'half_day_if_checkout_before' => 'Half day if check-out before',
        'keep_location_days' => 'Keep location for',
        'method' => 'How staff attendance is taken',
        'face_desk_threshold' => 'Match strictness',
        'face_desk_margin' => 'Gap to the next person',
        'face_desk_support' => 'Second photo match',
        'face_live_check' => 'Live person check',
        'face_repeat_minutes' => 'Ignore a repeat scan within (minutes)',
        'face_out_gap_minutes' => 'Check-out only after (minutes)',
        'keep_face_photos_days' => 'Keep scan photos (days)',
    ];

    /**
     * @param  array<string, mixed>  $items
     * @return array<string, mixed>
     */
    private static function prefixed(array $items, string $prefix): array
    {
        if ($prefix === '') {
            return $items;
        }

        $out = [];
        foreach ($items as $key => $value) {
            $out[$prefix.$key] = $value;
        }

        return $out;
    }
}
