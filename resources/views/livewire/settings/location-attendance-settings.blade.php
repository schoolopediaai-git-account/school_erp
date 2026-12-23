{{--
 | Settings -> Staff attendance settings (LocationAttendanceSettings). The form
 | takes 8 of the 12 columns, a short "how it works" with the figures as typed
 | takes 4. Below lg the two stack, the form first.
 |
 | "How staff attendance is taken" decides which cards show: the location
 | cards for By location and Both, the face card for By face and Both. The
 | allowed distance and the school timings are shared, so they always show.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Staff attendance settings')"
        :subtitle="__('Choose how staff attendance is taken: by the staff app’s location, by a face scan on the Face Desk app at school, or both.')"
    >
        <x-slot:actions>
            <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save" dusk="save-location-settings">
                <span wire:loading.remove wire:target="save">{{ __('Save settings') }}</span>
                <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
            </x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($errors->any())
        <div class="border-l-[3px] border-l-error bg-error-fill px-6 py-4" role="alert" data-settings-errors>
            <p class="t-overline text-error">
                {{ trans_choice('{1}1 thing needs attention|[2,*]:count things need attention', $errors->count(), ['count' => $errors->count()]) }}
            </p>
            <ul class="mt-2 flex flex-col gap-1 text-body text-error">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:gap-x-(--gutter)">
        <form wire:submit="save" class="flex flex-col gap-8 lg:col-span-8">
            {{-- The switch. It cannot go on until the school's point is saved. --}}
            <x-card :lift="false" :title="__('On or off')" tone="raised" accent="copper" dusk="location-switch">
                @unless ($hasPoint)
                    <div class="mb-6 border-l-[3px] border-l-warning bg-surface-sunk px-5 py-4" data-no-point>
                        <p class="text-body text-ink">{{ __('The school location is not saved yet, so this cannot be switched on.') }}</p>
                        @can('settings.school')
                            <a href="{{ route('settings.school') }}" wire:navigate class="t-label mt-2 inline-block text-copper-text hover:text-copper">{{ __('Set it on School details') }} →</a>
                        @else
                            <p class="mt-1 text-sm text-ink-muted">{{ __('Ask the person who keeps School details to save it.') }}</p>
                        @endcan
                    </div>
                @endunless

                <x-form.checkbox
                    name="form.is_enabled"
                    :label="__('Mark staff attendance automatically')"
                    :helper="__('Off: nothing is marked by the app or by face. The staff register can still be marked by hand.')"
                    wire:model="form.is_enabled"
                    dusk="location-enabled"
                />
            </x-card>

            {{-- How the day is marked. Radio cards: three choices, each with a
                 line saying what it means, so nobody has to guess. --}}
            <x-card :lift="false" :title="__('How staff attendance is taken')" tone="raised" accent="copper" dusk="attendance-method">
                <fieldset>
                    <legend class="sr-only">{{ __('How staff attendance is taken') }}</legend>
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                        @foreach ($methods as $value => [$methodLabel, $methodHelp])
                            <label
                                wire:key="method-{{ $value }}"
                                @class([
                                    'flex cursor-pointer flex-col gap-2 border px-4 py-4 transition-colors duration-200 focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-copper',
                                    'border-copper bg-surface-tint' => $method === $value,
                                    'border-line-strong hover:bg-surface-alt' => $method !== $value,
                                ])
                                data-method-card="{{ $value }}"
                            >
                                <span class="flex items-center gap-3">
                                    <input type="radio" name="form.method" value="{{ $value }}" wire:model.live="form.method" class="h-4 w-4 shrink-0 accent-copper" dusk="method-{{ $value }}" />
                                    <span class="text-body font-medium text-ink">{{ $methodLabel }}</span>
                                </span>
                                <span class="pl-7 text-sm leading-6 text-ink-muted">{{ $methodHelp }}</span>
                                @if ($value === 'both')
                                    <span class="ml-7 border-l-[3px] border-l-amber pl-3 text-sm leading-6 text-ink" data-both-note>{{ __('The face scan is final. A day with no face scan stays unmarked.') }}</span>
                                @endif
                            </label>
                        @endforeach
                    </div>
                </fieldset>
                @error('form.method')
                    <p class="mt-3 font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
                @enderror
                <p class="mt-5 text-sm leading-6 text-ink-muted" wire:loading.remove wire:target="form.method">
                    @if ($showFace)
                        {{ __('Face scans are taken on Face Desk, the app on the office computer. Approve the computer on Staff → Face attendance desks.') }}
                    @else
                        {{ __('Staff need the school’s app on their own phone, with location allowed.') }}
                    @endif
                </p>
                <p class="mt-5 text-sm text-ink-muted" wire:loading wire:target="form.method">{{ __('Loading…') }}</p>
            </x-card>

            {{-- How near is "in", and the guards against GPS jumping near the edge.
                 Location only: Face Desk runs on an approved office computer,
                 so face attendance needs no distance. --}}
            @if ($showLocation)
            <x-card :lift="false" :title="__('School area')" tone="raised" accent="amber" dusk="school-area">
                <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
                    {{ __('GPS on a phone can be off by 10 to 50 metres, more inside a building. The extra distance and the minutes stop false outs near the edge.') }}
                </p>

                <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                    <x-form.field
                        name="form.allowed_distance_m" type="number" inputmode="numeric"
                        :min="$bounds['allowed_distance_m'][0]" :max="$bounds['allowed_distance_m'][1]"
                        :label="__('Allowed distance (range) in metres')" required
                        :helper="__('A phone this near the school point is in. :min to :max metres.', ['min' => $bounds['allowed_distance_m'][0], 'max' => number_format($bounds['allowed_distance_m'][1])])"
                        wire:model="form.allowed_distance_m" dusk="allowed-distance"
                    />
                    @if ($showLocation)
                    <x-form.field
                        name="form.exit_buffer_m" type="number" inputmode="numeric"
                        :min="$bounds['exit_buffer_m'][0]" :max="$bounds['exit_buffer_m'][1]"
                        :label="__('Extra distance for out (metres)')" required
                        :helper="__('Out only beyond the allowed distance plus this.')"
                        wire:model="form.exit_buffer_m"
                    />
                    <x-form.field
                        name="form.out_after_minutes" type="number" inputmode="numeric"
                        :min="$bounds['out_after_minutes'][0]" :max="$bounds['out_after_minutes'][1]"
                        :label="__('Out after (minutes outside)')" required
                        :helper="__('Coming back before this cancels the out.')"
                        wire:model="form.out_after_minutes"
                    />
                    @endif
                </div>
            </x-card>
            @endif

            {{-- Face Desk: how strict the match is, the live person check,
                 the in / out minutes and how long scan photos are kept. --}}
            @if ($showFace)
                <x-card :lift="false" :title="__('Face attendance')" tone="raised" accent="copper" dusk="face-settings">
                    <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('The Face Desk app sends each face to the school’s own server, which finds the staff member. These boxes decide how sure the match must be. The figures already here suit most schools.') }}</p>

                    <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                        <x-form.field
                            name="form.face_desk_threshold" type="number" inputmode="decimal" step="any"
                            :min="$bounds['face_desk_threshold'][0]" :max="$bounds['face_desk_threshold'][1]"
                            :label="__('Match strictness')" required
                            :helper="__('How close a face must be to the registered face, from :min to :max. Higher is stricter: fewer wrong matches, more “Not recognised”.', ['min' => number_format($bounds['face_desk_threshold'][0], 2), 'max' => number_format($bounds['face_desk_threshold'][1], 2)])"
                            wire:model="form.face_desk_threshold" dusk="face-threshold"
                        />
                        <x-form.field
                            name="form.face_desk_margin" type="number" inputmode="decimal" step="any"
                            :min="$bounds['face_desk_margin'][0]" :max="$bounds['face_desk_margin'][1]"
                            :label="__('Gap to the next person')" required
                            :helper="__('The best match must beat the next closest staff member by this much, from :min to :max. Stops mix-ups between people who look alike.', ['min' => number_format($bounds['face_desk_margin'][0], 2), 'max' => number_format($bounds['face_desk_margin'][1], 2)])"
                            wire:model="form.face_desk_margin"
                        />
                        <x-form.field
                            name="form.face_desk_support" type="number" inputmode="decimal" step="any"
                            :min="$bounds['face_desk_support'][0]" :max="$bounds['face_desk_support'][1]"
                            :label="__('Second photo match')" required
                            :helper="__('A second registered photo of the same person must match at least this much, from :min to :max. Stops a face that is near only one photo.', ['min' => number_format($bounds['face_desk_support'][0], 2), 'max' => number_format($bounds['face_desk_support'][1], 2)])"
                            wire:model="form.face_desk_support"
                        />
                        <x-form.field
                            name="form.face_repeat_minutes" type="number" inputmode="numeric"
                            :min="$bounds['face_repeat_minutes'][0]" :max="$bounds['face_repeat_minutes'][1]"
                            :label="__('Ignore a repeat scan within (minutes)')" required
                            :helper="__('A second scan this soon after the last one changes nothing.')"
                            wire:model="form.face_repeat_minutes"
                        />
                        <x-form.field
                            name="form.face_out_gap_minutes" type="number" inputmode="numeric"
                            :min="$bounds['face_out_gap_minutes'][0]" :max="$bounds['face_out_gap_minutes'][1]"
                            :label="__('Check-out only after (minutes)')" required
                            :helper="__('A scan this long after the check-in is the check-out. The last one of the day counts.')"
                            wire:model="form.face_out_gap_minutes"
                        />
                        <x-form.field
                            name="form.keep_face_photos_days" type="number" inputmode="numeric"
                            :min="$bounds['keep_face_photos_days'][0]" :max="$bounds['keep_face_photos_days'][1]"
                            :label="__('Keep scan photos (days)')" required
                            :helper="__('The small photo of each scan is deleted after this. :min to :max days.', ['min' => $bounds['keep_face_photos_days'][0], 'max' => $bounds['keep_face_photos_days'][1]])"
                            wire:model="form.keep_face_photos_days"
                        />
                        <div class="flex items-end">
                            <x-form.checkbox
                                name="form.face_live_check"
                                :label="__('Live person check')"
                                :helper="__('Asks the person to blink or turn the head, so a photo held up to the camera does not pass. Keep it on.')"
                                wire:model="form.face_live_check"
                            />
                        </div>
                    </div>
                </x-card>
            @endif

            {{-- The timings that make the day's status from the first in. --}}
            <x-card :lift="false" :title="__('School timings')" tone="raised" accent="copper" dusk="location-timings">
                <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('The first in of the day decides Present, Late or Half day. A day with an in but no out is closed at school end time.') }}</p>
                <p class="-mt-3 mb-6 text-sm leading-6 text-ink-muted">{{ __('An in counts from midnight to school end time, an out all day. An in before school start shows Early in; an out before school end shows Early out, after it Late out. After school end, on Sundays, holidays and approved leave no in is marked, so a staff member living near the school is never marked in at night.') }}</p>

                @error('form.timings')
                    <p class="mb-6 border-l-[3px] border-l-error bg-error-fill px-5 py-3 text-body text-error" role="alert">{{ $message }}</p>
                @enderror

                <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                    <x-form.time name="form.school_start_time" :label="__('School start time')" required wire:model="form.school_start_time" />
                    <x-form.time name="form.school_end_time" :label="__('School end time')" required wire:model="form.school_end_time" />
                    <x-form.field
                        name="form.grace_minutes" type="number" inputmode="numeric"
                        :min="$bounds['grace_minutes'][0]" :max="$bounds['grace_minutes'][1]"
                        :label="__('Grace minutes')" required
                        :helper="__('In by school start plus these minutes is Present.')"
                        wire:model="form.grace_minutes"
                    />
                    <x-form.time name="form.half_day_after" :label="__('Half day after')" required :helper="__('First in at or after this time is a Half day.')" wire:model="form.half_day_after" />
                    <div class="flex flex-col gap-2">
                        <x-form.time name="form.half_day_if_checkout_before" :label="__('Half day if check-out before (optional)')" :helper="__('Leaving for the day before this makes it a Half day.')" wire:model="form.half_day_if_checkout_before" />
                        <button type="button" class="t-label self-start text-copper-text hover:text-copper" x-show="$wire.form.half_day_if_checkout_before" x-cloak x-on:click="$wire.set('form.half_day_if_checkout_before', '')">{{ __('Clear this time') }}</button>
                    </div>
                    <div class="flex items-end">
                        <x-form.checkbox
                            name="form.mark_late"
                            :label="__('Mark Late')"
                            :helper="__('Off: a late first in is still Present.')"
                            wire:model="form.mark_late"
                        />
                    </div>
                </div>
            </x-card>

            @if ($showLocation)
            <x-card :lift="false" :title="__('Privacy')" tone="raised" accent="stone" dusk="location-privacy">
                <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                    <x-form.field
                        name="form.keep_location_days" type="number" inputmode="numeric"
                        :min="$bounds['keep_location_days'][0]" :max="$bounds['keep_location_days'][1]"
                        :label="__('Keep location for (days)')" required
                        :helper="__('After this the map position of each in and out is wiped. The times, phone and IP stay.')"
                        wire:model="form.keep_location_days"
                    />
                </div>
            </x-card>
            @endif

            <div class="flex flex-col sm:flex-row sm:justify-end">
                <x-button type="submit" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save settings') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </form>

        {{-- How it works, with the numbers as typed (before saving too). --}}
        <aside class="lg:col-span-4">
            <x-card :lift="false" :title="__('How it works')" tone="raised" accent="ink" class="lg:sticky lg:top-24">
                <ol class="flex flex-col gap-4 text-body leading-6 text-ink-soft" x-data data-how="{{ $method }}">
                    @if ($showFace)
                        <li>
                            <span class="t-overline block text-ink-muted">{{ __('Set up Face Desk') }}</span>
                            {{ __('Install Face Desk on the office computer, sign in, and approve it on Staff → Face attendance desks. Register each staff member’s face on it once.') }}
                        </li>
                        <li>
                            <span class="t-overline block text-ink-muted">{{ __('Each staff member') }}</span>
                            {{ __('Looks into the camera and blinks twice. The face is matched on the server and the name and Face ID show on the screen.') }}
                        </li>
                        <li>
                            <span class="t-overline block text-ink-muted">{{ __('Check-in and check-out') }}</span>
                            <span x-text="@js(__('The first scan of the day is the check-in. A scan :min minutes or more later is the check-out.')).replace(':min', $wire.form.face_out_gap_minutes || '?')"></span>
                        </li>
                    @endif
                    @if ($showLocation)
                        <li>
                            <span class="t-overline block text-ink-muted">{{ $showFace ? __('App: in') : __('In') }}</span>
                            <span x-text="@js(__('Within :m metres of the school.')).replace(':m', $wire.form.allowed_distance_m || '?')"></span>
                        </li>
                        <li>
                            <span class="t-overline block text-ink-muted">{{ $showFace ? __('App: out') : __('Out') }}</span>
                            <span x-text="@js(__('Beyond :m metres, for :min minutes.')).replace(':m', (parseInt($wire.form.allowed_distance_m) || 0) + (parseInt($wire.form.exit_buffer_m) || 0)).replace(':min', $wire.form.out_after_minutes || '?')"></span>
                        </li>
                    @endif
                    @if ($method === 'both')
                        <li>
                            <span class="t-overline block text-ink-muted">{{ __('Face is final') }}</span>
                            {{ __('The day is made from face scans only. The app’s ins and outs are kept in the In / out list but never change the day. No face scan: the day stays unmarked.') }}
                        </li>
                    @elseif ($method === 'location')
                        <li>
                            <span class="t-overline block text-ink-muted">{{ __('Check-in and check-out') }}</span>
                            {{ __('The first in of the day is the check-in, the last out the check-out. Every in and out is kept in the In / out log.') }}
                        </li>
                    @endif
                    <li>
                        <span class="t-overline block text-ink-muted">{{ __('Marked by hand wins') }}</span>
                        {{ __('A day marked on the staff register is never changed by the app or a face scan.') }}
                    </li>
                    @if ($showLocation)
                        <li>
                            <span class="t-overline block text-ink-muted">{{ __('Weak or fake GPS') }}</span>
                            {{ __('A reading less accurate than :m metres, or from a fake-location app, is refused and logged.', ['m' => $maxAccuracy]) }}
                        </li>
                    @endif
                </ol>
            </x-card>
        </aside>
    </div>
</div>
