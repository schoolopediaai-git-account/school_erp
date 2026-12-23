{{-- Back to the vendor: what it does, and the button that opens the form. --}}
<x-card :lift="false" tone="raised" accent="copper">
    <div class="flex flex-col items-start gap-4 sm:flex-row sm:items-center sm:justify-between">
        <p class="text-body text-ink-soft">{{ __('Faulty or extra stock sent back to the shop it came from. The stock goes down by what it cost. Write the shop’s return slip or bill number so Accounts can match it.') }}</p>
        <x-button wire:click="startVendor" wire:loading.attr="disabled" wire:target="startVendor" dusk="returns-vendor-start">{{ __('Return to a shop') }}</x-button>
    </div>
</x-card>
