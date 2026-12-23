{{--
 | Store reports (M19-13, inventory-module.md §7): the report picker, the
 | dates and filters, then the report's tiles and one table. A row or a
 | total opens a drawer with the entries behind it. Every figure is
 | StockReportService's; money only reaches this view for inventory.reports.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Store reports')"
        :subtitle="__('What came in, what went out, and what is left - for any dates. Click a line or a total to see the entries behind it.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" wire:click="downloadExcel" wire:loading.attr="disabled" wire:target="downloadExcel" dusk="report-excel">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                <span wire:loading.remove wire:target="downloadExcel">{{ __('Download Excel') }}</span>
                <span wire:loading wire:target="downloadExcel">{{ __('Preparing…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="downloadPdf" wire:loading.attr="disabled" wire:target="downloadPdf" dusk="report-pdf">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                <span wire:loading.remove wire:target="downloadPdf">{{ __('Print') }}</span>
                <span wire:loading wire:target="downloadPdf">{{ __('Preparing…') }}</span>
            </x-button>
        </x-slot:actions>
    </x-page-header>

    @include('livewire.reports.partials.report-tabs')

    @include('livewire.inventory.reports.filters')

    <div class="flex flex-col gap-8" wire:loading.class="opacity-60"
        wire:target="show,quick,clearFilters,from,to,month,store,category,item,size,days,gotoPage,nextPage,previousPage,pickCard,clearCard">
        <div>
            <h2 class="t-title text-xl" data-report-title>{{ $table['title'] }}</h2>
            <p class="t-label mt-1 text-ink-muted">{{ $table['period'] }}</p>
            @if ($table['note'])
                <p class="mt-2 text-sm leading-6 text-ink-soft">{{ $table['note'] }}</p>
            @endif
        </div>

        @if ($table['summary'] !== [])
            <section @class([
                'grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-6',
                'xl:grid-cols-4' => count($table['summary']) >= 4,
                'xl:grid-cols-3' => count($table['summary']) === 3,
            ]) aria-label="{{ __('In figures') }}">
                @foreach ($table['summary'] as $tile)
                    @php
                        $value = match ($tile['type']) {
                            'money' => \App\Support\Fees\Money::rupees((float) $tile['value']),
                            'qty' => \App\Services\Inventory\StockListService::qty($tile['value']).($tile['unit'] ? ' '.$tile['unit'] : ''),
                            'num' => number_format((int) $tile['value']),
                            default => $tile['value'],
                        };
                    @endphp
                    {{-- A tile with a card key narrows the table below to its rows (owner, 2026-12-13). --}}
                    <x-stat :accent="['copper', 'amber', 'stone', 'ink'][$loop->index] ?? 'copper'" :label="$tile['label']" :value="$value" :index="$loop->index"
                        :note="$tile['note'] ?? null"
                        :click="($tile['card'] ?? null) ? 'pickCard(\''.$tile['card'].'\')' : null"
                        :picked="($tile['card'] ?? null) !== null && $card === $tile['card']"
                        data-tile="{{ $loop->index }}" />
                @endforeach
            </section>
        @endif

        <div id="card-list" class="flex scroll-mt-20 flex-col gap-4">
            <x-card-filter-chip :label="$this->cardLabel()" />
            @include('livewire.inventory.reports.table')
        </div>
    </div>

    @if ($behind)
        @include('livewire.inventory.reports.behind')
    @endif
</div>
