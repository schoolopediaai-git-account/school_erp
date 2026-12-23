{{--
 | The sale just saved: its number stays here after the toast has gone, and
 | for a sale paid now its receipt (the entry's number is the receipt).
--}}
<div class="flex flex-col gap-4 border-l-[3px] border-l-success bg-success-fill px-5 py-4 sm:flex-row sm:items-center sm:justify-between" role="status" dusk="sale-saved">
    <div class="min-w-0">
        <p class="t-overline text-success">{{ __('Saved') }}</p>
        <p class="pt-1 text-body text-ink">
            <span class="t-num font-medium">{{ $savedNumber }}</span>
            {{ $savedPaidNow ? __('is saved. Print the receipt for the parent.') : __('is saved and added to the student’s fees.') }}
        </p>
    </div>
    <div class="flex flex-wrap gap-3">
        @if ($savedPaidNow && $canReceipt)
            <x-button size="sm" :href="route('inventory.slip', $savedId)" target="_blank" dusk="sale-print">{{ __('Print receipt') }}</x-button>
        @endif
        <x-button size="sm" variant="ghost" wire:click="dismissSaved">{{ __('Close') }}</x-button>
    </div>
</div>
