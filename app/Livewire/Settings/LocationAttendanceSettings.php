<?php

namespace App\Livewire\Settings;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\Attendance\StaffLocationSettingsRequest;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\StaffLocationSetting;
use App\Services\StaffLocationSettingService;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings -> Staff attendance settings (staff-location-attendance-contract.md
 * §5, staff-face-kiosk-contract.md §6): the school switch, how staff
 * attendance is taken (By location / By face / Both), the allowed distance
 * (range), the guards against GPS jumps, the face boxes and the school
 * timings that decide Present, Late and Half day.
 *
 * The location boxes show for By location and Both, the face boxes for By
 * face and Both; boxes out of sight keep their saved values.
 *
 * Thin (ADR-002): the rules are StaffLocationSettingsRequest's, the saving
 * and the cross-field refusals StaffLocationSettingService's. The route's
 * `can:attendance.location-settings` guards the page and every click on it.
 */
class LocationAttendanceSettings extends Component
{
    use InteractsWithToasts;

    public const ABILITY = 'attendance.location-settings';

    /**
     * What the form needs on top of what the service gives, so the page
     * works with any saved row: the method and the face boxes with their
     * column defaults (staff-face-kiosk-contract.md §2.1).
     */
    public const FORM_DEFAULTS = [
        'method' => 'location',
        'face_desk_threshold' => '0.450',
        'face_desk_margin' => '0.080',
        'face_desk_support' => '0.360',
        'face_live_check' => true,
        'face_repeat_minutes' => '5',
        'face_out_gap_minutes' => '30',
        'keep_face_photos_days' => '90',
    ];

    /** @var array<string, mixed> */
    public array $form = [];

    public function mount(StaffLocationSettingService $settings): void
    {
        $this->authorize(self::ABILITY);

        $this->form = self::withDefaults($settings->form());
    }

    #[Can(self::ABILITY)]
    public function save(StaffLocationSettingService $settings): void
    {
        $data = $this->validate(
            StaffLocationSettingsRequest::rulesFor('form.'),
            StaffLocationSettingsRequest::messagesFor('form.'),
            StaffLocationSettingsRequest::attributesFor('form.'),
        );

        try {
            $saved = $settings->save($data['form'], auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->addError('form.'.($refusal->field ?? 'is_enabled'), $refusal->getMessage());
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->form = self::withDefaults($settings->form($saved));

        $this->toast(match (true) {
            ! $saved->is_enabled => __('Staff attendance settings saved. Automatic attendance is off: nothing is marked by the app or by face.'),
            $this->form['method'] === 'face' => __('Staff attendance settings saved. It is on: staff are marked by a face scan on the Face Desk app.'),
            $this->form['method'] === 'both' => __('Staff attendance settings saved. It is on: the face scan marks the day, and the app’s ins and outs are kept as a record.'),
            default => __('Staff attendance settings saved. It is on: staff apps mark in and out near the school.'),
        });
    }

    /**
     * The service's form with any key it does not give filled in, the
     * method kept to a known one and the live check a true / false.
     *
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    public static function withDefaults(array $form): array
    {
        $form += self::FORM_DEFAULTS;

        if (! in_array($form['method'], ['location', 'face', 'both'], true)) {
            $form['method'] = self::FORM_DEFAULTS['method'];
        }
        $form['face_live_check'] = filter_var($form['face_live_check'], FILTER_VALIDATE_BOOLEAN);

        return $form;
    }

    #[Layout('components.layouts.app')]
    public function render(StaffLocationSettingService $settings)
    {
        $method = in_array($this->form['method'] ?? null, ['location', 'face', 'both'], true) ? $this->form['method'] : 'location';

        return view('livewire.settings.location-attendance-settings', [
            'hasPoint' => $settings->schoolHasPoint(),
            'bounds' => StaffLocationSettingsRequest::BOUNDS + StaffLocationSettingsRequest::DECIMAL_BOUNDS,
            'labels' => StaffLocationSettingsRequest::LABELS,
            'maxAccuracy' => StaffLocationSetting::MAX_ACCURACY_M,
            'method' => $method,
            'showLocation' => $method !== 'face',
            'showFace' => $method !== 'location',
            'methods' => [
                'location' => [__('By location'), __('The staff app marks in and out when the phone comes near the school and goes away.')],
                'face' => [__('By face'), __('Staff look into the camera of the Face Desk app on the office computer. The staff app marks nothing.')],
                'both' => [__('Both'), __('The face scan marks the day. The staff app’s ins and outs are kept as a record. The Face Attendance phone app scans only inside the school area.')],
            ],
        ])->title(__('Staff attendance settings'));
    }
}
