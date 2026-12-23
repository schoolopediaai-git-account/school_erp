{{--
 | A vendor's pending Purchase bill in three steps (Accounts\SupplierBill),
 | in Tally's words (M10-64): party, Bill No., ledger, Opening Balance.
--}}
@php
    use App\Livewire\Accounts\SupplierBill;

    $steps = [
        ['label' => __('Party'), 'caption' => __('Sundry Creditor')],
        ['label' => __('Bill details'), 'caption' => __('Bill no., date, amount')],
        ['label' => __('Review & save'), 'caption' => __('Check before saving')],
    ];
    $passed = $saved ? [1, 2, 3] : range(1, $step - 1);
@endphp

<div class="flex flex-col gap-8">
    <x-page-header :title="__('Purchase bill')" :subtitle="__('A pending bill (New Ref), current or old. Pay it later from Vendors → Payment.')" />

    <x-steps-bar
        :steps="collect($steps)->map(fn (array $s, int $i) => $s + ($saved ? [] : ['action' => 'goToStep('.($i + 1).')']))->all()"
        :current="$saved ? 3 : $step"
        :passed="$passed"
        :label="__('Bill steps')"
    />

    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        @if ($saved)
            {{-- ------------------------------------------------ done --}}
            <div class="flex flex-col items-start gap-5 py-4">
                <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('Bill saved') }}</span>
                <p class="text-lead text-ink">
                    {{ __('Pending amount for :name: :amount (Bill No. :no).', ['name' => $shopName, 'amount' => SupplierBill::rupees((string) $saved->amount), 'no' => $saved->reference]) }}
                </p>
                <p class="text-body text-ink-muted">{{ __('Pay it from Vendors → Payment (Agst Ref).') }}</p>
                <div class="flex flex-wrap gap-3">
                    <x-button wire:click="another">{{ __('Add another bill') }}</x-button>
                    <x-button variant="ghost" href="{{ route('accounts.vendors', ['vendor' => $savedVendor, 'panel' => 'pay']) }}" wire:navigate>{{ __('Pay now') }}</x-button>
                    <x-button variant="ghost" href="{{ route('accounts.vendors', ['vendor' => $savedVendor, 'panel' => 'detail']) }}" wire:navigate>{{ __('View vendor') }}</x-button>
                </div>
            </div>
        @elseif ($step === 1)
            {{-- ------------------------------------------------ 1. vendor --}}
            <form wire:submit="next" class="flex flex-col gap-8">
                <x-fieldset :title="__('Party')" :note="__('The Sundry Creditor ledger credited with the bill.')" :columns="1">
                    <x-form.radio-group name="who" :label="__('Vendor')"
                        :options="['list' => __('Existing vendor'), 'new' => __('New vendor')]" wire:model.live="who" />

                    @if ($who === 'new')
                        <x-form.field name="newName" :label="__('Vendor name')" wire:model="newName" required />
                        <x-form.field name="newPhone" type="tel" :label="__('Mobile number')" :helper="__('Optional.')" wire:model="newPhone" />
                    @else
                        @if ($vendorOptions === [])
                            <p class="text-body text-ink-muted">{{ __('No vendors yet. Choose New vendor above.') }}</p>
                        @endif
                        <x-form.select name="vendorId" :label="__('Vendor name')" :options="$vendorOptions" :placeholder="__('Select vendor')" wire:model="vendorId" required />
                    @endif
                </x-fieldset>

                <div class="flex flex-wrap gap-3">
                    <x-button type="submit">{{ __('Next') }}</x-button>
                </div>
            </form>
        @elseif ($step === 2)
            {{-- ------------------------------------------------ 2. bill details --}}
            <form wire:submit="next" class="flex flex-col gap-8">
                <x-fieldset :title="__('Bill details')" :note="__('As printed on the bill of :name.', ['name' => $shopName])" :columns="1">
                    <x-form.field name="billNo" :label="__('Supplier Invoice No.')" wire:model="billNo" required />
                    <x-form.date name="billDate" range="past" :value="$billDate ?: null" :label="__('Bill date')"
                        :helper="__('The date printed on the bill, even if it is old.')" wire:model.live="billDate" required />
                    <x-form.money name="amount" :label="__('Bill amount')" wire:model.blur="amount" required />
                    <x-form.select name="ledgerId" :label="__('Expense ledger')" :options="$ledgerOptions" :placeholder="__('Select')"
                        :helper="__('Debited — e.g. Stationery, Repairs, Electricity.')" wire:model="ledgerId" required />
                    <x-form.field name="note" :label="__('Narration')" :helper="__('Optional. e.g. 20 boxes of chalk.')" wire:model="note" />

                    @if ($askOpening)
                        {{-- Only a bill dated before go-live, of a vendor the
                             opening balances say the school owed. --}}
                        <div class="flex flex-col gap-3 border border-line bg-surface-tint px-4 py-4">
                            <p class="text-body text-ink">
                                {{ __('This bill is dated before :date, the Books Beginning date.', ['date' => $goLiveOn->format('d/m/Y')]) }}
                            </p>
                            <x-form.radio-group name="inOpening"
                                :label="__('Is this bill already in the Opening Balance of :name?', ['name' => $shopName])"
                                :options="['yes' => __('Yes, included'), 'no' => __('No, not included')]"
                                wire:model="inOpening" required />
                        </div>
                    @endif
                </x-fieldset>

                <div class="flex flex-wrap gap-3">
                    <x-button type="submit">{{ __('Next') }}</x-button>
                    <x-button variant="ghost" wire:click="back">{{ __('Back') }}</x-button>
                </div>
            </form>
        @else
            {{-- ------------------------------------------------ 3. review --}}
            <div class="flex flex-col gap-8">
                <x-fieldset :title="__('Review & save')" :note="__('Check the details. To change anything, press Back.')" :columns="1">
                    <dl class="grid grid-cols-1 gap-x-8 gap-y-4 sm:grid-cols-2">
                        @foreach ([
                            __('Vendor') => $shopName.($who === 'new' ? ' '.__('(new vendor)') : ''),
                            __('Bill No.') => $billNo,
                            __('Bill date') => \Carbon\Carbon::parse($billDate)->format('d/m/Y'),
                            __('Bill amount') => SupplierBill::rupees($amount),
                            __('Expense ledger') => $what,
                            __('Narration') => $note !== '' ? $note : '—',
                        ] as $term => $value)
                            <div>
                                <dt class="t-overline text-ink-muted">{{ $term }}</dt>
                                <dd class="pt-1 text-body text-ink">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </x-fieldset>

                @if ($way === SupplierBill::IN_OPENING)
                    <div class="flex flex-col items-start gap-3 border border-line bg-surface-tint px-4 py-4">
                        <p class="text-body text-ink">{{ __('This bill is already in the Opening Balance. Do not add it here, or it will be counted twice.') }}</p>
                        @if ($canOpening)
                            <p class="text-body text-ink-muted">{{ __('Add it under Opening bills, against :name.', ['name' => $shopName]) }}</p>
                            <x-button size="sm" href="{{ route('accounts.opening-bills') }}" wire:navigate>{{ __('Go to Opening bills') }}</x-button>
                        @else
                            <p class="text-body text-ink-muted">{{ __('Ask the accountant to add it under Opening bills.') }}</p>
                        @endif
                    </div>
                    <div><x-button variant="ghost" wire:click="back">{{ __('Back') }}</x-button></div>
                @else
                    <p class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-body text-ink">
                        @if ($way === SupplierBill::AS_OLD)
                            {{ __('This bill falls in a closed month or year. It will be posted on :date to Prior period expense; the bill keeps its own date.', ['date' => \Carbon\Carbon::parse($postOn)->format('d/m/Y')]) }}
                        @else
                            {{ __('It will be posted on the bill date, :date.', ['date' => \Carbon\Carbon::parse($billDate)->format('d/m/Y')]) }}
                        @endif
                    </p>

                    <div class="flex flex-wrap gap-3">
                        <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">
                            <span wire:loading.remove wire:target="save">{{ __('Save bill') }}</span>
                            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                        </x-button>
                        <x-button variant="ghost" wire:click="back">{{ __('Back') }}</x-button>
                    </div>
                @endif
            </div>
        @endif
    </x-card>
</div>
