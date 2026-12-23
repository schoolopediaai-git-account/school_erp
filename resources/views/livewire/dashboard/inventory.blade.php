{{--
    Low stock on the dashboard (inventory-module.md §6, M19-29). $lowStock
    comes from StockListService::lowStock(): how many lines are at or below
    their reorder level, and the lowest few. The whole card opens the Stock
    page filtered to low stock. "Low" always travels as a word, never red alone.
--}}
@php
    use App\Services\Inventory\StockListService;

    $lowHref = route('inventory.stock', ['low' => 1]);
@endphp

<x-card :title="__('Low stock')" tone="raised" accent="amber" data-section="dashboard.inventory">
    <x-slot:action>
        <x-button variant="ghost" size="sm" :href="$lowHref" wire:navigate>{{ __('See stock') }}</x-button>
    </x-slot:action>
    <div class="flex flex-col gap-5 px-6 pb-6">
        @if ($lowStock['count'] === 0)
            <p class="text-body text-ink-soft" data-low-stock="none">
                <span class="t-overline mr-2 bg-success-fill px-2 py-0.5 text-success">{{ __('All good') }}</span>
                {{ __('Nothing is running low.') }}
            </p>
        @else
            <a href="{{ $lowHref }}" wire:navigate class="flex flex-wrap items-baseline gap-3" data-low-stock="count">
                <span class="t-num t-title text-2xl text-ink">{{ number_format($lowStock['count']) }}</span>
                <span class="t-overline bg-error-fill px-2 py-0.5 text-error">{{ __('Low') }}</span>
                <span class="text-body text-ink-soft">{{ trans_choice('{1}item running low|[2,*]items running low', $lowStock['count']) }}</span>
            </a>
            <ul class="flex flex-col">
                @foreach ($lowStock['items'] as $i => $row)
                    <li wire:key="low-stock-{{ $i }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-b border-line-soft py-3 first:pt-0 last:border-0 last:pb-0">
                        <span class="text-body text-ink">
                            {{ $row['item'] }}@if ($row['size'] !== '') · {{ $row['size'] }}@endif
                            @if ($row['store'])
                                <span class="block text-sm text-ink-muted">{{ $row['store'] }}</span>
                            @endif
                        </span>
                        <span class="t-num text-body text-ink-soft">
                            {{ StockListService::qty($row['qty']) }} {{ $row['unit'] }}
                            <span class="text-ink-muted">/ {{ __('remind below :n', ['n' => StockListService::qty($row['reorder'])]) }}</span>
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</x-card>
