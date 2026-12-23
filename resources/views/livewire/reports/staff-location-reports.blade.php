{{--
 | Reports -> Staff in / out (location) (StaffLocationReports): a tab per
 | report, one compact filter row, figures, then the header-filled table.
 | Below 768 each row is a card led by the staff member; 768-1023 the table
 | scrolls inside its card with that column pinned. Print opens the printable
 | view (paper, orientation, Print, PDF, Excel).
--}}
@php use App\Services\StaffLocationReportService as R; @endphp
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Staff in / out (location)')"
        :subtitle="__('What the staff app sent: every in and out, days closed without an out, and time spent outside school.')"
    >
        <x-slot:actions>
            @if ($count > 0)
                <x-button wire:click="printReport" variant="ghost" wire:loading.attr="disabled" wire:target="printReport" dusk="location-report-print">
                    <span wire:loading.remove wire:target="printReport">{{ __('Print / PDF / Excel') }}</span>
                    <span wire:loading wire:target="printReport">{{ __('Preparing…') }}</span>
                </x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @include('livewire.reports.partials.report-tabs')

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-end gap-4">
            <div class="w-full sm:w-44">
                <x-form.date name="from" :label="__('From')" :value="$from" range="any" :min="$bounds[0]" :max="$bounds[1]" required wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="to" :label="__('To')" :value="$to" range="any" :min="$bounds[0]" :max="$bounds[1]" required wire:model.live="to" />
            </div>
            <div class="w-full sm:w-64">
                <x-form.select name="staff" :label="__('Staff')" :options="$staffOptions" :placeholder="__('All staff')" wire:model.live="staff" dusk="location-report-staff" />
            </div>
            @if ($report === 'missing')
                <div class="w-full sm:w-44">
                    <x-form.select name="group" :label="__('Show')" :options="['day' => __('Day by day'), 'month' => __('Month by month')]" keyed wire:model.live="group" />
                </div>
            @endif
        </div>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-4 border-t border-line-soft pt-4">
            <p class="t-overline text-ink-muted" wire:loading.remove>
                {{ \Illuminate\Support\Carbon::parse($range['from'])->format('d/m/Y') }} – {{ \Illuminate\Support\Carbon::parse($range['to'])->format('d/m/Y') }}
            </p>
            <p class="t-overline text-ink-muted" wire:loading>{{ __('Searching…') }}</p>
            @if ($this->hasFilters())
                <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
            @endif
        </div>
    </x-card>

    {{-- ------------------------------------------------------------ figures --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @if ($report === 'log')
            {{-- The three smaller figures narrow the log below to what they
                 count (StaffLocationReportService::whereLogCard). --}}
            <x-stat :label="__('Ins and outs')" :value="number_format($summary['events'])" :note="__('Every in and out the staff app sent in these dates.')" accent="copper" :index="0" dusk="figure-events" />
            <x-stat :label="__('Not counted or refused')" :value="number_format($summary['ignored'] + $summary['refused'])" :meta="__(':n refused', ['n' => number_format($summary['refused'])])"
                :note="__('Ins and outs not used for attendance, or turned down.')"
                :click="'pickCard(\'not_counted\')'" :picked="$card === 'not_counted'" accent="amber" :index="1" dusk="card-not_counted" />
            <x-stat :label="__('Sent late')" :value="number_format($summary['sent_late'])" :meta="__('Phone was offline')"
                :note="__('Ins and outs that arrived later, once the phone was online.')"
                :click="'pickCard(\'sent_late\')'" :picked="$card === 'sent_late'" accent="stone" :index="2" dusk="card-sent_late" />
            <x-stat :label="__('Days with 2+ phones')" :value="number_format($summary['multi_device_days'])" :meta="__('One login, more than one phone')"
                :note="__('Days one staff login was used on two or more phones.')"
                :click="'pickCard(\'phones\')'" :picked="$card === 'phones'" accent="stone" :index="3" dusk="figure-multi" />
        @elseif ($report === 'missing')
            <x-stat :label="$group === 'month' ? __('Rows') : __('Days auto checked-out')" :value="number_format($count)"
                :note="$group === 'month' ? __('One row per staff member per month.') : __('Days closed by the automatic check-out, with no out.')" accent="copper" :index="0" />
            <x-stat :label="__('Staff')" :value="number_format($people)" :note="__('Staff with at least one such day.')" accent="amber" :index="1" />
        @else
            <x-stat :label="__('Days with time outside')" :value="number_format($count)" :note="__('Days someone went out of school and came back.')" accent="copper" :index="0" />
            <x-stat :label="__('Staff')" :value="number_format($people)" :note="__('Staff who went out at least once.')" accent="amber" :index="1" />
            <x-stat :label="__('Total time outside')" :value="R::minutesLabel($totalMinutes)" :note="__('All time spent outside school, added up.')" accent="stone" :index="2" />
        @endif
    </div>

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20" id="card-list">
        <x-card-filter-chip :label="$this->cardLabel()" class="mb-4" />

        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">{{ $title }}</p>
            <div class="w-32">
                <x-rows-per-page :options="$pageSizes" />
            </div>
        </div>

        @if ($count === 0)
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" dusk="location-report-empty">
                <p class="t-overline text-ink-muted">{{ __('Nothing to show') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @switch($this->cardLabel() ? 'card' : $report)
                        @case('card') {{ __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) }} @break
                        @case('missing') {{ __('No day in these dates was closed by the automatic check-out.') }} @break
                        @case('outside') {{ __('Nobody went out and came back in these dates.') }} @break
                        @default {{ __('No staff app sent an in or out in these dates. Pick wider dates, or check that Attendance by location is on.') }}
                    @endswitch
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                @if ($report === 'log')
                    <table class="w-full min-w-[66rem] border-collapse text-body" data-stack data-pin="1" data-report="log">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Staff') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Date and time') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('In / out') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Result') }}</th>
                                <th class="t-overline px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ __('Distance') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Phone') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('IP address') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Note') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $event)
                                @php $phones = $multi[R::dayKey($event)] ?? 0; @endphp
                                <tr wire:key="ev-{{ $event->id }}" class="u-row border-b border-line-soft align-top last:border-0" data-event="{{ $event->id }}">
                                    <td class="min-w-[11rem] px-4 py-3 md:px-6" data-cell="identity"><div>
                                        <span class="block font-medium text-ink">{{ $event->staff?->fullName() ?? '—' }}</span>
                                        <span class="t-num block text-sm text-ink-muted">{{ $event->staff?->employee_code }}</span></div>
                                    </td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('Date and time') }}"><div>
                                        {{ $event->event_time->format('d/m/Y H:i') }}
                                        @if ($event->sent_late)
                                            <span class="t-overline mt-1 block w-fit border border-warning px-1.5 py-0.5 text-warning">{{ __('Sent late') }}</span>
                                            <span class="block text-sm text-ink-muted">{{ __('Got :time', ['time' => $event->received_at?->format('d/m H:i')]) }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('In / out') }}"><div>
                                        {{ R::kindLabel($event->kind) }}
                                        @if ($event->source === \App\Models\StaffLocationEvent::SOURCE_APP_OPEN)
                                            <span class="block text-sm text-ink-muted">{{ __('App opened') }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="px-2.5 py-3" data-label="{{ __('Result') }}"><div>
                                        <span @class([
                                            'text-success' => $event->result === 'accepted',
                                            'text-ink-muted' => $event->result === 'ignored',
                                            'text-error' => $event->result === 'refused',
                                        ])>{{ R::resultLabel($event->result) }}</span>
                                        @if ($event->reason)
                                            <span class="block max-w-xs text-sm text-ink-muted">{{ $event->reason }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="t-num px-2.5 py-3 text-right whitespace-nowrap text-ink" data-label="{{ __('Distance') }}"><div>
                                        {{ $event->distance_m !== null ? __(':m m', ['m' => number_format($event->distance_m)]) : '—' }}
                                        @if ($event->accuracy_m !== null)
                                            <span class="block text-sm text-ink-muted">± {{ __(':m m', ['m' => rtrim(rtrim((string) $event->accuracy_m, '0'), '.')]) }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="px-2.5 py-3 text-sm text-ink-muted" data-label="{{ __('Phone') }}"><div>
                                        {{ R::phoneLabel($event) }}
                                        @if ($phones >= 2)
                                            <span class="t-overline mt-1 block w-fit border border-error px-1.5 py-0.5 text-error" data-multi-device>{{ __(':n phones this day', ['n' => $phones]) }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="t-num px-2.5 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('IP address') }}">{{ $event->ip_address ?? '—' }}</td>
                                    <td class="px-4 py-3 text-sm md:px-6" data-label="{{ __('Note') }}"><div>
                                        @if ($event->note)
                                            <span class="text-ink">{{ $event->note }}</span>
                                            <span class="block text-ink-muted">{{ $event->notedBy?->name }}</span>
                                        @else
                                            <span class="text-ink-muted">—</span>
                                        @endif</div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @elseif ($report === 'missing' && $group === 'month')
                    <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1" data-report="missing-month">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Staff') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Month') }}</th>
                                <th class="t-overline px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ __('Days') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Dates') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $i => $row)
                                <tr wire:key="mm-{{ $row['month'] }}-{{ $i }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="min-w-[11rem] px-4 py-3 md:px-6" data-cell="identity"><div>
                                        <span class="block font-medium text-ink">{{ $row['staff'] }}</span>
                                        <span class="t-num block text-sm text-ink-muted">{{ $row['code'] }}</span></div>
                                    </td>
                                    <td class="px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('Month') }}">{{ \Illuminate\Support\Carbon::parse($row['month'].'-01')->format('M Y') }}</td>
                                    <td class="t-num px-2.5 py-3 text-right text-ink" data-label="{{ __('Days') }}">{{ $row['days'] }}</td>
                                    <td class="t-num px-4 py-3 text-sm text-ink-muted md:px-6" data-label="{{ __('Dates') }}">{{ $row['dates'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @elseif ($report === 'missing')
                    <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1" data-report="missing-day">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Staff') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Date') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Status') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Check-in') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Check-out (auto)') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $i => $row)
                                <tr wire:key="md-{{ $row['date'] }}-{{ $i }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="min-w-[11rem] px-4 py-3 md:px-6" data-cell="identity"><div>
                                        <span class="block font-medium text-ink">{{ $row['staff'] }}</span>
                                        <span class="t-num block text-sm text-ink-muted">{{ $row['code'] }}</span></div>
                                    </td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('Date') }}">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d/m/Y') }}</td>
                                    <td class="px-2.5 py-3 text-ink" data-label="{{ __('Status') }}">{{ \App\Support\Attendance\AttendanceStatus::label($row['status']) }}</td>
                                    <td class="t-num px-2.5 py-3 text-ink" data-label="{{ __('Check-in') }}">{{ $row['check_in'] ?? '—' }}</td>
                                    <td class="t-num px-4 py-3 text-ink md:px-6" data-label="{{ __('Check-out (auto)') }}">{{ $row['check_out'] ?? '—' }} <span class="t-overline text-ink-muted">{{ __('Auto') }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1" data-report="outside">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Staff') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Date') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('First in') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Last out') }}</th>
                                <th class="t-overline px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ __('Times out') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Time outside') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $i => $row)
                                <tr wire:key="out-{{ $row['date'] }}-{{ $i }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="min-w-[11rem] px-4 py-3 md:px-6" data-cell="identity"><div>
                                        <span class="block font-medium text-ink">{{ $row['staff'] }}</span>
                                        <span class="t-num block text-sm text-ink-muted">{{ $row['code'] }}</span></div>
                                    </td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('Date') }}">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d/m/Y') }}</td>
                                    <td class="t-num px-2.5 py-3 text-ink" data-label="{{ __('First in') }}">{{ $row['first_in'] }}</td>
                                    <td class="t-num px-2.5 py-3 text-ink" data-label="{{ __('Last out') }}">{{ $row['last_out'] ?? '—' }}</td>
                                    <td class="t-num px-2.5 py-3 text-right text-ink" data-label="{{ __('Times out') }}">{{ $row['outs'] }}</td>
                                    <td class="t-num px-4 py-3 text-right font-medium text-ink md:px-6" data-label="{{ __('Time outside') }}">{{ R::minutesLabel($row['minutes']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>

            <div class="mt-4">
                {{ $rows->onEachSide(0)->links() }}
            </div>
        @endif
    </x-card>
</div>
