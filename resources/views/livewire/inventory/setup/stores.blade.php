{{-- Inventory setup: the Stores tab (M19-19). --}}
<x-card tone="raised" accent="stone" :lift="false">
    <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('Where stock is kept — the main store, the lab, the sports room.') }}</p>

    @if (! $settings->multiple_stores && $stores->isNotEmpty())
        <div class="mb-6 border-l-[3px] border-l-line bg-surface-tint px-5 py-4" role="note">
            <p class="text-body leading-6 text-ink-soft">
                {{ $canSettings
                    ? __('This school keeps one store. To add another, switch on “Several stores” on the Settings tab.')
                    : __('This school keeps one store. To add another, ask the admin to switch on “Several stores” in store settings.') }}
            </p>
        </div>
    @endif

    @if ($stores->isEmpty())
        <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
            <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No store yet. Add the place stock is kept, such as Main store.') }}</p>
            <x-button size="sm" wire:click="addStore">{{ __('Add store') }}</x-button>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
            <table class="w-full border-collapse text-body md:min-w-[36rem]" data-stack>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Store') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('In charge') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($stores as $store)
                        <tr wire:key="store-{{ $store->id }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-3 align-top" data-cell="identity">
                                <button type="button" wire:click="editStore({{ $store->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $store->name }}</button>
                                @if ($settings->default_store_id === $store->id || ! $store->is_active)
                                    <span class="t-overline block text-ink-muted">
                                        {{ collect([
                                            $settings->default_store_id === $store->id ? __('Usual') : null,
                                            ! $store->is_active ? __('Not in use') : null,
                                        ])->filter()->implode(' · ') }}
                                    </span>
                                @endif
                                @if ($store->notes)
                                    <span class="block text-sm text-ink-muted">{{ $store->notes }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('In charge') }}">{{ $store->incharge?->fullName() ?? '—' }}</td>
                            <td class="px-6 py-3 align-top" data-cell="actions">
                                <div class="flex items-center justify-end">
                                    <x-button size="sm" variant="ghost" wire:click="editStore({{ $store->id }})" dusk="edit-store-{{ $store->id }}">{{ __('Edit') }}</x-button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>
