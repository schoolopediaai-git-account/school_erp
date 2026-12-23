{{--
 | The entries behind a figure, in the app's drawer: newest first, at most
 | StockReportService::BEHIND_LIMIT, each opening on All entries, and a link
 | to All entries with the same dates and store for the rest.
--}}
@php
    use App\Services\Inventory\StockListService;
    use App\Services\Inventory\StockReportService;
    use App\Support\Fees\Money;
@endphp

<x-drawer wire:key="report-drawer" close="closeDrill" :label="__('Entries behind :what', ['what' => $behind['title']])">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ $table['title'] }} · {{ $table['period'] }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $behind['title'] }}</h2>
    </x-slot:header>

    @if ($behind['rows'] === [])
        <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-6" data-state="empty">
            <p class="t-overline text-ink-muted">{{ __('No entries') }}</p>
            <p class="text-body leading-6 text-ink-soft">{{ __('Nothing was entered for this in these dates.') }}</p>
        </div>
    @else
        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-body" data-stack data-behind>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Entry') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('With whom') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Item') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('In / out') }}</th>
                        @if ($canSeeValue)
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($behind['rows'] as $i => $b)
                        @php $in = bccomp($b['qty'], '0', 3) >= 0; @endphp
                        <tr wire:key="behind-{{ $i }}" class="border-b border-line-soft last:border-0" data-entry="{{ $b['number'] }}">
                            <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft" data-cell="identity">{{ $b['date'] }}</td>
                            <td class="px-4 py-3" data-label="{{ __('Entry') }}">
                                <a href="{{ route('inventory.entries', ['open' => $b['entry_id'], 'period' => 'all']) }}" wire:navigate
                                    class="t-num text-ink underline decoration-line underline-offset-4 hover:text-copper-text hover:decoration-copper">{{ $b['number'] }}</a>
                                <span class="t-overline block text-ink-muted">{{ $b['kind'] }}</span>
                            </td>
                            <td class="px-4 py-3 text-ink-soft" data-label="{{ __('With whom') }}">{{ $b['who'] }}</td>
                            <td class="px-4 py-3 text-ink" data-label="{{ __('Item') }}">{{ $b['item'] }}</td>
                            <td @class(['t-num px-4 py-3 text-right whitespace-nowrap', 'text-success' => $in, 'text-error' => ! $in]) data-label="{{ __('In / out') }}">
                                {{ $in ? '+' : '' }}{{ StockListService::qty($b['qty']) }} <span class="text-sm text-ink-muted">{{ $b['unit'] }}</span>
                                <span class="sr-only">{{ $in ? __('in') : __('out') }}</span>
                            </td>
                            @if ($canSeeValue)
                                <td class="t-num px-4 py-3 text-right whitespace-nowrap text-ink" data-label="{{ __('Amount') }}">{{ $b['amount'] !== null ? Money::rupees((float) $b['amount']) : '' }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($behind['more'])
            <p class="text-sm text-ink-muted">{{ __('The latest :count entries. The rest are on All entries.', ['count' => StockReportService::BEHIND_LIMIT]) }}</p>
        @endif
    @endif

    <x-slot:footer>
        <x-button :href="$behind['link']" wire:navigate dusk="behind-all-entries">{{ __('See on All entries') }}</x-button>
        <x-button variant="ghost" class="ml-auto" wire:click="closeDrill">{{ __('Close') }}</x-button>
    </x-slot:footer>
</x-drawer>
