{{--
 | The order form, in a drawer: the shop, store, date and "send by", the
 | items from the shared line editor (rate filled from the last purchase),
 | and notes. "Save draft" keeps it to finish later; "Place the order" saves
 | and places it - above the order limit, from someone who may not pass
 | orders, it says "Send to be passed" instead.
 | Expects $vendors, $stores, $formTotal, $formWaits, $limit.
--}}
@php
    use App\Support\Fees\Money;

    $oneStore = count($stores) <= 1;
@endphp

<x-drawer wire:key="order-form-drawer" close="close" :label="__('Order to a shop')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ $editingId ? __('Change the order') : __('New order') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Order to a shop') }}</h2>
    </x-slot:header>

    @if ($prefillNote)
        <p class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-body text-ink" role="status" data-state="prefilled">{{ $prefillNote }}</p>
    @endif

    {{-- Enter never places an order by accident: the form does not submit;
         only the buttons below save. --}}
    <form x-on:submit.prevent id="order-form" class="flex flex-col gap-8">
        <x-fieldset :title="__('The order')" :columns="2">
            @if ($companies !== [])
                {{-- Multi-company: whose accounts the goods go in; the shop list follows it. --}}
                <x-form.select name="form.account_company_id" :label="__('School accounts')" :options="$companies" :keyed="true" wire:model.live="form.account_company_id" required :helper="__('Whose accounts the goods of this order go in.')" />
            @endif
            <x-form.select name="form.vendor_ledger_id" :label="__('Shop')" :options="$formVendors" :keyed="true" :placeholder="__('Choose the shop')" wire:model="form.vendor_ledger_id" required
                :helper="$formVendors === [] ? __('No shops yet - Accounts adds them on the Vendors page.') : null" />
            @if ($oneStore)
                <div>
                    <p class="t-overline text-ink-muted">{{ __('Deliver to') }}</p>
                    <p class="pt-3 text-body text-ink">{{ $stores[(int) $form['store_id']] ?? '—' }}</p>
                    @error('form.store_id')
                        <p class="pt-2 font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
            @else
                <x-form.select name="form.store_id" :label="__('Deliver to (store)')" :options="$stores" :keyed="true" wire:model.live="form.store_id" required />
            @endif
            <x-form.date name="form.order_date" range="past" :value="$form['order_date']" :label="__('Order date')" wire:model="form.order_date" required />
            <x-form.date name="form.expected_on" range="future" :value="$form['expected_on']" :label="__('Send by (optional)')" wire:model="form.expected_on" :helper="__('The day you want the goods. It prints on the order.')" />
        </x-fieldset>

        <x-fieldset :title="__('Items')" :columns="1">
            @include('livewire.inventory.partials.stock-lines')
        </x-fieldset>

        <x-fieldset :title="__('Notes')" :columns="1">
            <x-form.textarea name="form.notes" :label="__('Note for the shop')" rows="2" wire:model="form.notes" :helper="__('Optional. It prints on the order - like “Deliver before 10 am”.')" />
        </x-fieldset>

        @if ($formWaits)
            <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink" role="status" data-state="needs-passing">
                {{ __('This order is more than :limit. When you place it, it will wait to be passed before it can go to the shop.', ['limit' => Money::rupees((float) $limit)]) }}
            </p>
        @endif
    </form>

    <x-slot:footer>
        <x-button wire:click="savePlace" wire:loading.attr="disabled" wire:target="savePlace,saveDraft" dusk="order-place">
            <span wire:loading.remove wire:target="savePlace">{{ $formWaits ? __('Send to be passed') : __('Place the order') }}</span>
            <span wire:loading wire:target="savePlace">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="saveDraft" wire:loading.attr="disabled" wire:target="savePlace,saveDraft" dusk="order-draft">
            <span wire:loading.remove wire:target="saveDraft">{{ __('Save draft') }}</span>
            <span wire:loading wire:target="saveDraft">{{ __('Saving…') }}</span>
        </x-button>
        @if ($lines !== [])
            <p class="t-num self-center text-body text-ink-soft">{{ __('Total') }} <span class="font-medium text-ink">{{ Money::rupees((float) $formTotal) }}</span></p>
            <x-button
                variant="ghost"
                wire:click="close"
                wire:confirm="{{ trans_choice('{1}The item you added is not saved and will be dropped.|[2,*]The :count items you added are not saved and will be dropped.', count($lines), ['count' => count($lines)]) }}"
                data-confirm-title="{{ __('Close without saving?') }}"
                data-confirm-label="{{ __('Close and drop') }}"
                data-confirm-danger="true"
                class="ml-auto"
            >{{ __('Cancel') }}</x-button>
        @else
            <x-button variant="ghost" wire:click="close" class="ml-auto">{{ __('Cancel') }}</x-button>
        @endif
    </x-slot:footer>
</x-drawer>
