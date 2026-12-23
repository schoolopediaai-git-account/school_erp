<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Student attendance reports')"
        :subtitle="__('Read-only. One section by the month, the whole year month by month, who is below the line, and how each section is doing. Marking happens on the attendance screen.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" wire:click="export">{{ __('Export to Excel') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    @include('livewire.reports.partials.report-tabs')

    @if ($report === 'month')
        {{-- ------------------------------------------------ month report --}}
        @include('livewire.reports.partials.month-controls', ['isStaff' => false])
        @include('livewire.reports.partials.month-body', ['isStaff' => false])
    @elseif ($report === 'year')
        {{-- ------------------------------------------------ year summary --}}
        @include('livewire.reports.partials.year-report', ['isStaff' => false])
    @else
        {{-- Both range reports read a from-to window. The same white card as
             the month and year controls. --}}
        <x-card :lift="false" tone="raised" accent="copper">
            <div class="flex flex-wrap items-end gap-4">
                <div class="w-full sm:w-44" wire:key="from-{{ $from }}">
                    <x-form.date name="from" :label="__('From')" :value="$from" range="past" wire:model.live="from" />
                </div>
                <div class="w-full sm:w-44" wire:key="to-{{ $to }}">
                    <x-form.date name="to" :label="__('To')" :value="$to" range="past" wire:model.live="to" />
                </div>
                @if ($report === 'defaulters')
                    <div class="w-full sm:w-44">
                        <x-form.select name="classId" :label="__('Class')" :options="$classes" keyed :placeholder="__('All classes')" wire:model.live="classId" />
                    </div>
                    <div class="w-full sm:w-44">
                        <x-form.select name="sectionId" :label="__('Section')" :options="$sections" keyed
                            :placeholder="$classId ? __('All sections') : __('Pick a class first')" :disabled="! $classId" wire:model.live="sectionId" />
                    </div>
                    <div class="w-full sm:w-36">
                        <x-form.select name="below" :label="__('Below')" :options="[60 => '60%', 65 => '65%', 70 => '70%', 75 => '75%', 80 => '80%', 85 => '85%', 90 => '90%']" keyed wire:model.live="below" />
                    </div>
                @endif
            </div>
        </x-card>
    @endif

    @if ($report === 'defaulters')
        {{-- ------------------------------------------------ defaulters --}}
        {{-- Amber: the window card above is copper. --}}
        <x-card tone="raised" accent="amber">
        @if ($defaulters->isEmpty())
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-success bg-success-fill px-6 py-6">
                <p class="t-overline text-success">{{ __('Nobody below :n%', ['n' => $below]) }}</p>
                <p class="text-body text-success">{{ __('Every student marked in this window is at or above the line.') }}</p>
            </div>
        @else
            <p class="mb-4 text-sm text-ink-muted">
                {{-- "Lowest first" only while it is. --}}
                @if ($defaultersBy === 'percent' && $defaultersDir === 'asc')
                    {{ trans_choice('{1}1 student is below :n%, lowest first.|[2,*]:count students are below :n%, lowest first.', $defaulters->count(), ['count' => $defaulters->count(), 'n' => $below]) }}
                @else
                    {{ trans_choice('{1}1 student is below :n%.|[2,*]:count students are below :n%.', $defaulters->count(), ['count' => $defaulters->count(), 'n' => $below]) }}
                @endif
            </p>
            {{-- From 768 up the table runs to the card's edges; below it the rows
                 stack into cards of their own and keep the card's padding. --}}
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[40rem] border-collapse text-body" data-stack>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <x-sort-header column="name" :label="__('Student')" :sort="$defaultersBy" :dir="$defaultersDir" class="px-6 py-3 text-ink-muted" />
                            <x-sort-header column="class" :label="__('Class')" :sort="$defaultersBy" :dir="$defaultersDir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="marked" :label="__('Days marked')" :sort="$defaultersBy" :dir="$defaultersDir" align="right" class="px-4 py-3 text-right text-ink-muted" />
                            <x-sort-header column="absent" :label="__('Absent')" :sort="$defaultersBy" :dir="$defaultersDir" align="right" class="px-4 py-3 text-right text-ink-muted" />
                            <x-sort-header column="percent" :label="__('Attendance')" :sort="$defaultersBy" :dir="$defaultersDir" class="px-6 py-3 text-ink-muted" />
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($defaulters as $row)
                            <tr wire:key="def-{{ $row['student']->id }}" class="u-row border-b border-line-soft last:border-0">
                                <td class="px-6 py-3" data-cell="identity">
                                    <span class="block font-medium text-ink">{{ $row['student']->fullName() }} <x-rte-badge :student="$row['student']" class="ml-1" /></span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $row['student']->admission_no }}</span>
                                </td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                                <td class="t-num px-4 py-3 text-right text-ink-soft" data-label="{{ __('Days marked') }}">{{ $row['marked'] }}</td>
                                <td class="t-num px-4 py-3 text-right font-medium text-error" data-label="{{ __('Absent') }}">{{ $row['counts']['A'] ?? 0 }}</td>
                                <td class="px-6 py-3" data-label="{{ __('Attendance') }}">
                                    <span class="flex items-center gap-3">
                                        <span class="h-1.5 w-24 bg-surface-sunk" role="presentation">
                                            <span class="u-grow-x block h-full bg-error" style="width: {{ $row['percent'] }}%; --i: {{ min($loop->index, 12) }}"></span>
                                        </span>
                                        <span class="t-num text-sm font-medium text-error">{{ number_format($row['percent'], 1) }}%</span>
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </x-card>
    @elseif ($report === 'summary')
        {{-- ------------------------------------------------ class summary --}}
        {{-- Amber: the window card above is copper. The table is the whole
             card, so from 768 up it runs to all three open edges. --}}
        <x-card tone="raised" accent="amber">
        <div class="overflow-x-auto md:-m-6">
            <table class="w-full min-w-[40rem] border-collapse text-body" data-stack>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('On roll') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Days marked') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Absences') }}</th>
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Attendance') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($summary as $row)
                        @php $low = $row['percent'] !== null && $row['percent'] < \App\Support\Attendance\AttendanceStatus::THRESHOLD; @endphp
                        <tr wire:key="sum-{{ $row['class']->id }}-{{ $row['section']?->id ?? 0 }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-3" data-cell="identity">
                                <span class="block font-medium text-ink">{{ $row['class']->code }}{{ $row['section'] ? ' / '.$row['section']->name : '' }}</span>
                                <span class="block text-sm text-ink-muted">{{ $row['class']->name }}</span>
                            </td>
                            <td class="t-num px-4 py-3 text-right text-ink-soft" data-label="{{ __('On roll') }}">{{ $row['roll'] }}</td>
                            <td class="t-num px-4 py-3 text-right text-ink-soft" data-label="{{ __('Days marked') }}">{{ $row['days'] }}</td>
                            <td class="t-num px-4 py-3 text-right" data-label="{{ __('Absences') }}">
                                <span @class(['font-medium text-error' => $row['absences'] > 0, 'text-ink-muted' => $row['absences'] === 0])>{{ $row['absences'] }}</span>
                            </td>
                            <td class="px-6 py-3" data-label="{{ __('Attendance') }}">
                                @if ($row['percent'] !== null)
                                    <span class="flex items-center gap-3">
                                        <span class="h-1.5 w-24 bg-surface-sunk" role="presentation">
                                            <span @class(['u-grow-x block h-full', 'bg-copper' => ! $low, 'bg-error' => $low]) style="width: {{ $row['percent'] }}%; --i: {{ min($loop->index, 12) }}"></span>
                                        </span>
                                        <span @class(['t-num text-sm font-medium', 'text-ink' => ! $low, 'text-error' => $low])>{{ number_format($row['percent'], 1) }}%</span>
                                    </span>
                                @else
                                    <span class="text-ink-muted">{{ __('Not marked') }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-6 py-6 text-ink-muted">{{ __('No section has students on the roll yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        </x-card>
    @endif
</div>
