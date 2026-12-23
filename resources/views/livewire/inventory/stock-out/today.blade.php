{{--
 | What went out today (Stock out and store to store), newest first, each with
 | its slip. A reversed one stays listed, marked, struck through.
--}}
<x-card :title="__('Given out today')" tone="raised" accent="stone" :lift="false">
    @if ($today === [])
        <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
            <p class="t-overline text-ink-muted">{{ __('Nothing yet') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('Nothing has gone out of the store today. Use “Stock out (Maal diya)” when you hand something over, and print the slip for the receiver to sign.') }}</p>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6">
            <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Number') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('To') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Items') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('By') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($today as $row)
                        <tr wire:key="out-{{ $row['id'] }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-4 align-top" data-cell="identity">
                                <span @class(['t-num block font-medium', 'text-ink' => ! $row['reversed'], 'text-ink-muted line-through' => $row['reversed']])>{{ $row['number'] }}</span>
                                <span class="t-overline block text-ink-muted">{{ $row['kind'] }}</span>
                                @if ($row['reversed'])
                                    <span class="t-overline block text-error">{{ __('Corrected') }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-4 align-top" data-label="{{ __('To') }}">
                                <span class="block text-ink">{{ $row['to'] ?: '—' }}</span>
                                <span class="t-overline block text-ink-muted">{{ __('From :store', ['store' => $row['from']]) }}</span>
                            </td>
                            <td class="px-4 py-4 align-top text-ink-soft" data-label="{{ __('Items') }}">{{ $row['items'] }}</td>
                            <td class="px-4 py-4 align-top text-ink-soft" data-label="{{ __('By') }}">{{ $row['by'] ?: '—' }}</td>
                            <td class="px-6 py-4 text-right align-top whitespace-nowrap" data-cell="actions">
                                <x-button size="sm" variant="ghost" :href="route('inventory.slip', $row['id'])" target="_blank">{{ __('Slip') }}</x-button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>
