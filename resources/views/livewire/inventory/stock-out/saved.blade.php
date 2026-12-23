{{--
 | The entry just saved: its number and "Print slip" stay here after the toast
 | has gone, so the receiver's slip can still be printed.
--}}
<div class="flex flex-col gap-4 border-l-[3px] border-l-success bg-success-fill px-5 py-4 sm:flex-row sm:items-center sm:justify-between" role="status" dusk="stock-out-saved">
    <div class="min-w-0">
        <p class="t-overline text-success">{{ __('Saved') }}</p>
        <p class="pt-1 text-body text-ink">
            <span class="t-num font-medium">{{ $savedNumber }}</span>
            {{ __('is saved. Print the slip for the receiver to sign.') }}
        </p>
    </div>
    <div class="flex flex-wrap gap-3">
        <x-button size="sm" :href="route('inventory.slip', $savedId)" target="_blank" dusk="stock-out-print">{{ __('Print slip') }}</x-button>
        <x-button size="sm" variant="ghost" wire:click="dismissSaved">{{ __('Close') }}</x-button>
    </div>
</div>
