{{--
 | Stock out (Maal diya, §5.2) and store to store (§5.7) - M19-23.
 |
 | One drawer, the two kinds chosen at the top. No money anywhere on this
 | screen: only how many, against what the store has (the line editor shows
 | "Only 45 pcs in stock" in red and the form will not save). After a save
 | the number stays on the page with "Print slip", for the receiver to sign.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Stock out')"
        :subtitle="__('Things given from the store to a department or a member of staff, or moved to another store.')"
    >
        <x-slot:actions>
            <x-button wire:click="start('give')" wire:loading.attr="disabled" wire:target="start" dusk="stock-out-start">{{ __('Stock out (Maal diya)') }}</x-button>
            @if (count($stores) > 1)
                <x-button variant="ghost" wire:click="start('move')" wire:loading.attr="disabled" wire:target="start" dusk="stock-move-start">{{ __('Move to another store') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($savedId)
        @include('livewire.inventory.stock-out.saved')
    @endif

    @include('livewire.inventory.stock-out.today')

    @if ($showForm)
        <x-drawer wire:key="stock-out-drawer" close="close" :label="__('Stock out')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Stock out') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">
                    {{ $form['kind'] === 'move' ? __('Move to another store') : __('What was given') }}
                </h2>
            </x-slot:header>

            @include('livewire.inventory.stock-out.form')

            <x-slot:footer>
                <x-button type="submit" form="stock-out-form" wire:loading.attr="disabled" wire:target="save" dusk="stock-out-save">
                    <span wire:loading.remove wire:target="save">{{ __('Save') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
