{{-- Inventory setup: the Units tab (M19-19). --}}
@php $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.'); @endphp

<x-card tone="raised" accent="stone" :lift="false">
    <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('What items are counted in. A pack, like a box of 10 pcs, can be typed on Stock in — the stock is still counted in pcs.') }}</p>

    @if ($units->isEmpty())
        <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
            <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No units yet. Add one, such as pcs.') }}</p>
            <x-button size="sm" wire:click="addUnit">{{ __('Add unit') }}</x-button>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
            <table class="w-full border-collapse text-body md:min-w-[36rem]" data-stack>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Unit') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Counted as') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Parts allowed') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($units as $unit)
                        <tr wire:key="unit-{{ $unit->id }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-3 align-top" data-cell="identity">
                                <button type="button" wire:click="editUnit({{ $unit->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text"><span class="t-num">{{ $unit->code }}</span> · {{ $unit->name }}</button>
                                @unless ($unit->is_active)
                                    <span class="t-overline block text-ink-muted">{{ __('Not in use') }}</span>
                                @endunless
                            </td>
                            <td class="t-num px-4 py-3 align-top text-ink-soft" data-label="{{ __('Counted as') }}">
                                @if ($unit->isBase())
                                    {{ __('Plain unit') }}
                                @else
                                    {{ __('1 :pack = :factor :base', ['pack' => $unit->code, 'factor' => $qty($unit->factor), 'base' => $unit->baseUnit?->code]) }}
                                @endif
                            </td>
                            <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Parts allowed') }}">{{ $unit->allows_fraction ? __('Yes, like 1.5') : __('Whole numbers') }}</td>
                            <td class="px-6 py-3 align-top" data-cell="actions">
                                <div class="flex items-center justify-end">
                                    <x-button size="sm" variant="ghost" wire:click="editUnit({{ $unit->id }})" dusk="edit-unit-{{ $unit->id }}">{{ __('Edit') }}</x-button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>
