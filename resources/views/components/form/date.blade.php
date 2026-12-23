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
    // A field's own words for a date out of range - why, and what to do -
    // in place of the plain "Cannot be earlier than ...".
    'earliestMessage' => null,
    'latestMessage' => null,
    // Label for a screen reader only, in a table cell (as on x-form.select).
    'hideLabel' => false,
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

    // What the calendar says, through __() so Settings -> Content can reword it.
    $words = [
        'weekdays' => [__('Mo'), __('Tu'), __('We'), __('Th'), __('Fr'), __('Sa'), __('Su')],
        'months' => [__('January'), __('February'), __('March'), __('April'), __('May'), __('June'),
            __('July'), __('August'), __('September'), __('October'), __('November'), __('December')],
        'format' => __('Enter the date as dd/mm/yyyy.'),
        'earliest' => $earliestMessage ?? __('Cannot be earlier than :date.'),
        'latest' => $latestMessage ?? __('Cannot be later than :date.'),
        'future' => __('This date cannot be in the future.'),
    ];
@endphp

<div
    class="flex w-full flex-col gap-2"
    x-data="datePicker({ value: @js((string) $value), min: @js($resolvedMin), max: @js($resolvedMax), closed: @js((object) $closed), closedSundays: @js((bool) $closedSundays), sundayLabel: @js(__('Sunday — holiday')), words: @js($words) })"
    @keydown.escape.window="close()"
    @click.outside="close()"
>
    <label for="{{ $name }}-display" @class(['t-overline text-ink-muted', 'sr-only' => $hideLabel])>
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
            <div class="relative flex items-center gap-2">
                {{-- Month and year are searchable lists, like every other
                     select in the app: a date of birth is a hundred years to
                     scroll, and typing "2014" is quicker. --}}
                <button
                    type="button"
                    @click="openPick('month')"
                    :aria-expanded="pick === 'month'"
                    aria-haspopup="listbox"
                    aria-label="{{ __('Month') }}"
                    class="u-input flex min-w-0 flex-1 items-center justify-between gap-2 py-1 text-left text-body font-normal"
                >
                    <span class="truncate" x-text="months[viewMonth]"></span>
                    <svg viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.5" class="h-2 w-3 shrink-0 text-ink-muted" aria-hidden="true"><path d="M1 1.5 6 6.5l5-5" /></svg>
                </button>

                <button
                    type="button"
                    @click="openPick('year')"
                    :aria-expanded="pick === 'year'"
                    aria-haspopup="listbox"
                    aria-label="{{ __('Year') }}"
                    class="u-input flex w-20 shrink-0 items-center justify-between gap-2 py-1 text-left text-body font-normal"
                >
                    <span class="t-num" x-text="viewYear"></span>
                    <svg viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.5" class="h-2 w-3 shrink-0 text-ink-muted" aria-hidden="true"><path d="M1 1.5 6 6.5l5-5" /></svg>
                </button>

                <div
                    x-show="pick"
                    x-cloak
                    class="absolute top-full right-0 left-0 z-50 mt-1 flex flex-col border border-line-strong bg-surface-raised"
                >
                    <div class="border-b border-line-soft p-2">
                        <input
                            x-ref="pickSearch"
                            x-model="pickQuery"
                            @input="pickActive = 0"
                            @keydown.arrow-down.prevent="movePick(1)"
                            @keydown.arrow-up.prevent="movePick(-1)"
                            @keydown.enter.prevent="choosePick()"
                            @keydown.escape.stop="closePick()"
                            type="text"
                            autocomplete="off"
                            :inputmode="pick === 'year' ? 'numeric' : 'text'"
                            placeholder="{{ __('Type to search') }}"
                            aria-label="{{ __('Search options') }}"
                            class="w-full border-0 bg-transparent px-1 py-1 text-body text-ink outline-none placeholder:text-line-strong"
                        />
                    </div>

                    <ul x-ref="pickList" role="listbox" class="max-h-56 overflow-y-auto py-1">
                        <template x-for="(option, index) in pickOptions" :key="option.value">
                            <li>
                                <button
                                    type="button"
                                    role="option"
                                    :aria-selected="option.value === pickCurrent()"
                                    :data-active="index === pickActive"
                                    @click="choosePick(option)"
                                    @mouseenter="pickActive = index"
                                    class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-body transition-colors"
                                    :class="{
                                        'bg-copper text-ink-invert': option.value === pickCurrent(),
                                        'bg-surface-sunk text-ink': option.value !== pickCurrent() && index === pickActive,
                                        'text-ink-soft': option.value !== pickCurrent() && index !== pickActive,
                                    }"
                                >
                                    <span x-text="option.label"></span>
                                    <span x-show="option.value === pickCurrent()" class="t-overline shrink-0" aria-hidden="true">&check;</span>
                                </button>
                            </li>
                        </template>

                        <template x-if="pickOptions.length === 0">
                            <li class="px-3 py-4 text-body text-ink-muted">
                                {{ __('Nothing matches') }} <span class="text-ink" x-text="'“' + pickQuery + '”'"></span>
                            </li>
                        </template>
                    </ul>
                </div>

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
