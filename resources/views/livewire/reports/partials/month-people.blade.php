{{--
    The month report as one card per person - the phone-first view. Each card
    carries the percentage, a bar, the counts and a strip of the month (a
    square a day); a tap opens that person's month as a small calendar.

    Search, the two filters and the open card all live in Alpine: nothing
    here asks the server anything. The order is server-side (in the URL), so
    a shared link opens in the same order; the filters are entangled with the
    URL too, so a stat card can open this list already filtered.
--}}
@use('App\Support\Attendance\AttendanceStatus')
@php
    $threshold = \App\Support\Attendance\AttendanceStatus::THRESHOLD;
    $countCols = [5 => 'grid-cols-5', 6 => 'grid-cols-6'][count($codes)] ?? 'grid-cols-5';
@endphp

<div
    class="flex flex-col gap-4"
    x-data="{
        q: '',
        lowOnly: $wire.entangle('lowOnly'),
        absentOnly: $wire.entangle('absentOnly'),
        open: null,
        shows(hay, low, absent) {
            return (! this.lowOnly || low) && (! this.absentOnly || absent) && hay.includes(this.q.trim().toLowerCase());
        },
        get none() {
            const q = this.q, lowOnly = this.lowOnly, absentOnly = this.absentOnly;
            return [...this.$root.querySelectorAll('[data-hay]')]
                .every((el) => ! this.shows(el.dataset.hay, el.dataset.low === '1', el.dataset.absent === '1'));
        },
    }"
>
    {{-- Find, filter, order: one row from sm up, stacked on a phone. --}}
    <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:gap-3">
        <label class="flex w-full flex-col gap-1 sm:w-64">
            <span class="t-overline hidden text-ink-muted sm:block">{{ __('Find') }}</span>
            <input type="search" x-model="q" placeholder="{{ __('Find by name or number') }}" aria-label="{{ __('Find by name or number') }}" class="u-input" />
        </label>

        <div class="grid grid-cols-2 gap-2 sm:flex sm:items-end">
            <button
                type="button"
                x-on:click="lowOnly = ! lowOnly"
                :aria-pressed="lowOnly"
                :class="lowOnly ? 'border-error bg-error text-ink-invert' : 'border-line-strong text-ink hover:border-error hover:bg-error-fill hover:text-error'"
                class="t-label flex h-11 items-center justify-center gap-1.5 border px-3 text-sm whitespace-nowrap transition-colors duration-200"
            >
                {{ __('Below :n%', ['n' => $threshold]) }}
                <span class="t-num">{{ $lowCount }}</span>
            </button>

            <button
                type="button"
                x-on:click="absentOnly = ! absentOnly"
                :aria-pressed="absentOnly"
                :class="absentOnly ? 'border-copper bg-copper text-ink-invert' : 'border-line-strong text-ink hover:border-copper hover:bg-surface-tint'"
                class="t-label flex h-11 items-center justify-center gap-1.5 border px-3 text-sm whitespace-nowrap transition-colors duration-200"
            >
                {{ __('Absent') }}
                <span class="t-num">{{ $absentCount }}</span>
            </button>

            <div class="col-span-2 sm:w-44">
                <x-form.select
                    name="sort"
                    :label="__('Order')"
                    hide-label
                    :options="['roll' => $isStaff ? __('By name') : __('By roll number'), 'name' => __('A to Z'), 'lowest' => __('Lowest first')]"
                    keyed
                    required
                    wire:model.live="sort"
                />
            </div>
        </div>
    </div>

    {{-- What a square in the strip means. --}}
    <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-sm text-ink-soft" aria-label="{{ __('Key') }}">
        @foreach ($codes as $code)
            <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 {{ AttendanceStatus::dotClass($code) }}"></span>{{ AttendanceStatus::label($code) }}</span>
        @endforeach
        <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 bg-line-soft"></span>{{ __('Sunday or holiday') }}</span>
        <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 border border-line bg-surface"></span>{{ __('Not marked') }}</span>
    </div>

    <ol class="grid gap-3 lg:grid-cols-2 2xl:grid-cols-3" wire:loading.class="opacity-60">
        @foreach ($people as $row)
            @php
                $low = $row['percent'] !== null && $row['percent'] < $threshold;
                $hay = mb_strtolower(trim(($row['roll'] ?? '').' '.$row['name'].' '.$row['code']));
                $absent = ($row['counts'][AttendanceStatus::ABSENT] ?? 0) > 0;
                $pid = 'p'.$row['id'];
            @endphp
            <li
                wire:key="person-{{ $row['id'] }}"
                data-hay="{{ $hay }}"
                data-low="{{ $low ? '1' : '0' }}"
                data-absent="{{ $absent ? '1' : '0' }}"
                x-show="shows(@js($hay), {{ $low ? 'true' : 'false' }}, {{ $absent ? 'true' : 'false' }})"
                @class([
                    'u-lift flex flex-col border border-line border-l-[3px] bg-surface-raised',
                    'border-l-error' => $low,
                    'border-l-copper' => ! $low && $row['percent'] !== null,
                    'border-l-line-strong' => $row['percent'] === null,
                ])
            >
                <button
                    type="button"
                    class="u-sheen u-sheen-light flex flex-col gap-3 p-4 text-left"
                    x-on:click="open = open === '{{ $pid }}' ? null : '{{ $pid }}'"
                    :aria-expanded="open === '{{ $pid }}'"
                    aria-controls="month-{{ $pid }}"
                >
                    {{-- Who, and the one number that matters. --}}
                    <span class="flex items-start gap-3">
                        @if ($row['roll'])
                            <span class="t-num flex h-9 min-w-9 shrink-0 items-center justify-center bg-surface-sunk px-1 text-sm text-ink-soft">{{ $row['roll'] }}</span>
                        @endif
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-medium text-ink">{{ $row['name'] }}</span>
                            <span class="t-num block text-sm text-ink-muted">{{ $row['code'] }}</span>
                        </span>
                        <span class="flex shrink-0 flex-col items-end gap-1">
                            @if ($row['percent'] !== null)
                                <span @class(['t-num text-xl leading-none font-medium', 'text-ink' => ! $low, 'text-error' => $low])>{{ number_format($row['percent'], 1) }}%</span>
                                @if ($low)
                                    <span class="t-overline bg-error-fill px-1.5 text-error">{{ __('Low') }}</span>
                                @else
                                    <span class="t-num text-sm text-ink-muted">{{ trans_choice('{1}1 day|[2,*]:count days', $row['marked'], ['count' => $row['marked']]) }}</span>
                                @endif
                            @else
                                <span class="text-sm text-ink-muted">{{ __('Not marked') }}</span>
                            @endif
                        </span>
                    </span>

                    @if ($row['percent'] !== null)
                        <span class="block h-1.5 w-full bg-surface-sunk" role="presentation">
                            <span @class(['u-grow-x block h-full', 'bg-copper' => ! $low, 'bg-error' => $low]) style="width: {{ $row['percent'] }}%; --i: {{ min($loop->index, 12) }}"></span>
                        </span>
                    @endif

                    {{-- The month, a square a day. --}}
                    <span class="flex h-4 w-full gap-[2px]" role="img" aria-label="{{ __('Day by day this month') }}">
                        @foreach ($register['days'] as $day)
                            @php $mark = $row['marks'][$day['date']->toDateString()] ?? null; @endphp
                            <span
                                @class([
                                    'min-w-0 flex-1',
                                    'bg-line-soft' => $day['closed'],
                                    AttendanceStatus::dotClass((string) $mark) => ! $day['closed'] && $mark,
                                    'border border-line bg-surface' => ! $day['closed'] && ! $mark,
                                    'opacity-40' => $day['future'],
                                ])
                                title="{{ $day['date']->translatedFormat('D j M') }} — {{ $day['closed'] ?: ($mark ? AttendanceStatus::label($mark) : __('Not marked')) }}"
                            ></span>
                        @endforeach
                    </span>

                    {{-- Counts: the letter and how many, every code in one row. --}}
                    <span class="grid {{ $countCols }} gap-1">
                        @foreach ($codes as $code)
                            @php $n = $row['counts'][$code] ?? 0; @endphp
                            <span
                                @class([
                                    'flex items-baseline justify-center gap-1 border px-1 py-1 text-sm',
                                    AttendanceStatus::chipClasses($code) => $n > 0,
                                    'border-line-soft text-ink-muted' => $n === 0,
                                ])
                                title="{{ AttendanceStatus::label($code) }}"
                            >
                                <span class="t-overline">{{ $code }}</span>
                                <span class="t-num font-medium">{{ $n }}</span>
                            </span>
                        @endforeach
                    </span>

                    <span class="t-label flex items-center gap-1 text-sm text-copper-text">
                        <span x-text="open === '{{ $pid }}' ? @js(__('Hide the month')) : @js(__('See the month'))">{{ __('See the month') }}</span>
                        <svg class="h-3 w-3 transition-transform duration-200" :class="open === '{{ $pid }}' && 'rotate-180'" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m3 4.5 3 3 3-3"/></svg>
                    </span>
                </button>

                {{-- The person's month as a calendar, Monday first. --}}
                <div id="month-{{ $pid }}" x-show="open === '{{ $pid }}'" x-collapse.duration.250ms x-cloak class="border-t border-line-soft px-4 pt-3 pb-4">
                    <div class="grid grid-cols-7 gap-1 text-center">
                        @foreach ([__('Mo'), __('Tu'), __('We'), __('Th'), __('Fr'), __('Sa'), __('Su')] as $wd)
                            <span class="t-overline pb-1 text-sm text-ink-muted">{{ $wd }}</span>
                        @endforeach
                        @for ($i = 0; $i < $calendar['blanks']; $i++)
                            <span></span>
                        @endfor
                        @foreach ($register['days'] as $day)
                            @php $mark = $row['marks'][$day['date']->toDateString()] ?? null; @endphp
                            <span
                                @class([
                                    'flex h-11 flex-col items-center justify-center border text-sm',
                                    'border-transparent bg-line-soft text-ink-muted' => $day['closed'],
                                    AttendanceStatus::chipClasses((string) $mark) => ! $day['closed'] && $mark,
                                    'border-line-soft text-ink-muted' => ! $day['closed'] && ! $mark,
                                    'opacity-40' => $day['future'],
                                ])
                                title="{{ $day['date']->translatedFormat('l j F') }} — {{ $day['closed'] ?: ($mark ? AttendanceStatus::label($mark) : __('Not marked')) }}"
                            >
                                <span class="t-num leading-4">{{ $day['date']->format('j') }}</span>
                                <span class="t-overline text-sm leading-3">{{ $day['closed'] ? '–' : ($mark ?? '·') }}</span>
                            </span>
                        @endforeach
                    </div>
                </div>
            </li>
        @endforeach
    </ol>

    <p x-show="none" x-cloak class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-4 text-sm text-ink-soft">
        {{ __('Nobody matches. Clear the search or the filter.') }}
    </p>
</div>
