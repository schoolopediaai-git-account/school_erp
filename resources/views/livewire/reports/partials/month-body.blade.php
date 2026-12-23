{{--
    The month report under its controls: four numbers, then the chosen view.
    Needs $isStaff and the month data from ReportsTheMonth::monthData().
    Each number opens what it counts ($cardLinks): the calendar for the days,
    the people filtered to the absent or to those below the line.
--}}
@php $tile = 'u-lift u-art u-sheen u-sheen-bright max-sm:gap-3 max-sm:px-4 max-sm:py-4'; @endphp

{{-- The month in four numbers, two to a row on a phone. --}}
<section class="grid grid-cols-2 gap-3 sm:gap-6 xl:grid-cols-4" aria-label="{{ __('The month in numbers') }}">
    <x-stat :class="$tile" accent="copper" icon="check" :label="__('Average')" :value="$average !== null ? number_format($average, 1).'%' : '—'" :progress="$average !== null ? (int) $average : null" :meta="__('Over the days marked')"
        :note="$isStaff ? __('Share of marked days the staff were present this month.') : __('Share of marked days the students were present this month.')" :href="$cardLinks['average']" />
    <x-stat :class="$tile" accent="amber" icon="sessions" :label="__('Working days')" :value="$workingDays" :meta="__('So far, Sundays and holidays out')" :index="1"
        :note="__('School days this month up to today.')" :href="$cardLinks['working']" />
    {{-- These two narrow the list below (low=1 / absent=1); the outline
         follows the list's own "Below" and "Absent" switches as they are
         flipped, since both read the same $wire property. --}}
    <x-stat :class="$tile" accent="stone" icon="leave" :label="__('Absences')" :value="$absences" :meta="__('Days marked absent, all told')"
        :note="$isStaff ? __('Absent days of all staff added up. Opens staff with an absence.') : __('Absent days of all students added up. Opens students with an absence.')"
        :href="$cardLinks['absences']" x-data x-bind:class="$wire.absentOnly ? 'outline-2 outline-offset-2 outline-copper' : ''" x-bind:aria-current="$wire.absentOnly ? 'true' : null" />
    <x-stat :class="$tile" accent="ink" :icon="$isStaff ? 'staff' : 'students'" :label="__('Below :n%', ['n' => \App\Support\Attendance\AttendanceStatus::THRESHOLD])" :value="$lowCount" :meta="$lowCount ? ($isStaff ? __('Worth a word') : __('Worth a call home')) : __('Nobody below the line')" :status="$lowCount ? 'warn' : null"
        :note="$isStaff ? __('Staff present on fewer than :n% of marked days.', ['n' => \App\Support\Attendance\AttendanceStatus::THRESHOLD]) : __('Students present on fewer than :n% of marked days.', ['n' => \App\Support\Attendance\AttendanceStatus::THRESHOLD])"
        :href="$cardLinks['low']" x-data x-bind:class="$wire.lowOnly ? 'outline-2 outline-offset-2 outline-copper' : ''" x-bind:aria-current="$wire.lowOnly ? 'true' : null" />
</section>

@if ($register['rows'] === [])
    <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
        <p class="t-overline text-ink-muted">{{ __('Nobody on this register') }}</p>
        <p class="text-body leading-6 text-ink-soft">{{ $isStaff ? __('Nobody was on the staff roll this month.') : __('Choose a class and section with students on the roll.') }}</p>
    </div>
@elseif ($view === 'calendar')
    @include('livewire.reports.partials.month-calendar')
@elseif ($view === 'sheet')
    {{-- The wide matrix: a phone gets told where the friendlier views are. --}}
    <p class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-sm text-ink-soft sm:hidden">{{ __('The sheet is wide — People and Calendar read better on a phone.') }}</p>
    @include('livewire.reports.partials.register-matrix')
@else
    @include('livewire.reports.partials.month-people')
@endif
