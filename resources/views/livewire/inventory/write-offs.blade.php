{{--
 | Damaged or lost - Kharab / Kho gaya (§5.5, M19-28). One button opens the
 | drawer; the page lists the write-offs with their state in words.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Damaged or lost')"
        :subtitle="__('Things broken, expired or lost in the store. Small amounts go straight off the stock. Above the limit in settings, they wait to be passed.')"
    >
        <x-slot:actions>
            <x-button wire:click="start" wire:loading.attr="disabled" wire:target="start" dusk="write-off-start">{{ __('Damaged or lost (Kharab)') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    @include('livewire.inventory.write-offs.list')

    @if ($showForm)
        <x-drawer wire:key="write-off-drawer" close="close" :label="__('Damaged or lost')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Damaged or lost') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('What was damaged or lost') }}</h2>
            </x-slot:header>

            @include('livewire.inventory.write-offs.form')

            <x-slot:footer>
                <x-button type="submit" form="write-off-form" wire:loading.attr="disabled" wire:target="save,attachment" dusk="write-off-save">
                    <span wire:loading.remove wire:target="save">{{ $overLimit && ! $canApprove ? __('Send to be passed') : __('Save') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
