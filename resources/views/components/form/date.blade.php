@props([
    'name',
    'label',
    'value' => null,
    'helper' => null,
    'required' => false,
    'range' => 'any',
    'min' => null,
    'max' => null,
    // Days the school is shut, painted in the calendar: Y-m-d => reason.
    // They stay pickable - a closed day can still be looked at.
    'closed' => [],
    'closedSundays' => false,
])

@php
    /*
     | Mandatory component (PROJECT_PLAN.md 13.5): dd/MM/yyyy to the user,
     | Y-m-d to the server.
     |
     | `range` is the important prop, and the default is deliberately the
     | permissive one so that every restriction is a decision someone made:
     |
     |   past      - today or earlier. Anything that has already happened:
     |               date of birth, a TC issued by another school, a signature.
     |               A future date here is always a typo or a lie.
     |   future    - today or later. Due dates, exam dates, event dates.
     |   recent    - within the last year. Backdated entry that should not
     |               reach into a closed session by accident.
     |   session   - a year back to a year ahead. Admission dates, where
     |               recording next April's intake today is normal.
     |   lifetime  - 100 years back to today. Date of birth, where 1823 is a
     |               typo but 1998 is a parent.
     |   any       - unbounded.
     |
     | An explicit `min` or `max` always wins over `range`.
     */
    $today = now()->toDateString();

    $bounds = match ($range) {
        'past' => ['min' => null, 'max' => $today],
        'future' => ['min' => $today, 'max' => null],
        'recent' => ['min' => now()->subYear()->toDateString(), 'max' => $today],
        'session' => ['min' => now()->subYear()->toDateString(), 'max' => now()->addYear()->toDateString()],
        'lifetime' => ['min' => now()->subYears(100)->toDateString(), 'max' => $today],
        default => ['min' => null, 'max' => null],
    };

    $resolvedMin = $min ?? $bounds['min'];
    $resolvedMax = $max ?? $bounds['max'];

    $hasError = $errors->has($name);
@endphp

<div
    class="flex w-full flex-col gap-2"
    x-data="datePicker({ value: @js((string) $value), min: @js($resolvedMin), max: @js($resolvedMax), closed: @js((object) $closed), closedSundays: @js((bool) $closedSundays), sundayLabel: @js(__('Sunday — holiday')) })"
    @keydown.escape.window="close()"
    @click.outside="close()"
>
    <label for="{{ $name }}-display" class="t-overline text-ink-muted">
        {{ $label }}
        @if ($required)<span class="text-error" aria-hidden="true">*</span>@endif
    </label>

    <div class="relative">
        <div
            class="u-underline flex items-center gap-2 border-b transition-colors"
            :class="error || @js($hasError) ? 'border-error' : 'border-line-strong'"
        >
            {{-- Typing is the fast path. A clerk on their fortieth admission
                 will never reach for the calendar. --}}
            <input
                id="{{ $name }}-display"
                x-ref="field"
                type="text"
                inputmode="numeric"
                autocomplete="off"
                maxlength="10"
                placeholder="dd/mm/yyyy"
                :value="text"
                @input="onType($event)"
                @blur="commit()"
                @keydown.enter.prevent="commit(); close()"
                @if ($required) required @endif
                :aria-invalid="error ? 'true' : null"
                class="u-input border-0"
            />

            <button
                type="button"
                @click="toggle()"
                :aria-expanded="open"
                aria-haspopup="dialog"
                aria-label="{{ __('Open calendar') }}"
                class="shrink-0 p-2 text-ink-muted hover:text-ink"
            >
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.25" class="h-4 w-4" aria-hidden="true">
                    <rect x="1.5" y="3" width="13" height="11.5" />
                    <path d="M1.5 6.5h13M5 1.5V4M11 1.5V4" />
                </svg>
            </button>
        </div>

        {{-- Popover. Separation is a border, not a shadow (ADR-016). On a phone
             it sits under the field and the page scrolls to it normally. --}}
        <div
            x-show="open"
            x-cloak
            x-transition.opacity.duration.100ms
            role="dialog"
            aria-modal="false"
            aria-label="{{ __('Choose a date') }}"
            class="absolute top-full left-0 z-40 mt-2 w-[21.5rem] max-w-[calc(100vw-2rem)] border border-line-strong bg-surface-raised p-4"
        >
            <div class="flex items-center gap-2">
                {{-- :value + @change rather than x-model: x-model reads the
                     select before x-for has rendered its options, so it snaps
                     back to the first month. --}}
                <select
                    :value="viewMonth"
                    @change="viewMonth = Number($event.target.value)"
                    aria-label="{{ __('Month') }}"
                    class="u-input u-select min-w-0 flex-1 py-1 text-body font-normal"
                >
                    <template x-for="(month, index) in months" :key="month">
                        <option :value="index" :selected="index === viewMonth" x-text="month"></option>
                    </template>
                </select>

                <select
                    :value="viewYear"
                    @change="viewYear = Number($event.target.value)"
                    aria-label="{{ __('Year') }}"
                    class="u-input u-select w-20 shrink-0 py-1 text-body font-normal"
                >
                    <template x-for="year in years" :key="year">
                        <option :value="year" :selected="year === viewYear" x-text="year"></option>
                    </template>
                </select>

                <button type="button" @click="shiftMonth(-1)" aria-label="{{ __('Previous month') }}"
                        class="shrink-0 border border-line px-2 py-1.5 text-ink-muted hover:bg-surface-sunk hover:text-ink">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5"><path d="M10 3 5 8l5 5"/></svg>
                </button>
                <button type="button" @click="shiftMonth(1)" aria-label="{{ __('Next month') }}"
                        class="shrink-0 border border-line px-2 py-1.5 text-ink-muted hover:bg-surface-sunk hover:text-ink">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5"><path d="M6 3l5 5-5 5"/></svg>
                </button>
            </div>

            <div class="mt-4 grid grid-cols-7 gap-y-1">
                <template x-for="weekday in weekdays" :key="weekday">
                    <span class="t-overline grid h-8 place-items-center text-ink-muted" x-text="weekday"></span>
                </template>

                <template x-for="(day, index) in days" :key="index">
                    <div class="grid place-items-center">
                        <template x-if="day === null"><span></span></template>
                        <template x-if="day !== null">
                            <button
                                type="button"
                                @click="select(day)"
                                :disabled="isDisabled(day)"
                                :aria-current="isToday(day) ? 'date' : null"
                                :title="closedLabel(day) || null"
                                class="grid h-9 w-9 place-items-center text-body transition-colors"
                                :class="{
                                    'bg-copper text-ink-invert font-medium': isSelected(day),
                                    'text-ink hover:bg-surface-sunk': ! isSelected(day) && ! isDisabled(day) && ! closedLabel(day),
                                    'bg-error-fill text-error hover:bg-surface-sunk': ! isSelected(day) && ! isDisabled(day) && closedLabel(day),
                                    'text-line-strong cursor-not-allowed line-through': isDisabled(day),
                                    'ring-1 ring-copper ring-inset': isToday(day) && ! isSelected(day),
                                }"
                                x-text="day"
                            ></button>
                        </template>
                    </div>
                </template>
            </div>

            <div class="mt-3 flex items-center justify-between border-t border-line-soft pt-3">
                <button type="button" @click="clear()" class="t-overline text-ink-muted hover:text-ink">{{ __('Clear') }}</button>
                <button
                    type="button"
                    @click="today()"
                    :disabled="todayBlocked"
                    :class="todayBlocked ? 'text-line-strong cursor-not-allowed' : 'text-copper-text hover:text-copper'"
                    class="t-overline"
                >{{ __('Today') }}</button>
            </div>
        </div>
    </div>

    {{-- The value the server actually receives. --}}
    {{-- wire:model does not render a value attribute server-side, so the
         initial value is passed in explicitly and echoed here. --}}
    <input type="hidden" x-ref="hidden" id="{{ $name }}" name="{{ $name }}" value="{{ $value }}" {{ $attributes }} />

    {{-- Client-side message first (it is more specific), server error after. --}}
    <p x-show="error" x-cloak x-text="error" class="font-mono text-sm leading-4 tracking-[0.06em] text-error"></p>

    @if ($helper && ! $hasError)
        <p x-show="! error" class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</div>
