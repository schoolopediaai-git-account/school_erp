{{-- "Start a count": which store, which day. Expects $stores. --}}
<x-drawer wire:key="count-start-drawer" close="cancelStart" :label="__('Start a count')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Stock count') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Start a count') }}</h2>
    </x-slot:header>

    <form wire:submit="startCount" id="count-start-form" class="flex flex-col gap-8">
        <x-fieldset :title="__('Which store')" :columns="2" :note="__('The sheet lists everything the store should have right now. Count with the store shut: anything given out or received while you count makes the difference wrong.')">
            <x-form.select name="start.store_id" :label="__('Store')" :options="$stores" :keyed="true" :placeholder="__('Choose the store')" wire:model="start.store_id" required />
            <x-form.date name="start.counted_on" range="past" :value="$start['counted_on']" :label="__('Date')" wire:model="start.counted_on" required />
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="count-start-form" wire:loading.attr="disabled" wire:target="startCount" dusk="count-start-save">
            <span wire:loading.remove wire:target="startCount">{{ __('Start counting') }}</span>
            <span wire:loading wire:target="startCount">{{ __('Starting…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="cancelStart">{{ __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
