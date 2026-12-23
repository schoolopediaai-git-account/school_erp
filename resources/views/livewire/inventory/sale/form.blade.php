{{--
 | The Sell drawer's form (Sale): the student, a set or items, how it is
 | paid, then the date, the store and a note.
--}}
@php
    $feeDues = $settings->allow_sale_to_fee_dues;
    $paidNow = $form['payment'] !== \App\Models\Inventory\StockEntry::PAY_FEE_DUES;
    $oneStore = count($stores) < 2;
@endphp

<form wire:submit="save" id="sale-form" class="flex flex-col gap-8">
    @include('livewire.inventory.sale.student')

    @if ($card)
        @if ($classKits->isNotEmpty() || $generalKits->isNotEmpty())
            @include('livewire.inventory.sale.kits')
        @endif

        <x-fieldset :title="__('Items')" :columns="1" :note="$this->stockLineRateIsEditable() ? __('The price is the item’s sale price. You may change it for this sale.') : __('The price is the item’s sale price, set on Store setup.')">
            @include('livewire.inventory.partials.stock-lines')
        </x-fieldset>

        <x-fieldset :title="__('Payment')" :columns="2">
            @if ($feeDues)
                <div class="sm:col-span-2">
                    <x-form.radio-group
                        name="form.payment"
                        :label="__('How is it paid?')"
                        :options="['now' => __('Paid now'), 'fee_dues' => __('Add to fee dues')]"
                        wire:model.live="form.payment"
                    />
                </div>
            @endif

            @if ($paidNow)
                <x-form.select name="form.payment_mode_code" :label="__('Paid by')" :options="$modes" :keyed="true" :placeholder="__('Choose how it was paid')" wire:model="form.payment_mode_code" lookup="payment_mode" required />
                <x-form.field name="form.payment_ref" :label="__('Reference (optional)')" :placeholder="__('UPI or cheque reference')" :helper="__('The UPI or cheque number, if any.')" wire:model="form.payment_ref" maxlength="60" autocomplete="off" />
            @else
                <div class="flex flex-col gap-1 border-l-[3px] border-l-copper bg-surface-tint px-5 py-3 sm:col-span-2" role="note" dusk="sale-fee-note">
                    <p class="t-overline text-copper-text">{{ __('Added to the fees') }}</p>
                    <p class="text-body leading-6 text-ink-soft">
                        {{ __('The total goes on :name’s fees as one line, “Store sale”. It is collected later at Collect fees, with the other fees. No money is taken now.', ['name' => $card['name']]) }}
                    </p>
                </div>
            @endif
        </x-fieldset>

        <x-fieldset :title="__('Date and note')" :columns="2">
            <x-form.date name="form.entry_date" range="past" :value="$form['entry_date']" :label="__('Date')" wire:model="form.entry_date" required />
            @if (! $oneStore)
                <x-form.select name="form.store_id" :label="__('From store')" :options="$stores" :keyed="true" wire:model.live="form.store_id" required />
            @endif
            <div class="sm:col-span-2">
                <x-form.textarea name="form.notes" :label="__('Note (optional)')" :rows="2" wire:model="form.notes" />
            </div>
        </x-fieldset>

        @error('form.store_id')
            @if ($oneStore)
                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @endif
        @enderror
    @endif
</form>
