{{--
    The group's month as a calendar: each working day shaded by the share
    present, Sundays and holidays greyed with their reason. A tap on a day
    lists who was absent, late, on half day or on leave - the question the
    office actually asks ("who was missing on the 14th?").

    Every day's detail is rendered once and shown by Alpine, so tapping
    through the month never waits on the server.
--}}
@use('App\Support\Attendance\AttendanceStatus')
@php
    $threshold = \App\Support\Attendance\AttendanceStatus::THRESHOLD;
    $days = $calendar['days'];

    // Open on today when it is marked, else the last marked day.
    $start = null;
    foreach ($days as $i => $d) {
        if ($d['marked'] > 0 && ($start === null || ! $days[$start]['today'])) {
            $start = $i;
        }
    }

@endphp

<div
    class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-start"
    x-data="{
        picked: @js($start),
        pick(i) {
            this.picked = i;
            // On a phone the detail sits under the calendar: bring it up.
            if (window.matchMedia('(max-width: 1023px)').matches) {
                this.$nextTick(() => this.$refs.detail.scrollIntoView({ behavior: 'smooth', block: 'nearest' }));
            }
        },
    }"
    wire:key="calendar-{{ $isStaff ? 'staff' : $for }}-{{ $month }}"
>
    {{-- The calendar is the main card, copper; the picked day beside it is
         amber. On a phone the card gives back half its side padding, so seven
         day squares keep room for "100%". --}}
    <x-card tone="raised" accent="copper" aria-label="{{ __('Calendar') }}">
    <div class="flex flex-col gap-3 max-sm:-mx-3">
        <div class="grid grid-cols-7 gap-1 sm:gap-2" wire:loading.class="opacity-60">
            @foreach ([__('Mon'), __('Tue'), __('Wed'), __('Thu'), __('Fri'), __('Sat'), __('Sun')] as $wd)
                <span class="t-overline pb-1 text-center text-sm text-ink-muted sm:text-sm">
                    <span class="sm:hidden">{{ mb_substr($wd, 0, 1) }}</span><span class="hidden sm:inline">{{ $wd }}</span>
                </span>
            @endforeach

            @for ($i = 0; $i < $calendar['blanks']; $i++)
                <span aria-hidden="true"></span>
            @endfor

            @foreach ($days as $i => $d)
                @php $b = AttendanceStatus::band($d['percent']); @endphp
                @if ($d['closed'])
                    <button
                        type="button"
                        x-on:click="pick({{ $i }})"
                        :aria-pressed="picked === {{ $i }}"
                        :class="picked === {{ $i }} && 'outline-2 outline-offset-1 outline-ink'"
                        class="flex h-14 flex-col items-start justify-between bg-line-soft p-1.5 text-left text-ink-muted sm:h-20 sm:p-2"
                        title="{{ $d['label'] }} — {{ $d['closed'] }}"
                    >
                        <span class="t-num text-sm sm:text-sm">{{ $d['day'] }}</span>
                        <span class="t-overline hidden truncate text-sm sm:block">{{ str_starts_with($d['closed'], __('Sunday')) ? __('Sunday') : __('Holiday') }}</span>
                    </button>
                @else
                    <button
                        type="button"
                        x-on:click="pick({{ $i }})"
                        :aria-pressed="picked === {{ $i }}"
                        :class="picked === {{ $i }} && 'outline-2 outline-offset-1 outline-ink'"
                        @class([
                            'u-sheen u-sheen-light flex h-14 flex-col items-start justify-between border p-1.5 text-left transition-shadow duration-200 hover:shadow-md sm:h-20 sm:p-2',
                            AttendanceStatus::bandClasses($d['percent']) => $b,
                            'border-line bg-surface text-ink-muted' => ! $b && ! $d['future'],
                            'border-line-soft bg-surface text-ink-muted/60' => ! $b && $d['future'],
                            'ring-2 ring-copper ring-inset' => $d['today'],
                        ])
                        title="{{ $d['label'] }}{{ $d['percent'] !== null ? ' — '.number_format($d['percent'], 1).'%' : '' }}"
                    >
                        <span @class(['t-num text-sm sm:text-sm', 'font-medium text-ink' => $d['today']])>{{ $d['day'] }}</span>
                        @if ($d['percent'] !== null)
                            <span class="t-num text-sm leading-none font-medium sm:text-base">{{ round($d['percent']) }}<span class="text-sm sm:text-sm">%</span></span>
                        @elseif (! $d['future'])
                            <span class="text-sm leading-none sm:text-sm" aria-label="{{ __('Not marked') }}">—</span>
                        @endif
                    </button>
                @endif
            @endforeach
        </div>

        {{-- What the shades mean. --}}
        <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-sm text-ink-soft" aria-label="{{ __('Key') }}">
            <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 border border-success/40 bg-success-fill"></span>{{ __('90% and up') }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 border border-warning/40 bg-warning-fill"></span>{{ __(':n–89%', ['n' => $threshold]) }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 border border-error/40 bg-error-fill"></span>{{ __('Below :n%', ['n' => $threshold]) }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 bg-line-soft"></span>{{ __('Sunday or holiday') }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 border border-line bg-surface"></span>{{ __('Not marked') }}</span>
        </div>
    </div>
    </x-card>

    {{-- The picked day. --}}
    <aside x-ref="detail" class="u-lift scroll-mt-24 border border-line-soft border-t-[3px] border-t-amber bg-surface-raised" aria-live="polite">
        <p x-show="picked === null" class="px-4 py-6 text-sm text-ink-soft">{{ __('Tap a day to see who was away.') }}</p>

        @foreach ($days as $i => $d)
            <div x-show="picked === {{ $i }}" x-cloak class="flex flex-col gap-4 p-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="t-overline text-ink-muted">{{ $d['today'] ? __('Today') : __('Day') }}</p>
                        <p class="text-lg font-medium text-ink">{{ $d['label'] }}</p>
                    </div>
                    @if ($d['percent'] !== null)
                        <span class="t-num shrink-0 border px-2 py-1 text-lg leading-none font-medium {{ AttendanceStatus::bandClasses($d['percent']) }}">{{ number_format($d['percent'], 1) }}%</span>
                    @endif
                </div>

                @if ($d['closed'])
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-3 py-2 text-sm text-ink-soft">{{ $d['closed'] }}</p>
                @elseif ($d['future'])
                    <p class="text-sm text-ink-soft">{{ __('Still to come.') }}</p>
                @elseif ($d['marked'] === 0)
                    <p class="border-l-[3px] border-l-warning bg-warning-fill px-3 py-2 text-sm text-warning">{{ __('Nobody was marked on this day.') }}</p>
                @else
                    <p class="text-sm text-ink-soft">
                        {{ __(':present of :marked present', ['present' => $d['counts'][AttendanceStatus::PRESENT] ?? 0, 'marked' => $d['marked']]) }}
                    </p>

                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($codes as $code)
                            @if (($d['counts'][$code] ?? 0) > 0)
                                <span class="t-overline border px-2 py-1 {{ AttendanceStatus::chipClasses($code) }}">{{ AttendanceStatus::label($code) }} · {{ $d['counts'][$code] }}</span>
                            @endif
                        @endforeach
                    </div>

                    @php $away = array_filter($d['names']); @endphp
                    @if ($away === [])
                        <p class="border-l-[3px] border-l-success bg-success-fill px-3 py-2 text-sm text-success">{{ __('Everyone was present.') }}</p>
                    @else
                        <div class="flex flex-col gap-3">
                            @foreach ($away as $code => $names)
                                <div>
                                    <p class="t-overline mb-1 text-ink-muted">{{ AttendanceStatus::label($code) }} · {{ count($names) }}</p>
                                    <ul class="flex flex-col border-t border-line-soft">
                                        @foreach ($names as $name)
                                            <li class="flex items-center gap-2 border-b border-line-soft py-2 text-body text-ink">
                                                <span class="t-label inline-flex h-5 min-w-5 items-center justify-center border px-0.5 text-sm {{ AttendanceStatus::chipClasses($code) }}">{{ $code }}</span>
                                                {{ $name }}
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endforeach
                        </div>
                    @endif
                @endif
            </div>
        @endforeach
    </aside>
</div>
