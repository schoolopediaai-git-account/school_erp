{{-- Today's returns, newest first. A corrected one stays, struck through. Expects $today. --}}
<x-card :title="__('Returns today')" tone="raised" accent="stone" :lift="false">
    @if ($today === [])
        <p class="border border-dashed border-line px-4 py-5 text-body text-ink-muted">{{ __('Nothing has come back or gone back to a shop today.') }}</p>
    @else
        <div class="overflow-x-auto md:-mx-6">
            <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Number') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('From / to') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Items') }}</th>
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('By') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($today as $row)
                        <tr wire:key="return-today-{{ $row['id'] }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-4 align-top" data-cell="identity">
                                <span @class(['t-num block font-medium', 'text-ink' => ! $row['reversed'], 'text-ink-muted line-through' => $row['reversed']])>{{ $row['number'] }}</span>
                                @if ($row['reversed'])
                                    <span class="t-overline block text-error">{{ __('Corrected') }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-4 align-top" data-label="{{ __('From / to') }}">
                                <span class="block text-ink">{{ $row['from'] }}</span>
                                @if ($row['value'] !== '')
                                    <span class="t-num block text-sm text-ink-muted">{{ $row['value'] }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-4 align-top text-ink-soft" data-label="{{ __('Items') }}">{{ $row['items'] }}</td>
                            <td class="px-6 py-4 align-top text-ink-soft" data-label="{{ __('By') }}">{{ $row['by'] ?: '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>
