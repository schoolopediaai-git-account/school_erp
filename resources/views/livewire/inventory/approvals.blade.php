{{--
 | Inventory approvals (M19-28): pending write-offs and submitted counts in
 | one list, oldest first. A row opens the drawer with its full detail;
 | Approve / Reject through the app's own dialog.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Pass or refuse')"
        :subtitle="__('Damaged or lost entries above the limit, and stock counts, wait here. Nothing moves in the stock until you pass them.')"
    />

    <x-card :title="__('Waiting for you')" :lift="false" tone="raised" accent="copper" class="min-w-0">
        @if ($rows->isEmpty())
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('All clear') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('Nothing is waiting to be passed. Damaged or lost entries above the limit, and stock counts sent in, show here.') }}</p>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1" dusk="approvals-table">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 text-ink-muted">{{ __('What') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Date') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Store') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Details') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('By') }}</th>
                            <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr wire:key="approval-{{ $row['key'] }}" class="u-row border-b border-line-soft last:border-0">
                                <td class="px-6 py-3 align-top" data-cell="identity">
                                    <button type="button" wire:click="show('{{ $row['key'] }}')" class="t-num block text-left font-medium text-ink underline-offset-4 hover:underline">{{ $row['title'] }}</button>
                                    <span class="t-overline block text-ink-muted">{{ $row['kind'] }}</span>
                                </td>
                                <td class="t-num px-4 py-3 align-top whitespace-nowrap text-ink-soft" data-label="{{ __('Date') }}">{{ $row['date']->format('d/m/Y') }}</td>
                                <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Store') }}">{{ $row['store'] }}</td>
                                <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Details') }}">
                                    <span class="block">{{ $row['what'] }}</span>
                                    @if ($row['value'] !== '')<span class="t-num block font-medium text-ink">{{ $row['value'] }}</span>@endif
                                </td>
                                <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('By') }}">{{ $row['by'] ?: '—' }}</td>
                                <td class="px-6 py-3 text-right align-top whitespace-nowrap" data-cell="actions">
                                    <x-button size="sm" variant="ghost" wire:click="show('{{ $row['key'] }}')" :active="$open === $row['key']" dusk="approval-open-{{ $row['key'] }}">{{ __('Review') }}</x-button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>

    @if ($entry || $count)
        @include('livewire.inventory.approvals.drawer')
    @endif

    @if (($entry || $count) && $approving)
        @include('livewire.inventory.approvals.approve')
    @endif

    @if (($entry || $count) && $rejecting)
        @include('livewire.inventory.approvals.reject')
    @endif
</div>
