{{--
 | Today's sales, newest first: paid now (with the receipt), added to the
 | fees, handed over against a paid kit, size exchanges. A corrected one
 | stays listed, marked, struck through.
--}}
<x-card :title="__('Sold today')" tone="raised" accent="stone" :lift="false">
    @if ($today === [])
        <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
            <p class="t-overline text-ink-muted">{{ __('Nothing yet') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">
                {{ $settings->sells_to_students
                    ? __('Nothing has been sold today. Use “Sell (Becha)” when a student buys a uniform, books or stationery.')
                    : __('Nothing has been sold today.') }}
            </p>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6">
            <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Number') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Items') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Total') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Paid') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($today as $row)
                        <tr wire:key="sale-{{ $row['id'] }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-4 align-top" data-cell="identity">
                                <span @class(['t-num block font-medium', 'text-ink' => ! $row['reversed'], 'text-ink-muted line-through' => $row['reversed']])>{{ $row['number'] }}</span>
                                @if ($row['reversed'])
                                    <span class="t-overline block text-error">{{ __('Corrected') }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-4 align-top" data-label="{{ __('Student') }}">
                                <span class="block text-ink">{{ $row['student'] ?: '—' }}</span>
                                @if ($row['admission_no'] !== '')
                                    <span class="t-num block text-sm text-ink-muted">{{ $row['admission_no'] }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-4 align-top text-ink-soft" data-label="{{ __('Items') }}">{{ $row['items'] }}</td>
                            <td class="t-num px-4 py-4 text-right align-top text-ink" data-label="{{ __('Total') }}">{{ \App\Support\Fees\Money::rupees((float) $row['total']) }}</td>
                            <td class="px-4 py-4 align-top text-ink-soft" data-label="{{ __('Paid') }}">
                                <span class="block">{{ $row['how'] }}</span>
                                @if ($row['by'] !== '')
                                    <span class="t-overline block text-ink-muted">{{ __('By :name', ['name' => $row['by']]) }}</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-right align-top whitespace-nowrap" data-cell="actions">
                                @if ($row['receipt'] && $canReceipt)
                                    <x-button size="sm" variant="ghost" :href="route('inventory.slip', $row['id'])" target="_blank">{{ __('Receipt') }}</x-button>
                                @elseif ($row['slip'] && $canReceipt)
                                    <x-button size="sm" variant="ghost" :href="route('inventory.slip', $row['id'])" target="_blank">{{ __('Slip') }}</x-button>
                                @else
                                    <span class="text-ink-muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>
