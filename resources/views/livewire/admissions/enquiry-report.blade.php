{{--
 | The enquiry report (M23-27): by source - enquired, registered, admitted -
 | and why families said no. Same filters as the Enquiries list, so a number
 | here is that list's count.
--}}
@php
    $pct = fn (int $part, int $whole) => \App\Services\EnquiryService::percent($part, $whole);
    $t = $report['totals'];
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Enquiry report')"
        :subtitle="__('Where families heard of the school, how many joined, and why the others did not.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('admissions.enquiries') }}" wire:navigate>{{ __('All enquiries') }}</x-button>
            <x-button wire:click="export" wire:loading.attr="disabled" wire:target="export" data-guide="export" dusk="export">
                <span wire:loading.remove wire:target="export">{{ __('Download Excel') }}</span>
                <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="admissions-enquiry-report" :steps="$guide" />

    <x-card tone="raised" accent="copper" :lift="false">
        <div class="flex flex-col gap-6" data-guide="report-filters">
            <div class="flex flex-wrap items-end gap-4">
                <div class="w-full sm:w-44">
                    <x-form.select name="session" :label="__('Session')" :options="$sessions" :placeholder="__('All sessions')" wire:model.live="session" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select name="class" :label="__('Class')" :options="$classes" :placeholder="__('All classes')" wire:model.live="class" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.date name="from" :label="__('Asked from')" :value="$from" range="any" wire:model.live="from" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.date name="to" :label="__('Asked to')" :value="$to" range="any" wire:model.live="to" />
                </div>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <p class="t-overline text-ink-muted" wire:loading.class="opacity-50">
                    {{ trans_choice('{0}No enquiries|{1}1 enquiry|[2,*]:count enquiries', $t['enquiries'], ['count' => number_format($t['enquiries'])]) }}
                    · {{ __(':n registered', ['n' => number_format($t['registered'])]) }}
                    · {{ __(':n admitted', ['n' => number_format($t['admitted'])]) }}
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        </div>
    </x-card>

    <x-card :title="__('By where they heard of us')" tone="raised" accent="copper" :lift="false" data-guide="by-source">
        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
            <table class="w-full min-w-2xl border-collapse text-body" data-stack data-pin="1">
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Heard of us from') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Enquiries') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Registered') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Admitted') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Not joining') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['sources'] as $row)
                        <tr wire:key="source-{{ $row['code'] }}" @class(['border-b border-line-soft', 'text-ink-muted' => $row['enquiries'] === 0])>
                            <td class="px-6 py-3 font-medium" data-cell="identity">{{ $row['label'] }}</td>
                            <td class="t-num px-4 py-3 text-right" data-label="{{ __('Enquiries') }}">{{ number_format($row['enquiries']) }}</td>
                            <td class="t-num px-4 py-3 text-right" data-label="{{ __('Registered') }}">
                                {{ number_format($row['registered']) }}@if ($pct($row['registered'], $row['enquiries']) !== null) <span class="text-sm text-ink-muted">({{ $pct($row['registered'], $row['enquiries']) }}%)</span>@endif
                            </td>
                            <td class="t-num px-4 py-3 text-right" data-label="{{ __('Admitted') }}">
                                {{ number_format($row['admitted']) }}@if ($pct($row['admitted'], $row['enquiries']) !== null) <span class="text-sm text-ink-muted">({{ $pct($row['admitted'], $row['enquiries']) }}%)</span>@endif
                            </td>
                            <td class="t-num px-6 py-3 text-right" data-label="{{ __('Not joining') }}">{{ number_format($row['rejected']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="bg-surface-sunk font-medium">
                        <td class="px-6 py-3" data-cell="identity">{{ __('Total') }}</td>
                        <td class="t-num px-4 py-3 text-right" data-label="{{ __('Enquiries') }}">{{ number_format($t['enquiries']) }}</td>
                        <td class="t-num px-4 py-3 text-right" data-label="{{ __('Registered') }}">{{ number_format($t['registered']) }}@if ($pct($t['registered'], $t['enquiries']) !== null) ({{ $pct($t['registered'], $t['enquiries']) }}%)@endif</td>
                        <td class="t-num px-4 py-3 text-right" data-label="{{ __('Admitted') }}">{{ number_format($t['admitted']) }}@if ($pct($t['admitted'], $t['enquiries']) !== null) ({{ $pct($t['admitted'], $t['enquiries']) }}%)@endif</td>
                        <td class="t-num px-6 py-3 text-right" data-label="{{ __('Not joining') }}">{{ number_format($t['rejected']) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </x-card>

    <x-card :title="__('Why families are not joining')" tone="raised" accent="stone" :lift="false" data-guide="by-reason">
        @if ($report['reasons'] === [])
            <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('No family has said no yet for these filters.') }}</p>
        @else
            @php $most = max(array_column($report['reasons'], 'count')); @endphp
            <ul class="flex flex-col gap-4">
                @foreach ($report['reasons'] as $i => $reason)
                    <li class="grid grid-cols-[minmax(0,10rem)_minmax(0,1fr)_3rem] items-center gap-4 sm:grid-cols-[14rem_minmax(0,1fr)_3rem]">
                        <span class="text-body text-ink">{{ $reason['label'] }}</span>
                        <span class="h-3 bg-surface-sunk" aria-hidden="true">
                            <span class="u-grow-x block h-3 bg-copper" style="width: {{ round($reason['count'] * 100 / max($most, 1)) }}%; --i: {{ $i }}"></span>
                        </span>
                        <span class="t-num text-right text-ink">{{ $reason['count'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>
</div>
