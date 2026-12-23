{{--
 | Front desk -> Visitor report (VisitorReport). The filters, four figures
 | for the whole range (not the page on screen), then one line a visit:
 | photo, name, mobile, people, type, why, staff met, the child for a parent
 | (class-section, roll, RTE), note, in, out, time inside, entered by.
 |
 | Below 768 each visit is a card led by the visitor; 768-1023 the table
 | scrolls with the visitor pinned.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Visitor report')"
        :subtitle="__('Every visitor between two dates: who they are, why they came, whom they met and how long they stayed.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @can('frontdesk.visitors')
                <x-button variant="ghost" :href="route('frontdesk.visitors')" wire:navigate>{{ __('Visitor book') }}</x-button>
            @endcan
            @if ($summary['visitors'] > 0)
                <span class="contents" data-guide="report-files">
                    <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export" dusk="visitor-report-excel">
                        <span wire:loading.remove wire:target="export">{{ __('Excel') }}</span>
                        <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                    </x-button>
                </span>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="visitor-report" :steps="$guide" />

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-end gap-4" data-guide="report-filters">
            <div class="w-full sm:w-44">
                <x-form.date name="from" :label="__('From')" :value="$from" range="past" required wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="to" :label="__('To')" :value="$to" range="past" required wire:model.live="to" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="type" :label="__('Visitor type')" :options="$visitorTypes" keyed :placeholder="__('All types')" wire:model.live="type" dusk="report-type" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="purpose" :label="__('Why they came')" :options="$purposes" keyed :placeholder="__('All')" wire:model.live="purpose" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="staff" :label="__('Staff met')" :options="$staffOptions" :placeholder="__('Anybody')" wire:model.live="staff" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="class" :label="__('Class')" :options="$classes" :placeholder="__('All classes')" wire:model.live="class" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select
                    name="section" :label="__('Section')" :options="$sections" keyed
                    :placeholder="$class ? __('All sections') : __('Pick a class first')"
                    :disabled="! $class"
                    wire:model.live="section"
                />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="status" :label="__('Inside or out')" :options="$statuses" keyed :placeholder="__('Everybody')" wire:model.live="status" />
            </div>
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
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4" data-guide="report-figures">
        {{-- "Still inside" narrows the list (the "Inside or out" filter); the rest are totals of it. --}}
        <x-stat :label="__('Visitors')" :value="number_format($summary['visitors'])"
            :note="__('Visits in the list below, one per entry at the gate.')" accent="copper" :index="0" dusk="figure-visitors" />
        <x-stat :label="__('People')" :value="number_format($summary['people'])"
            :note="__('All people who came, with those who came along.')" accent="amber" :index="1" dusk="figure-people" />
        <x-stat :label="__('Still inside')" :value="number_format($summary['inside'])"
            :note="__('Visitors not marked out yet.')"
            :click="'pickInside'" :picked="$status === \App\Services\VisitorReportService::INSIDE" accent="stone" :index="2" dusk="figure-inside" />
        <x-stat :label="__('Average time inside')" :value="\App\Services\VisitorReportService::minutesLabel($summary['average_minutes'])" :meta="__('Of visitors marked out')"
            :note="__('How long a visit lasted, from in to out.')" accent="stone" :index="3" />
    </div>

    {{-- -------------------------------------------------------------- list --}}
    <x-card id="card-list" :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20" data-guide="report-list">
        <x-card-filter-chip :label="$this->cardLabel()" class="mb-4" />
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                {{ trans_choice('{0}No visits|{1}1 visit|[2,*]:count visits', $visits->total(), ['count' => number_format($visits->total())]) }}
            </p>
            <div class="w-32">
                <x-rows-per-page :options="$pageSizes" />
            </div>
        </div>

        @if ($visits->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" dusk="visitor-report-empty">
                <p class="t-overline text-ink-muted">{{ __('No visits') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ $this->cardLabel() ? __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) : __('No visitor matches these dates and filters. Pick wider dates, or clear the filters.') }}</p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[78rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline whitespace-nowrap px-4 py-3 font-medium text-ink-muted md:px-6">{{ __('Visitor') }}</th>
                            <th class="t-overline whitespace-nowrap px-2.5 py-3 font-medium text-ink-muted">{{ __('Mobile') }}</th>
                            <th class="t-overline whitespace-nowrap px-2.5 py-3 text-right font-medium text-ink-muted">{{ __('People') }}</th>
                            <th class="t-overline whitespace-nowrap px-2.5 py-3 font-medium text-ink-muted">{{ __('Visitor type') }}</th>
                            <th class="t-overline whitespace-nowrap px-2.5 py-3 font-medium text-ink-muted">{{ __('Why they came') }}</th>
                            <th class="t-overline whitespace-nowrap px-2.5 py-3 font-medium text-ink-muted">{{ __('Staff met') }}</th>
                            <th class="t-overline whitespace-nowrap px-2.5 py-3 font-medium text-ink-muted">{{ __('Child') }}</th>
                            <th class="t-overline whitespace-nowrap px-2.5 py-3 font-medium text-ink-muted">{{ __('Note') }}</th>
                            <th class="t-overline whitespace-nowrap px-2.5 py-3 font-medium text-ink-muted">{{ __('In') }}</th>
                            <th class="t-overline whitespace-nowrap px-2.5 py-3 font-medium text-ink-muted">{{ __('Out') }}</th>
                            <th class="t-overline whitespace-nowrap px-2.5 py-3 font-medium text-ink-muted">{{ __('Time inside') }}</th>
                            <th class="t-overline whitespace-nowrap px-4 py-3 font-medium text-ink-muted md:px-6">{{ __('Entered by') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($visits as $visit)
                            @php $child = $report->child($visit); @endphp
                            <tr wire:key="visit-{{ $visit->id }}" class="u-row border-b border-line-soft last:border-0" dusk="report-row-{{ $visit->id }}">
                                <td class="px-4 py-3 md:px-6" data-cell="identity">
                                    <span class="flex items-center gap-3">
                                        @if ($visit->hasPhoto())
                                            <a href="{{ $visit->photoUrl() }}" target="_blank" class="shrink-0" aria-label="{{ __('Photo of :name', ['name' => $visit->name]) }}">
                                                <img src="{{ $visit->photoUrl() }}" alt="" class="h-10 w-10 border border-line object-cover" loading="lazy">
                                            </a>
                                        @else
                                            <span class="t-overline flex h-10 w-10 shrink-0 items-center justify-center border border-line-soft bg-surface-sunk text-ink-muted" aria-hidden="true">{{ mb_strtoupper(mb_substr($visit->name, 0, 1)) }}</span>
                                        @endif
                                        <span class="min-w-0 font-medium text-ink">{{ $visit->name }}</span>
                                    </span>
                                </td>
                                <td class="t-num px-2.5 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Mobile') }}">{{ $visit->mobile ? '+91 '.$visit->mobile : '—' }}</td>
                                <td class="t-num px-2.5 py-3 text-right text-ink" data-label="{{ __('People') }}">{{ $visit->people_count }}</td>
                                <td class="px-2.5 py-3 text-ink" data-label="{{ __('Visitor type') }}">{{ $visit->visitorType?->name ?? '—' }}</td>
                                <td class="px-2.5 py-3 text-ink" data-label="{{ __('Why they came') }}">{{ $visit->purpose?->name ?? '—' }}</td>
                                <td class="px-2.5 py-3 text-ink" data-label="{{ __('Staff met') }}">{{ $visit->meetStaff?->fullName() ?? '—' }}</td>
                                <td class="px-2.5 py-3" data-label="{{ __('Child') }}">
                                    @if ($child)
                                        <span class="block whitespace-nowrap text-ink">{{ $child['name'] }} <x-rte-badge :rte="$child['is_rte']" /></span>
                                        <span class="t-num block text-sm whitespace-nowrap text-ink-muted">
                                            {{ \App\Services\VisitorReportService::classLabel($child) }}@if ($child['roll_no'] !== null) · {{ __('Roll :no', ['no' => $child['roll_no']]) }}@endif
                                        </span>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-2.5 py-3 text-ink-soft" data-label="{{ __('Note') }}">
                                    <span class="block max-w-[14rem] truncate" title="{{ $visit->note }}">{{ $visit->note ?: '—' }}</span>
                                </td>
                                <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('In') }}">
                                    {{ $visit->inLabel() }}
                                    <span class="block text-sm text-ink-muted">{{ $visit->visited_on->format('d/m/Y') }}</span>
                                </td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Out') }}">
                                    @if ($visit->out_at)
                                        <span class="t-num text-ink">{{ $visit->outLabel() }}</span>
                                    @else
                                        <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('Inside') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-2.5 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Time inside') }}">
                                    {{ $visit->out_at ? $visit->durationLabel() : '—' }}
                                </td>
                                <td class="px-4 py-3 text-sm text-ink-muted md:px-6" data-label="{{ __('Entered by') }}">{{ $visit->createdBy?->name ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($visits->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                    {{ $visits->onEachSide(0)->links() }}
                </div>
            @endif
        @endif
    </x-card>
</div>
