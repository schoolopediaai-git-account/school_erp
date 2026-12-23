{{--
    Store: waiting for you (owner, 2026-12-13). $storeWaiting comes from
    StoreWaitingService::summary(): a part per thing this person may act on -
    orders to a shop waiting to be passed, items asked for and not given yet,
    damaged or lost entries and stock counts waiting - each with its count and
    the oldest few. A part the person may not act on is absent. Every row
    opens that order, request or entry on its own page. "Waiting" always
    travels as a word, never colour alone.
--}}
@php
    use App\Support\Fees\Money;
    use Illuminate\Support\Carbon;

    $parts = array_values(array_filter([
        isset($storeWaiting['orders']) ? [
            'key' => 'orders',
            'label' => __('Orders to pass'),
            'part' => $storeWaiting['orders'],
            // The Orders page needs Stock in / Stock out as well.
            'href' => auth()->user()?->can('inventory.entry') ? route('inventory.orders', ['status' => 'waiting']) : null,
            'note' => __('Orders to a shop above the order limit, waiting for you to pass them.'),
        ] : null,
        isset($storeWaiting['requests']) ? [
            'key' => 'requests',
            'label' => __('Items asked for'),
            'part' => $storeWaiting['requests'],
            'href' => route('inventory.requests'),
            'note' => __('Requests from staff the store has not given in full yet.'),
        ] : null,
        isset($storeWaiting['approvals']) ? [
            'key' => 'approvals',
            'label' => __('Entries to pass'),
            'part' => $storeWaiting['approvals'],
            'href' => route('inventory.approvals'),
            'note' => __('Damaged or lost entries above the limit, and stock counts sent to be passed.'),
        ] : null,
    ]));

    $span = match (count($parts)) {
        1 => 'sm:col-span-2 lg:col-span-12',
        2 => 'lg:col-span-6',
        default => 'lg:col-span-4',
    };
@endphp

<x-card :title="__('Store: waiting for you')" tone="raised" accent="amber" data-section="dashboard.store-waiting">
    <div class="flex flex-col gap-6">
        <p class="text-sm text-ink-muted">{{ __('What in the store is waiting for you to pass or give, oldest first.') }}</p>

        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-12 lg:gap-x-(--gutter) lg:gap-y-4">
            @foreach ($parts as $p)
                {{-- On a wide screen each part spans two rows of the parent grid
                     (subgrid), so the three tiles line up whatever their label
                     wraps to, and the lists start on one line beneath them. --}}
                <div wire:key="store-waiting-{{ $p['key'] }}" class="flex min-w-0 flex-col gap-4 lg:row-span-2 lg:grid lg:grid-rows-subgrid lg:gap-y-4 {{ $span }}" data-store-waiting="{{ $p['key'] }}">
                    <x-stat
                        :label="$p['label']"
                        :value="number_format($p['part']['count'])"
                        :meta="$p['part']['count'] > 0 ? __('Waiting') : __('Nothing waiting')"
                        :status="$p['part']['count'] > 0 ? 'warn' : null"
                        accent="amber"
                        icon="drawer"
                        :href="$p['href']"
                        :index="$loop->index"
                        :note="$p['note']"
                    />

                    {{-- Nothing waiting: the tile says so; no second line repeats it. --}}
                    @if ($p['part']['oldest'] !== [])
                        <ul class="flex flex-col">
                            @foreach ($p['part']['oldest'] as $row)
                                <li wire:key="store-waiting-{{ $p['key'] }}-{{ $row['id'] ?? $row['key'] }}" class="border-b border-line-soft py-3 first:pt-0 last:border-0 last:pb-0">
                                    <a @if ($row['url']) href="{{ $row['url'] }}" wire:navigate @endif class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                        <span class="min-w-0 text-body text-ink">
                                            @if ($p['key'] === 'orders')
                                                {{ $row['shop'] !== '' ? $row['shop'] : $row['number'] }}
                                                <span class="block text-sm text-ink-muted">{{ $row['number'] }}@if ($row['by'] !== '') · {{ __('placed by :name', ['name' => $row['by']]) }}@endif</span>
                                            @elseif ($p['key'] === 'requests')
                                                {{ $row['by'] !== '' ? $row['by'] : $row['number'] }}
                                                <span class="block text-sm text-ink-muted">{{ $row['number'] }} · {{ trans_choice('{1}1 item|[2,*]:count items', $row['items'], ['count' => $row['items']]) }}</span>
                                            @else
                                                {{ $row['kind'] === 'count' ? $row['title'] : __('Damaged or lost') }}
                                                <span class="block text-sm text-ink-muted">{{ implode(' · ', array_filter([$row['kind'] === 'count' ? null : $row['title'], $row['kind'] === 'count' ? null : $row['store'], $row['by']])) }}</span>
                                            @endif
                                        </span>
                                        <span class="t-num shrink-0 text-body text-ink-soft">
                                            @if ($p['key'] === 'orders')
                                                {{ Money::rupees((float) $row['amount']) }}
                                            @elseif ($p['key'] === 'requests')
                                                {{ $row['needed_by'] ? __('by :date', ['date' => Carbon::parse($row['needed_by'])->format('d/m/Y')]) : __('no date') }}
                                            @else
                                                {{ $row['amount'] !== null ? Money::rupees((float) $row['amount']) : ($row['since'] ? Carbon::parse($row['since'])->format('d/m/Y') : '') }}
                                            @endif
                                        </span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
</x-card>
