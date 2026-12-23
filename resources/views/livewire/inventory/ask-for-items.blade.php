{{--
 | Ask for items (M19-31, inventory-module.md §5.8) - a teacher's own page,
 | made for a phone. One button opens the drawer; below, what they asked for
 | and what became of each. No stock figures and no money on this page.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Ask for items')"
        :subtitle="__('Ask the store for what you need. You will see here when it is given.')"
    >
        @if ($on)
            <x-slot:actions>
                <x-button wire:click="start" wire:loading.attr="disabled" wire:target="start" dusk="ask-start">{{ __('Ask for items') }}</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @unless ($on)
        <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-8" role="status" dusk="ask-off">
            <p class="t-overline text-ink-muted">{{ __('Not switched on') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('Your school does not take requests here yet. Please ask the store in person. The office can switch this on in Store setup.') }}</p>
        </div>
    @endunless

    @include('livewire.inventory.ask-for-items.mine')

    @if ($showForm)
        <x-drawer wire:key="ask-drawer" close="close" :label="__('Ask for items')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Ask the store') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('What do you need?') }}</h2>
            </x-slot:header>

            @include('livewire.inventory.ask-for-items.form')

            <x-slot:footer>
                <x-button type="submit" form="ask-form" wire:loading.attr="disabled" wire:target="send" dusk="ask-send">
                    <span wire:loading.remove wire:target="send">{{ __('Send') }}</span>
                    <span wire:loading wire:target="send">{{ __('Sending…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($cancelling !== null)
        @php $asked = collect($mine)->firstWhere('id', $cancelling); @endphp
        @if ($asked)
            <div wire:key="ask-cancel-dialog">
                <x-confirm
                    :title="__('Cancel :number?', ['number' => $asked['number']])"
                    :body="__('The store will not give these items. You can ask again later.')"
                    :confirm="__('Yes, cancel it')"
                    action="cancelRequest"
                    cancel="closeDialogs"
                />
            </div>
        @endif
    @endif
</div>
