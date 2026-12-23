{{--
 | Back to the vendor, in a drawer: vendor, credit note / bill number, date,
 | store, then the shared line editor (against what the store holds).
 | Expects $vendors, $stores.
--}}
@php $oneStore = count($stores) < 2; @endphp

<x-drawer wire:key="returns-vendor-drawer" close="closeVendor" :label="__('Back to the shop')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Returns') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Back to the shop') }}</h2>
    </x-slot:header>

    <form wire:submit="saveVendor" id="returns-vendor-form" class="flex flex-col gap-8">
        <x-fieldset :title="__('Shop')" :columns="2">
            <x-form.select name="form.vendor_ledger_id" :label="__('Shop')" :options="$vendors" :keyed="true" :placeholder="__('Choose the shop')" wire:model="form.vendor_ledger_id" required />
            <x-form.field name="form.bill_no" :label="__('Shop’s return slip or bill number')" wire:model="form.bill_no" autocomplete="off" />
            <x-form.date name="form.entry_date" range="past" :value="$form['entry_date']" :label="__('Date')" wire:model="form.entry_date" required />
            @if (! $oneStore)
                <x-form.select name="form.store_id" :label="__('From store')" :options="$stores" :keyed="true" wire:model.live="form.store_id" required />
            @endif
        </x-fieldset>

        @if ($vendors === [])
            <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink">{{ __('There are no shops yet. Accounts adds them on the Vendors page.') }}</p>
        @endif

        @error('form.store_id')
            @if ($oneStore)
                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @endif
        @enderror

        <x-fieldset :title="__('Items going back')" :columns="1">
            @include('livewire.inventory.partials.stock-lines')
        </x-fieldset>

        <x-fieldset :title="__('Note')" :columns="1">
            <x-form.textarea name="form.notes" :label="__('Note (optional)')" :rows="2" wire:model="form.notes" />
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="returns-vendor-form" wire:loading.attr="disabled" wire:target="saveVendor" dusk="returns-vendor-save">
            <span wire:loading.remove wire:target="saveVendor">{{ __('Save') }}</span>
            <span wire:loading wire:target="saveVendor">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeVendor">{{ __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
