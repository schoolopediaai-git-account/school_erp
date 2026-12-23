{{--
 | Inventory setup: the Sets tab (M19-25) - "Class 5 uniform set" = shirt x 2
 | + tie + belt. Each set: its class (or every class), the fee head it is
 | paid through (if any) and its items. Everyone sees the list; adding and
 | changing a set needs inventory.settings.
--}}
@php
    $trim = fn ($q) => str_contains((string) $q, '.') ? rtrim(rtrim((string) $q, '0'), '.') : (string) $q;
@endphp

<x-card tone="raised" accent="stone" :lift="false">
    <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('A set puts several items on a sale with one tap — choose the sizes and save. A set paid through a fee head is given out on “Still to give” once that fee is paid.') }}</p>

    @if ($kits->isEmpty())
        <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
            <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">
                {{ $canSettings
                    ? __('No set yet. Add one such as “Class 5 uniform set” — shirt, pant, tie and belt — so a sale takes one tap.')
                    : __('No set yet. Ask the admin to add sets such as “Class 5 uniform set” in store setup.') }}
            </p>
            @if ($canSettings)
                <x-button size="sm" wire:click="addKit" dusk="add-first-kit">{{ __('Add set') }}</x-button>
            @endif
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
            <table class="w-full border-collapse text-body md:min-w-[44rem]" data-stack>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Set') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Paid through fee') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Items') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($kits as $kit)
                        @php
                            $summary = $kit->lines->map(fn ($l) => $l->item->name.' × '.$trim($l->qty));
                        @endphp
                        <tr wire:key="kit-{{ $kit->id }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-3 align-top" data-cell="identity">
                                @if ($canSettings)
                                    <button type="button" wire:click="editKit({{ $kit->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $kit->name }}</button>
                                @else
                                    <span class="font-medium text-ink">{{ $kit->name }}</span>
                                @endif
                                @unless ($kit->is_active)
                                    <span class="t-overline block text-ink-muted">{{ __('Not in use') }}</span>
                                @endunless
                            </td>
                            <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Class') }}">{{ $kit->schoolClass?->name ?? __('Every class') }}</td>
                            <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Paid through fee') }}">{{ $kit->fee_head_id !== null ? ($feeHeadNames[$kit->fee_head_id] ?? '—') : __('No — sold at the counter') }}</td>
                            <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Items') }}">
                                {{ $summary->take(4)->implode(', ') }}@if ($summary->count() > 4) {{ __('+:n more', ['n' => $summary->count() - 4]) }}@endif
                            </td>
                            <td class="px-6 py-3 align-top" data-cell="actions">
                                <div class="flex items-center justify-end">
                                    @if ($canSettings)
                                        <x-button size="sm" variant="ghost" wire:click="editKit({{ $kit->id }})" dusk="edit-kit-{{ $kit->id }}">{{ __('Edit') }}</x-button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>
