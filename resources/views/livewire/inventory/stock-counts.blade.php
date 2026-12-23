{{--
 | Stock count - Ginti karo (§5.6, M19-28). The counts, newest first;
 | "Start a count" picks a store, and the count sheet opens in a drawer.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Stock count')"
        :subtitle="__('Count what is really on the shelves. Differences from the computer go to be passed, and the stock is put right when they are passed.')"
    >
        <x-slot:actions>
            <x-button wire:click="askStart" wire:loading.attr="disabled" wire:target="askStart" dusk="count-start">{{ __('Start a count') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    @include('livewire.inventory.stock-counts.list')

    @if ($starting)
        @include('livewire.inventory.stock-counts.start')
    @endif

    @if ($count)
        @include('livewire.inventory.stock-counts.sheet')
    @endif

    @if ($count && $approving)
        @include('livewire.inventory.stock-counts.approve')
    @endif

    @if ($count && $rejecting)
        @include('livewire.inventory.stock-counts.reject')
    @endif
</div>
