<?php

namespace App\Http\Requests\Api;

use App\Models\StaffLocationEvent;
use App\Models\StaffLocationSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /attendance/location/events: the staff app's in / out events, 1 to
 * 50 in one call (its offline queue). Only the shape is checked here; every
 * rule is StaffLocationEventService's. Any staff or user id in the body is
 * not read - whose events they are comes from the token alone.
 */
class LocationEventsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'events' => ['required', 'array', 'min:1', 'max:'.StaffLocationSetting::MAX_EVENTS_PER_CALL],
            'events.*.kind' => ['required', 'string', Rule::in(StaffLocationEvent::KINDS)],
            'events.*.event_time' => ['required', 'date'],
            'events.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'events.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'events.*.accuracy_m' => ['required', 'numeric', 'min:0', 'max:999999'],
            'events.*.is_mock_location' => ['required', 'boolean'],
            'events.*.device_model' => ['nullable', 'string', 'max:100'],
            'events.*.os_version' => ['nullable', 'string', 'max:50'],
            'events.*.app_version' => ['nullable', 'string', 'max:30'],
            'events.*.device_id' => ['nullable', 'string', 'max:100'],
            'events.*.source' => ['required', 'string', Rule::in(StaffLocationEvent::SOURCES)],
            'events.*.nonce' => ['required', 'string', 'min:8', 'max:64', 'distinct'],
        ];
    }

    /**
     * The events with only the fields the server reads.
     *
     * @return list<array<string, mixed>>
     */
    public function events(): array
    {
        $keep = ['kind', 'event_time', 'latitude', 'longitude', 'accuracy_m', 'is_mock_location',
            'device_model', 'os_version', 'app_version', 'device_id', 'source', 'nonce'];

        return array_values(array_map(
            fn (array $event) => array_intersect_key($event, array_flip($keep)),
            (array) $this->validated('events'),
        ));
    }
}
