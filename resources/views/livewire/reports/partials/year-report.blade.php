{{--
    The year summary: the session's months (April to March - the financial
    year) across, one row a section, a student or a staff member down. Every
    cell is that month's attendance, shaded by band with the number printed.

      - a bar chart of the months on top, for the shape of the year;
      - a table on a wide screen (lg+), cards with a 12-month strip below that,
        so a phone never scrolls sideways;
      - every-section rows open that section's students (drill in).

    Needs $isStaff, the ReportsTheYear::yearData() keys, and for students
    $scope and $targets.
--}}
@use('App\Support\Attendance\AttendanceStatus')
@php
    $threshold = AttendanceStatus::THRESHOLD;
    $bySection = ! $isStaff && $scope === 'all';
    $months = $year['months'];
    $tile = 'u-lift u-art u-sheen u-sheen-bright max-sm:gap-3 max-sm:px-4 max-sm:py-4';
    $who = $bySection ? __('Section') : ($isStaff ? __('Staff member') : __('Student'));
    $wholeLabel = $bySection ? __('Whole school') : ($isStaff ? __('All staff') : __('Whole section'));
    $monthShort = fn ($m) => $m['start']->translatedFormat('M');
@endphp

{{-- Which year, and whose. --}}
<section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-3 sm:p-5 lg:flex-row lg:items-end lg:gap-6" aria-label="{{ __('What to show') }}">
    @unless ($isStaff)
        {{-- Keyed on the value: a drill-in from a card changes it server-side. --}}
        <div class="w-full lg:w-[26rem]" wire:key="scope-{{ $scope }}">
            <x-form.class-section
                property="scope"
                :options="$targets"
                :value="$scope"
                :specials="['all' => __('Every section')]"
            />
        </div>
        @if ($scope !== 'all')
            <x-button variant="ghost" size="sm" class="w-full sm:w-fit" wire:click="setScope('all')">‹ {{ __('Every section') }}</x-button>
        @endif
    @endunless

    <div class="flex flex-col gap-0.5 lg:ml-auto lg:text-right">
        <p class="t-overline text-ink-muted">{{ __('Session') }} {{ $yearName }}</p>
        <p class="text-body font-medium text-ink">{{ $yearSpan }}</p>
        <p class="text-sm text-ink-muted">{{ __('Another year? Switch the session at the top of the page.') }}</p>
    </div>
</section>

{{-- The year in four numbers. Each opens what it counts ($yearCardLinks):
     the rows lowest first, the latest month's calendar, the rows filtered to
     the absent or to those below the line. --}}
<section class="grid grid-cols-2 gap-3 sm:gap-6 xl:grid-cols-4" aria-label="{{ __('The year in numbers') }}">
    <x-stat :class="$tile" accent="copper" icon="check" :label="__('Year average')" :value="$yearAverage !== null ? number_format($yearAverage, 1).'%' : '—'" :progress="$yearAverage !== null ? (int) $yearAverage : null" :meta="__('Over the days marked')"
        :note="__('Share of marked days present this session so far.')" :href="$yearCardLinks['average']" />
    <x-stat :class="$tile" accent="amber" icon="sessions" :label="__('Working days')" :value="$yearWorking" :meta="__('This session so far')" :index="1"
        :note="__('School days this session, Sundays and holidays left out.')" :href="$yearCardLinks['working']" />
    {{-- These two narrow the rows below (low=1 / absent=1); the outline
         follows the list's own "Below" and "Absent" switches as they are
         flipped, since both read the same $wire property. --}}
    <x-stat :class="$tile" accent="stone" icon="leave" :label="__('Absences')" :value="number_format($yearAbsences)" :meta="__('Days marked absent, all told')"
        :note="$bySection ? __('Absent days added up. Opens sections with an absence.') : ($isStaff ? __('Absent days added up. Opens staff with an absence.') : __('Absent days added up. Opens students with an absence.'))"
        :href="$yearCardLinks['absences']" x-data x-bind:class="$wire.absentOnly ? 'outline-2 outline-offset-2 outline-copper' : ''" x-bind:aria-current="$wire.absentOnly ? 'true' : null" />
    <x-stat :class="$tile" accent="ink" :icon="$isStaff ? 'staff' : ($bySection ? 'sections' : 'students')" :label="__('Below :n%', ['n' => $threshold])" :value="$yearLowCount"
        :meta="$yearLowCount ? ($bySection ? __('Sections for the year') : __('For the year so far')) : __('Nobody below the line')" :status="$yearLowCount ? 'warn' : null"
        :note="$bySection ? __('Sections present on fewer than :n% of marked days.', ['n' => $threshold]) : ($isStaff ? __('Staff present on fewer than :n% of marked days.', ['n' => $threshold]) : __('Students present on fewer than :n% of marked days.', ['n' => $threshold]))"
        :href="$yearCardLinks['low']" x-data x-bind:class="$wire.lowOnly ? 'outline-2 outline-offset-2 outline-copper' : ''" x-bind:aria-current="$wire.lowOnly ? 'true' : null" />
</section>

{{-- The shape of the year: one bar a month. A white card with its title
     inside; amber, as the controls card above is copper. On a phone it gives
     back part of its side padding so twelve bars keep their width. --}}
<x-card :title="__('Month by month').' · '.$wholeLabel" tone="raised" accent="amber" aria-label="{{ __('Month by month') }}">
<div class="flex flex-col gap-4 max-sm:-mx-2">
    <p class="-mt-2 text-sm text-ink-muted">{{ __('Bars below :n% are red', ['n' => $threshold]) }}</p>

    <div class="relative flex h-40 items-end gap-1 border-b border-line sm:h-48 sm:gap-2">
        {{-- The line that matters. --}}
        <span class="pointer-events-none absolute inset-x-0 border-t border-dashed border-error/50" style="bottom: {{ $threshold }}%" aria-hidden="true"></span>

        @foreach ($months as $m)
            @php
                $cell = $year['totals'][$m['key']];
                $pct = $cell['percent'];
                $low = AttendanceStatus::isLow($pct);
                $said = $pct !== null ? number_format($pct, 1).'%' : ($m['future'] ? __('Still to come') : __('Not marked'));
            @endphp
            <div
                class="group relative flex h-full min-w-0 flex-1 items-end justify-center outline-none"
                tabindex="0"
                aria-label="{{ $m['start']->translatedFormat('F Y') }}: {{ $said }}"
            >
                @if ($pct !== null)
                    <div
                        @class([
                            'u-grow-y w-full max-w-12',
                            'bg-copper/70 group-hover:bg-copper group-focus-visible:bg-copper' => ! $low,
                            'bg-error/70 group-hover:bg-error group-focus-visible:bg-error' => $low,
                        ])
                        style="height: {{ $pct }}%; --i: {{ $loop->index }}"
                    ></div>
                    <span class="u-fade-in t-num absolute text-sm font-medium text-ink sm:text-sm" style="bottom: calc({{ $pct }}% + 4px); --i: {{ $loop->index }}" aria-hidden="true">{{ round($pct) }}</span>
                @else
                    <span class="t-num absolute bottom-1 text-sm text-ink-muted" aria-hidden="true">—</span>
                @endif

                {{-- The end months pin their tip to the chart's edge, so it never pushes past the screen. --}}
                @php
                    $edge = match (true) {
                        $loop->index < 3 => 'left: 0; transform: none;',
                        $loop->remaining < 3 => 'left: auto; right: 0; transform: none;',
                        default => '',
                    };
                @endphp
                <span class="u-tip absolute left-1/2 z-10 flex flex-col items-start bg-surface-dark px-3 py-2 whitespace-nowrap" style="bottom: calc({{ $pct ?? 0 }}% + 22px); {{ $edge }}" aria-hidden="true">
                    <span class="t-num text-sm font-medium text-on-dark">{{ $said }}</span>
                    <span class="text-sm text-on-dark-muted">{{ $m['start']->translatedFormat('F Y') }} · {{ trans_choice('{0}no working days|{1}1 working day|[2,*]:count working days', $m['working'], ['count' => $m['working']]) }}</span>
                    @if ($cell['absent'])
                        <span class="text-sm text-on-dark-muted">{{ trans_choice('{1}1 absence|[2,*]:count absences', $cell['absent'], ['count' => $cell['absent']]) }}</span>
                    @endif
                </span>
            </div>
        @endforeach
    </div>

    <div class="-mt-2 flex gap-1 sm:gap-2" aria-hidden="true">
        @foreach ($months as $m)
            <span class="min-w-0 flex-1 text-center">
                <span class="t-overline block text-sm text-ink-muted sm:text-sm">{{ $monthShort($m) }}</span>
                <span class="t-num hidden text-sm text-ink-muted sm:block">{{ $m['future'] ? '' : $m['working'].'d' }}</span>
            </span>
        @endforeach
    </div>
</div>
</x-card>

@if ($year['rows'] === [])
    <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
        <p class="t-overline text-ink-muted">{{ __('Nobody to show') }}</p>
        <p class="text-body leading-6 text-ink-soft">{{ $isStaff ? __('Nobody is on the staff roll this session.') : __('No section has students on the roll this session.') }}</p>
    </div>
@else
    {{-- The rows are one white card: find and filter, the key, then the table
         (wide) or a card each (narrow). Copper: the chart card above is amber.
         On a phone the card gives back half its side padding, so each row's
         twelve-month strip keeps room for its numbers. --}}
    <x-card tone="raised" accent="copper">
    <div
        class="flex flex-col gap-4 max-sm:-mx-3"
        x-data="{
            q: '',
            // Entangled with the URL, so a stat card opens the rows filtered.
            lowOnly: $wire.entangle('lowOnly'),
            absentOnly: $wire.entangle('absentOnly'),
            shows(hay, low, absent) {
                return (! this.lowOnly || low) && (! this.absentOnly || absent) && hay.includes(this.q.trim().toLowerCase());
            },
            get none() {
                const q = this.q, lowOnly = this.lowOnly, absentOnly = this.absentOnly;
                return [...this.$root.querySelectorAll('ol [data-hay]')]
                    .every((el) => ! this.shows(el.dataset.hay, el.dataset.low === '1', el.dataset.absent === '1'));
            },
        }"
    >
        {{-- Find, filter, order. --}}
        <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:gap-3">
            <label class="flex w-full flex-col gap-1 sm:w-64">
                <span class="t-overline hidden text-ink-muted sm:block">{{ __('Find') }}</span>
                <input type="search" x-model="q" placeholder="{{ $bySection ? __('Find a class or section') : __('Find by name or number') }}" aria-label="{{ __('Find') }}" class="u-input" />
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
                    <span class="t-num">{{ $yearLowCount }}</span>
                </button>

                <button
                    type="button"
                    x-on:click="absentOnly = ! absentOnly"
                    :aria-pressed="absentOnly"
                    :class="absentOnly ? 'border-copper bg-copper text-ink-invert' : 'border-line-strong text-ink hover:border-copper hover:bg-surface-tint'"
                    class="t-label flex h-11 items-center justify-center gap-1.5 border px-3 text-sm whitespace-nowrap transition-colors duration-200"
                >
                    {{ __('Absent') }}
                    <span class="t-num">{{ $yearAbsentCount }}</span>
                </button>

                <div class="col-span-2 sm:w-44">
                    <x-form.select
                        name="sort"
                        :label="__('Order')"
                        hide-label
                        :options="['roll' => $bySection ? __('Class order') : ($isStaff ? __('By name') : __('By roll number')), 'name' => __('A to Z'), 'lowest' => __('Lowest first')]"
                        keyed
                        required
                        wire:model.live="sort"
                    />
                </div>
            </div>
        </div>

        {{-- What the shades mean. --}}
        <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-sm text-ink-soft" aria-label="{{ __('Key') }}">
            <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 border border-success/40 bg-success-fill"></span>{{ __('90% and up') }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 border border-warning/40 bg-warning-fill"></span>{{ __(':n–89%', ['n' => $threshold]) }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 border border-error/40 bg-error-fill"></span>{{ __('Below :n%', ['n' => $threshold]) }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 border border-line bg-surface"></span>{{ __('Not marked or still to come') }}</span>
            @if ($bySection)
                <span class="text-ink-muted">· {{ __('Open a section to see its students.') }}</span>
            @endif
        </div>

        {{-- Wide screens: the table, running to the card's side edges. No
             bottom pull: the "nothing matches" line can follow it. --}}
        <div class="-mx-6 hidden overflow-x-auto lg:block" wire:loading.class="opacity-60">
            <table class="w-full border-collapse text-sm">
                <thead>
                    <tr class="bg-surface-sunk">
                        <th class="t-overline sticky left-0 z-10 min-w-56 border-r border-line bg-surface-sunk px-6 py-2 text-left font-medium text-ink-muted">{{ $who }}</th>
                        @foreach ($months as $m)
                            <th class="min-w-12 px-0.5 py-2 text-center font-normal" title="{{ $m['start']->translatedFormat('F Y') }}">
                                <span class="t-overline block text-sm text-ink">{{ $monthShort($m) }}</span>
                                <span class="t-num block text-sm text-ink-muted">{{ $m['future'] ? '—' : $m['working'].'d' }}</span>
                            </th>
                        @endforeach
                        <th class="t-overline border-l border-line px-3 py-2 text-right font-medium text-ink-muted">{{ __('Year') }}</th>
                        <th class="t-overline px-6 py-2 text-right font-medium text-ink-muted">{{ __('Absent') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($yearRows as $row)
                        @php
                            $low = AttendanceStatus::isLow($row['year']['percent']);
                            $hay = mb_strtolower(trim(($row['roll'] ?? '').' '.$row['name'].' '.$row['code']));
                            $absent = $row['year']['absent'] > 0;
                        @endphp
                        <tr
                            wire:key="yr-{{ $row['id'] }}"
                            x-show="shows(@js($hay), {{ $low ? 'true' : 'false' }}, {{ $absent ? 'true' : 'false' }})"
                            @class(['u-row border-b border-line-soft last:border-0', 'cursor-pointer' => $bySection])
                            @if ($bySection) wire:click="setScope('{{ $row['id'] }}')" @endif
                        >
                            <th scope="row" class="sticky left-0 z-10 min-w-56 border-r border-line bg-surface-raised px-6 py-2 text-left font-normal">
                                @if ($bySection)
                                    <button type="button" class="block truncate font-medium text-ink underline decoration-line-strong underline-offset-4 hover:decoration-copper" wire:click.stop="setScope('{{ $row['id'] }}')">{{ $row['name'] }}</button>
                                @else
                                    <span class="block truncate font-medium text-ink">
                                        @if ($row['roll'])<span class="t-num mr-1 text-sm text-ink-muted">{{ $row['roll'] }}.</span>@endif
                                        {{ $row['name'] }}
                                    </span>
                                @endif
                                <span class="t-num block text-sm text-ink-muted">{{ $row['code'] }}</span>
                            </th>
                            @foreach ($months as $m)
                                @php $cell = $row['months'][$m['key']]; @endphp
                                <td class="px-0.5 py-1 text-center">
                                    <span
                                        class="t-num flex h-9 items-center justify-center border text-sm {{ AttendanceStatus::bandClasses($cell['percent']) }} {{ $cell['percent'] === null ? 'border-line-soft' : '' }}"
                                        title="{{ $m['start']->translatedFormat('F Y') }}: {{ $cell['percent'] !== null ? number_format($cell['percent'], 1).'% · '.trans_choice('{1}1 day marked|[2,*]:count days marked', $cell['marked'], ['count' => $cell['marked']]).($cell['absent'] ? ' · '.trans_choice('{1}1 absent|[2,*]:count absent', $cell['absent'], ['count' => $cell['absent']]) : '') : ($m['future'] ? __('Still to come') : __('Not marked')) }}"
                                    >{{ $cell['percent'] !== null ? round($cell['percent']) : ($m['future'] ? '' : '—') }}</span>
                                </td>
                            @endforeach
                            <td class="border-l border-line-soft px-3 text-right whitespace-nowrap">
                                @if ($row['year']['percent'] !== null)
                                    <span @class(['t-num font-medium', 'text-ink' => ! $low, 'text-error' => $low])>{{ number_format($row['year']['percent'], 1) }}%</span>
                                    @if ($low)
                                        <span class="t-overline ml-1 bg-error-fill px-1 text-error">{{ __('Low') }}</span>
                                    @endif
                                @else
                                    <span class="text-ink-muted">—</span>
                                @endif
                            </td>
                            <td class="t-num px-6 text-right">
                                <span @class(['font-medium text-error' => $row['year']['absent'] > 0, 'text-ink-muted' => $row['year']['absent'] === 0])>{{ $row['year']['absent'] }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="border-t-2 border-line-strong bg-surface-sunk">
                        <th scope="row" class="t-overline sticky left-0 z-10 border-r border-line bg-surface-sunk px-6 py-3 text-left font-medium text-ink">{{ $wholeLabel }}</th>
                        @foreach ($months as $m)
                            @php $cell = $year['totals'][$m['key']]; @endphp
                            <td class="t-num px-0.5 py-3 text-center text-sm font-medium {{ AttendanceStatus::isLow($cell['percent']) ? 'text-error' : 'text-ink' }}">{{ $cell['percent'] !== null ? round($cell['percent']) : '' }}</td>
                        @endforeach
                        <td class="t-num border-l border-line px-3 py-3 text-right font-medium text-ink">{{ $year['total']['percent'] !== null ? number_format($year['total']['percent'], 1).'%' : '—' }}</td>
                        <td class="t-num px-6 py-3 text-right font-medium text-ink">{{ $year['total']['absent'] }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        {{-- Phones and tablets: a card each, the year as a strip of twelve. --}}
        <ol class="grid gap-3 sm:grid-cols-2 lg:hidden" wire:loading.class="opacity-60">
            @foreach ($yearRows as $row)
                @php
                    $pct = $row['year']['percent'];
                    $low = AttendanceStatus::isLow($pct);
                    $hay = mb_strtolower(trim(($row['roll'] ?? '').' '.$row['name'].' '.$row['code']));
                    $absent = $row['year']['absent'] > 0;
                @endphp
                <li
                    wire:key="yc-{{ $row['id'] }}"
                    data-hay="{{ $hay }}"
                    data-low="{{ $low ? '1' : '0' }}"
                    data-absent="{{ $absent ? '1' : '0' }}"
                    x-show="shows(@js($hay), {{ $low ? 'true' : 'false' }}, {{ $absent ? 'true' : 'false' }})"
                    @class([
                        'u-lift border border-line border-l-[3px] bg-surface-raised',
                        'border-l-error' => $low,
                        'border-l-copper' => ! $low && $pct !== null,
                        'border-l-line-strong' => $pct === null,
                    ])
                >
                    <{!! $bySection ? 'button type="button"' : 'div' !!}
                        @if ($bySection) wire:click="setScope('{{ $row['id'] }}')" @endif
                        class="u-sheen u-sheen-light flex w-full flex-col gap-3 p-4 text-left"
                    >
                        <span class="flex items-start gap-3">
                            @if ($row['roll'])
                                <span class="t-num flex h-9 min-w-9 shrink-0 items-center justify-center bg-surface-sunk px-1 text-sm text-ink-soft">{{ $row['roll'] }}</span>
                            @endif
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium text-ink">{{ $row['name'] }}</span>
                                <span class="t-num block text-sm text-ink-muted">{{ $row['code'] }}</span>
                            </span>
                            <span class="flex shrink-0 flex-col items-end gap-1">
                                @if ($pct !== null)
                                    <span @class(['t-num text-xl leading-none font-medium', 'text-ink' => ! $low, 'text-error' => $low])>{{ number_format($pct, 1) }}%</span>
                                    @if ($low)
                                        <span class="t-overline bg-error-fill px-1.5 text-error">{{ __('Low') }}</span>
                                    @else
                                        <span class="t-overline text-sm text-ink-muted">{{ __('Year') }}</span>
                                    @endif
                                @else
                                    <span class="text-sm text-ink-muted">{{ __('Not marked') }}</span>
                                @endif
                            </span>
                        </span>

                        @if ($pct !== null)
                            <span class="block h-1.5 w-full bg-surface-sunk" role="presentation">
                                <span @class(['u-grow-x block h-full', 'bg-copper' => ! $low, 'bg-error' => $low]) style="width: {{ $pct }}%; --i: {{ min($loop->index, 12) }}"></span>
                            </span>
                        @endif

                        {{-- Twelve months, the number printed in each. --}}
                        <span class="grid grid-cols-12 gap-[2px]">
                            @foreach ($months as $m)
                                @php $cell = $row['months'][$m['key']]; @endphp
                                <span
                                    class="flex h-11 min-w-0 flex-col items-center justify-center border {{ AttendanceStatus::bandClasses($cell['percent']) }} {{ $cell['percent'] === null ? 'border-line-soft' : '' }}"
                                    title="{{ $m['start']->translatedFormat('F Y') }}: {{ $cell['percent'] !== null ? number_format($cell['percent'], 1).'%' : ($m['future'] ? __('Still to come') : __('Not marked')) }}"
                                >
                                    <span class="t-overline text-sm leading-3 opacity-80">{{ mb_substr($monthShort($m), 0, 1) }}</span>
                                    <span class="t-num text-sm leading-4 font-medium">{{ $cell['percent'] !== null ? round($cell['percent']) : '·' }}</span>
                                </span>
                            @endforeach
                        </span>

                        <span class="flex items-center justify-between gap-2 text-sm text-ink-muted">
                            <span class="t-num">{{ trans_choice('{0}no days marked|{1}1 day marked|[2,*]:count days marked', $row['year']['marked'], ['count' => $row['year']['marked']]) }} · <span @class(['text-error' => $row['year']['absent'] > 0])>{{ trans_choice('{0}no absences|{1}1 absence|[2,*]:count absences', $row['year']['absent'], ['count' => $row['year']['absent']]) }}</span></span>
                            @if ($bySection)
                                <span class="t-label text-sm text-copper-text">{{ __('Open') }} ›</span>
                            @endif
                        </span>
                    </{!! $bySection ? 'button' : 'div' !!}>
                </li>
            @endforeach
        </ol>

        <p x-show="none" x-cloak class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-4 text-sm text-ink-soft">
            {{ __('Nothing matches. Clear the search or the filter.') }}
        </p>
    </div>
    </x-card>
@endif
