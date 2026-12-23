{{-- Fines (L-21): what was charged between two dates, and how much of it is paid, waived and still owed. --}}
@php
    use App\Support\Fees\Money;

    $fromLabel = \Illuminate\Support\Carbon::parse($range['from'])->format('d/m/Y');
    $toLabel = \Illuminate\Support\Carbon::parse($range['to'])->format('d/m/Y');
    $byBorrower = $fineGroup === \App\Services\Library\LibraryReportService::FINES_BY_BORROWER;
    $stateTone = [
        'due' => 'bg-error-fill text-error',
        'part' => 'bg-warning-fill text-warning',
        'paid' => 'bg-success-fill text-success',
        'waived' => 'border border-line text-ink-muted',
    ];
@endphp

<x-card :lift="false" tone="raised" accent="copper" data-print-hide>
    <div class="flex flex-wrap items-start gap-4">
        <div class="w-full sm:w-44">
            <x-form.date name="from" :label="__('Fines from')" :value="$from" range="any" required wire:model.live="from" />
        </div>
        <div class="w-full sm:w-44">
            <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
        </div>
        <div class="w-full sm:w-44">
            <x-form.select name="class" :label="__('Class')" wire:model.live="class" :options="$classes" :placeholder="__('All classes')" />
        </div>
        <div class="w-full sm:w-44">
            <x-form.select name="section" :label="__('Section')" wire:model.live="section" :options="$sections"
                :placeholder="$class ? __('All sections') : __('Pick a class first')" :disabled="! $class" />
        </div>
        <div class="w-full sm:w-64">
            <x-form.field name="borrower" :label="__('Student or staff')" wire:model.live.debounce.400ms="borrower" :helper="__('Name, admission no or employee code')" />
        </div>
    </div>
    <div class="mt-5 flex flex-col gap-4 border-t border-line-soft pt-4 sm:flex-row sm:items-center sm:justify-between">
        <div class="grid w-full grid-cols-2 gap-2 sm:w-auto" role="tablist" aria-label="{{ __('Show') }}">
            <x-button size="sm" variant="ghost" :active="! $byBorrower" role="tab" aria-selected="{{ $byBorrower ? 'false' : 'true' }}" wire:click="$set('fineGroup', 'each')" data-fine-group="each">{{ __('Each fine') }}</x-button>
            <x-button size="sm" variant="ghost" :active="$byBorrower" role="tab" aria-selected="{{ $byBorrower ? 'true' : 'false' }}" wire:click="$set('fineGroup', 'borrower')" data-fine-group="borrower">{{ __('By student') }}</x-button>
        </div>
        <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
    </div>
</x-card>

{{-- Paid, Fine removed and Still to pay narrow the list to the fines behind
     them (owner, 2026-12-13). Fines is every row, so it stays a plain figure. --}}
<div class="grid grid-cols-2 gap-4 lg:grid-cols-4" data-print-hide>
    <x-stat :label="__('Fines')" :value="Money::rupees($summary['charged'], false)"
        :meta="trans_choice('{0}No fines|{1}1 fine|[2,*]:count fines', $summary['fines'], ['count' => number_format($summary['fines'])])"
        :note="__('All fines charged between the dates above.')" accent="copper" :index="0" />
    <x-stat :label="__('Paid')" :value="Money::rupees($summary['paid'], false)"
        :note="__('Money paid so far on these fines.')"
        :click="'pickCard(\'paid\')'" :picked="$card === 'paid'" accent="amber" :index="1" data-card="paid" />
    <x-stat :label="__('Fine removed')" :value="Money::rupees($summary['waived'], false)"
        :note="__('Fine amounts the school let go.')"
        :click="'pickCard(\'waived\')'" :picked="$card === 'waived'" accent="stone" :index="2" data-card="waived" />
    <x-stat :label="__('Still to pay')" :value="Money::rupees($summary['outstanding'], false)"
        :meta="$summary['outstanding'] > 0 ? __('Not paid yet') : null" :status="$summary['outstanding'] > 0 ? 'danger' : null"
        :note="__('Fine money nobody has paid yet.')"
        :click="'pickCard(\'owed\')'" :picked="$card === 'owed'" accent="ink" :index="3" data-card="owed" />
</div>

{{-- Where the money goes, said once; renamed by whoever runs Library setup. --}}
<div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 sm:flex-row sm:items-center sm:justify-between" data-print-hide data-fee-head>
    @if ($headName !== null)
        <form wire:submit="saveHeadName" class="flex w-full flex-col gap-3 sm:flex-row sm:items-end">
            <div class="sm:max-w-sm sm:flex-1">
                <x-form.field name="headName" :label="__('Name on the fee bill')" wire:model="headName" maxlength="80" required autofocus />
            </div>
            <div class="flex gap-2">
                <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="saveHeadName">{{ __('Save') }}</x-button>
                <x-button size="sm" variant="ghost" wire:click="cancelHeadName">{{ __('Cancel') }}</x-button>
            </div>
        </form>
    @else
        <p class="text-body leading-6 text-ink">
            {{ __('A student’s fine is added to the fee bill as “:head”, and the parent pays it on the Collect fees page. Staff do not have a fee bill, so they pay their fines in cash at the library.', ['head' => $feeHead]) }}
            @unless ($fineEnabled)
                <span class="text-ink-muted">{{ __('This library does not charge fines now. You can turn fines on in Library setup.') }}</span>
            @endunless
        </p>
        @can('library.setup:edit')
            <x-button size="sm" variant="ghost" wire:click="editHeadName" class="shrink-0">{{ __('Rename') }}</x-button>
        @endcan
    @endif
</div>

<x-card id="card-list" :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20">
    <x-card-filter-chip :label="$this->cardLabel()" class="mb-4" data-print-hide />
    <x-print-header :title="__('Library fines — :library', ['library' => $library->name])" />
    <p data-print-only class="mb-3 text-sm text-ink-soft">
        {{ $fromLabel }} – {{ $toLabel }}
        @if ($class) · {{ $classes[$class] ?? '' }}@if ($section && isset($sections[$section])) / {{ $sections[$section] }}@endif @endif
        @if (filled($borrower)) · {{ $borrower }} @endif
        @if ($this->cardLabel()) · {{ __('Showing: :card', ['card' => $this->cardLabel()]) }} @endif
        · {{ __('Fines :charged, paid :paid, removed :waived, still to pay :outstanding', ['charged' => Money::rupees($listTotals['charged']), 'paid' => Money::rupees($listTotals['paid']), 'waived' => Money::rupees($listTotals['waived']), 'outstanding' => Money::rupees($listTotals['outstanding'])]) }}
    </p>

    <div class="mb-5 flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft pb-4" data-print-hide>
        <p class="text-lead text-ink">{{ $byBorrower ? __('Fines by student') : __('Fines') }} <span class="t-num ml-2 text-ink-muted">{{ $fromLabel }} – {{ $toLabel }}</span></p>
        <p class="text-sm text-ink-muted">{{ __('Paid and removed amounts are as of today.') }}</p>
    </div>

    @if ($paged->isEmpty() && $this->cardLabel())
        <div class="px-2 py-12 text-center">
            <p class="text-lead text-ink">{{ __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) }}</p>
            <p class="mt-1 text-body text-ink-muted">{{ __('Pick another tile, or press Show all.') }}</p>
        </div>
    @elseif ($paged->isEmpty())
        <div class="px-2 py-12 text-center">
            <p class="text-lead text-ink">{{ __('No fines in these dates') }}</p>
            <p class="mt-1 text-body text-ink-muted">{{ $fineEnabled ? __('A fine is added when a late, lost or damaged book is taken back. Try picking more dates.') : __('Fines are turned off for this library. You can turn them on in Library setup.') }}</p>
        </div>
    @elseif ($byBorrower)
        <div class="overflow-x-auto md:-mx-6">
            <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1" data-report-table>
                <thead>
                    <tr class="border-b border-line bg-surface-sunk text-left">
                        <th class="t-overline px-4 py-3 text-ink-muted md:pl-6">{{ __('Student or staff') }}</th>
                        <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                        <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('How many') }}</th>
                        <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Fine amount') }}</th>
                        <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Paid') }}</th>
                        <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Fine removed') }}</th>
                        <th class="t-overline px-4 py-3 text-right text-ink-muted md:pr-6">{{ __('Still to pay') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($paged->items() as $row)
                        <tr class="u-row border-b border-line-soft last:border-0" wire:key="fine-borrower-{{ $row['member_id'] }}">
                            <td class="px-4 py-3 md:pl-6" data-cell="identity">
                                <span class="block font-medium text-ink">{{ $row['borrower'] }}</span>
                                <span class="t-num block text-sm text-ink-muted">{{ $row['member_no'] }}</span>
                            </td>
                            <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                            <td class="t-num px-2.5 py-3 text-right" data-label="{{ __('How many') }}">{{ $row['fines'] }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Fine amount') }}">{{ Money::rupees($row['charged']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Paid') }}">{{ Money::rupees($row['paid']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Fine removed') }}">{{ Money::rupees($row['waived']) }}</td>
                            <td @class(['t-num px-4 py-3 text-right font-medium whitespace-nowrap md:pr-6', 'text-error' => $row['outstanding'] > 0, 'text-ink' => $row['outstanding'] <= 0]) data-label="{{ __('Still to pay') }}">{{ Money::rupees($row['outstanding']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="hidden md:table-footer-group">
                    <tr class="border-t border-line bg-surface-sunk">
                        <td colspan="3" class="t-overline px-4 py-3 text-ink-muted md:pl-6">{{ __('Total (all pages)') }}</td>
                        <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap">{{ Money::rupees($listTotals['charged']) }}</td>
                        <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap">{{ Money::rupees($listTotals['paid']) }}</td>
                        <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap">{{ Money::rupees($listTotals['waived']) }}</td>
                        <td class="t-num px-4 py-3 text-right font-medium whitespace-nowrap md:pr-6" data-fines-outstanding>{{ Money::rupees($listTotals['outstanding']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        @include('livewire.library.reports._pages')
    @else
        <div class="overflow-x-auto md:-mx-6">
            <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1" data-report-table>
                <thead>
                    <tr class="border-b border-line bg-surface-sunk text-left">
                        <th class="t-overline px-4 py-3 text-ink-muted md:pl-6">{{ __('Student or staff') }}</th>
                        <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Book') }}</th>
                        <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('For') }}</th>
                        <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Fine amount') }}</th>
                        <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Paid') }}</th>
                        <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Fine removed') }}</th>
                        <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Still to pay') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted md:pr-6">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($fineRows as $id => $row)
                        <tr class="u-row border-b border-line-soft last:border-0" wire:key="fine-{{ $id }}">
                            <td class="px-4 py-3 md:pl-6" data-cell="identity">
                                <span class="block font-medium text-ink">{{ $row['borrower'] }}</span>
                                <span class="t-num block text-sm text-ink-muted">{{ $row['member_id'] }} · {{ $row['class'] }}</span>
                            </td>
                            <td class="px-2.5 py-3" data-label="{{ __('Book') }}">
                                <span class="block text-ink">{{ $row['title'] ?: '—' }}</span>
                                <span class="t-num block text-sm text-ink-muted">{{ $row['book_no'] }}</span>
                            </td>
                            <td class="px-2.5 py-3" data-label="{{ __('For') }}">
                                <span class="block whitespace-nowrap text-ink">{{ $row['kind_label'] }}@if ($row['days_late']) <span class="t-num text-ink-muted">· {{ trans_choice('{1}1 day|[2,*]:count days', $row['days_late'], ['count' => $row['days_late']]) }}</span>@endif</span>
                                <span class="block text-sm whitespace-nowrap text-ink-muted"><span class="t-num">{{ $row['charged_on']->format('d/m/Y') }}</span> · {{ $row['through'] }}</span>
                            </td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Fine amount') }}">{{ Money::rupees($row['charged']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Paid') }}">{{ Money::rupees($row['paid']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Fine removed') }}" @if ($row['waive_reason']) title="{{ $row['waive_reason'] }}" @endif>{{ Money::rupees($row['waived']) }}</td>
                            <td @class(['t-num px-2.5 py-3 text-right font-medium whitespace-nowrap', 'text-error' => $row['outstanding'] > 0, 'text-ink' => $row['outstanding'] <= 0]) data-label="{{ __('Still to pay') }}">{{ Money::rupees($row['outstanding']) }}</td>
                            <td class="px-4 py-3 md:pr-6" data-label="{{ __('Status') }}">
                                <span class="t-overline inline-block w-fit px-2 py-0.5 whitespace-nowrap {{ $stateTone[$row['state']] ?? $stateTone['due'] }}">{{ $row['state_label'] }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="hidden md:table-footer-group">
                    <tr class="border-t border-line bg-surface-sunk">
                        <td colspan="3" class="t-overline px-4 py-3 text-ink-muted md:pl-6">{{ __('Total (all pages)') }}</td>
                        <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap">{{ Money::rupees($listTotals['charged']) }}</td>
                        <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap">{{ Money::rupees($listTotals['paid']) }}</td>
                        <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap">{{ Money::rupees($listTotals['waived']) }}</td>
                        <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap" data-fines-outstanding>{{ Money::rupees($listTotals['outstanding']) }}</td>
                        <td class="md:pr-6"></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        @include('livewire.library.reports._pages')
    @endif
</x-card>
