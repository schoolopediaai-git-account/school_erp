{{--
 | Vendors (M10-20).
 |
 | The list stays on the page; one side panel opens over it for a vendor
 | (open bills, statement, ageing), the vendor's details, a new bill, or a
 | payment. Every figure is VendorService's - nothing on this page is a
 | balance somebody typed.
--}}
@php
    use App\Services\Accounts\LedgerBalanceService;
    use App\Support\Fees\Money;

    // Figures in a column as Tally writes them - "25,000.00", "25,000.00 Cr"
    // (LedgerBalanceService, M10-64); ₹ only inside a sentence.
    $rupees = fn ($v) => Money::rupees((float) $v);
    $amt = fn ($v) => LedgerBalanceService::grouped((string) $v);
    $drcr = fn (string $b) => LedgerBalanceService::drCr($b);
    $date = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y');
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Vendors')"
        :subtitle="__('Sundry Creditors — bill-wise outstanding across financial years, Purchase bills and Payments.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding">{{ __('Add vendor') }}</x-button>
            <x-button variant="ghost" wire:click="startBill" wire:loading.attr="disabled" wire:target="startBill">{{ __('Purchase bill') }}</x-button>
            <x-button wire:click="startPay" wire:loading.attr="disabled" wire:target="startPay">{{ \App\Models\Accounts\Voucher::label('PV') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-card :title="__('Vendors')" tone="raised" accent="copper" :lift="false">
        <div class="mb-5 flex flex-wrap items-end gap-4 border-b border-line-soft pb-5">
            <div class="w-full sm:w-64">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('Name, phone, GSTIN, bill or vch no., amount')" wire:model.live.debounce.400ms="search" />
            </div>
        </div>

        <div wire:loading.class="opacity-60" wire:target="search,gotoPage,nextPage,previousPage">
            @if ($vendors->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    @if (trim($search) !== '')
                        <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                        <p class="text-body text-ink-soft">{{ __('No vendor, bill, voucher or amount matches “:q”.', ['q' => trim($search)]) }}</p>
                        <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
                    @else
                        <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No vendors yet. Add each supplier as a party ledger under Sundry Creditors, then enter Purchase bills.') }}</p>
                        <x-button size="sm" wire:click="startAdding">{{ __('Add vendor') }}</x-button>
                    @endif
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Vendor') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Pending bills') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Advance') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Oldest bill') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($vendors as $row)
                                @php
                                    $sum = $summaries[$row->id];
                                    $age = $sum['oldest'] ? (int) \Illuminate\Support\Carbon::parse($sum['oldest'])->diffInDays(today()) : null;
                                @endphp
                                <tr wire:key="vendor-{{ $row->id }}" @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-sunk' => $vendorId === $row->id])>
                                    <td class="px-6 py-4 align-top" data-cell="identity">
                                        <button type="button" wire:click="open({{ $row->id }})" class="text-left font-medium text-ink hover:text-copper-text">{{ $row->name }}</button>
                                    </td>
                                    <td class="t-num px-4 py-4 text-right align-top text-ink" data-label="{{ __('Pending bills') }}">
                                        {{ bccomp($sum['bills'], '0', 2) > 0 ? $amt($sum['bills']) : '—' }}
                                    </td>
                                    <td class="t-num px-4 py-4 text-right align-top text-ink-soft" data-label="{{ __('Advance') }}">
                                        {{ bccomp($sum['advances'], '0', 2) > 0 ? $amt($sum['advances']) : '—' }}
                                    </td>
                                    <td class="px-4 py-4 align-top" data-label="{{ __('Oldest bill') }}">
                                        @if ($age !== null)
                                            <span class="t-num block text-ink">{{ $date($sum['oldest']) }}</span>
                                            <span @class(['t-overline block', 'text-error' => $age > 90, 'text-warning' => $age > 60 && $age <= 90, 'text-ink-muted' => $age <= 60])>
                                                {{ trans_choice('{0}today|{1}1 day old|[2,*]:count days old', $age, ['count' => $age]) }}
                                            </span>
                                        @else
                                            <span class="text-ink-muted">{{ __('Nil') }}</span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4 text-right align-top whitespace-nowrap" data-cell="actions">
                                        <div class="flex flex-wrap justify-end gap-2">
                                            <x-button size="sm" variant="ghost" wire:click="startBill({{ $row->id }})">{{ \App\Models\Accounts\Voucher::label('PU') }}</x-button>
                                            <x-button size="sm" wire:click="startPay({{ $row->id }})">{{ \App\Models\Accounts\Voucher::label('PV') }}</x-button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($vendors->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $vendors->links() }}</div>
                @endif
            @endif
        </div>
    </x-card>

    {{-- =============================================================== panel --}}
    @if ($drawer === 'detail' && $vendor)
        <x-drawer wire:key="vendors-drawer" close="close" :label="__('Vendor :name', ['name' => $vendor->name])">
            <x-slot:header>
                <div class="flex flex-col gap-4">
                    <div class="min-w-0">
                        <p class="t-overline text-ink-muted">{{ __('Vendor') }}</p>
                        <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink">{{ $vendor->name }}</h2>
                        <p class="t-num pt-2 text-sm break-words text-ink-soft">
                            {{ collect([$profile?->phone ? '+91 '.$profile->phone : null, $profile?->gstin ? 'GSTIN '.$profile->gstin : null, $profile?->pan ? 'PAN '.$profile->pan : null, $profile?->tds_rate !== null ? __('TDS :rate%', ['rate' => rtrim(rtrim((string) $profile->tds_rate, '0'), '.')]) : null])->filter()->implode(' · ') ?: __('No contact details yet') }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-x-6 gap-y-2 border-b border-line" role="tablist">
                        @foreach (['bills' => __('Bill-wise'), 'statement' => __('Ledger Vouchers'), 'ageing' => __('Ageing')] as $key => $label)
                            <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="showTab('{{ $key }}')" @class([
                                't-label -mb-px border-b-2 pb-2 text-sm transition-colors',
                                'border-copper text-copper-text' => $tab === $key,
                                'border-transparent text-ink-muted hover:text-ink' => $tab !== $key,
                            ])>{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
            </x-slot:header>

            <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
                <x-stat :label="__('Closing Balance')" :value="$drcr($balance)" :meta="bccomp($balance, '0', 2) < 0 ? __('Payable to the vendor') : (bccomp($balance, '0', 2) > 0 ? __('Receivable from the vendor') : __('Nil'))"
                    :note="__('Vendor ledger closing balance. Cr is what we owe them.')" />
                <x-stat :label="__('Pending bills')" :value="(string) count(array_filter($outstanding, fn ($r) => $r['item']->kind === 'bill'))"
                    :note="__('Purchase bills not yet fully paid. Advances not counted.')"
                    :click="'pickBills'" :picked="$card === 'bills'" />
            </div>

            @if ($tab === 'bills')
                <x-fieldset id="card-list" class="scroll-mt-4" :title="__('Pending bills and advances')" :note="__('Bill-wise, from every financial year; an earlier year’s bill is tagged.')" :columns="1">
                    <x-card-filter-chip :label="$this->cardLabel()" />
                    {{-- The "Pending bills" tile picked: only the bills it counts. --}}
                    @forelse ($card === 'bills' ? array_values(array_filter($outstanding, fn ($r) => $r['item']->kind === 'bill')) : $outstanding as $row)
                        @php $item = $row['item']; @endphp
                        <div wire:key="open-{{ $item->id }}" class="flex flex-col gap-3 border-b border-line-soft py-3 last:border-0">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="flex flex-wrap items-center gap-2 text-body text-ink">
                                        @if ($item->kind === 'bill')
                                            <span class="font-medium">{{ __('Bill :no', ['no' => $item->reference]) }}</span>
                                        @else
                                            <span class="font-medium">{{ __('Advance') }}</span>
                                            <span class="t-overline bg-surface-tint px-2 py-0.5 text-copper-text">{{ __('Dr') }}</span>
                                        @endif
                                        @if ($row['previous_year'])
                                            <span class="t-overline bg-amber-fill px-2 py-0.5 text-copper-text">{{ __('Previous year · :fy', ['fy' => $row['year']]) }}</span>
                                        @endif
                                    </p>
                                    <p class="t-num text-sm text-ink-muted">
                                        {{ $date($item->item_date) }} · {{ trans_choice('{0}today|{1}1 day old|[2,*]:count days old', $row['age_days'], ['count' => $row['age_days']]) }} · {{ $item->voucher?->number }}
                                    </p>
                                </div>
                                <div class="text-right">
                                    <p class="t-num text-body font-medium text-ink">{{ $amt($row['remaining']) }}</p>
                                    @if (bccomp($row['settled'], '0', 2) !== 0)
                                        <p class="t-num text-sm text-ink-muted">{{ __('of :amount', ['amount' => $amt($item->amount)]) }}</p>
                                    @endif
                                </div>
                            </div>

                            @if ($item->kind === 'bill')
                                @if ($cancellingBillId === $item->id)
                                    <div class="flex flex-col gap-3 border-l-[3px] border-l-error bg-surface-alt px-4 py-3">
                                        <p class="text-sm text-ink">{{ __('This will cancel bill :no for :amount and post a reversal voucher.', ['no' => $item->reference, 'amount' => $rupees($item->amount)]) }}</p>
                                        <x-form.field name="cancelReason" :label="__('Reason')" wire:model="cancelReason" required />
                                        <div class="flex flex-wrap gap-2">
                                            <x-button size="sm" variant="danger" wire:click="cancelBill" wire:loading.attr="disabled" wire:target="cancelBill">{{ __('Cancel the bill') }}</x-button>
                                            <x-button size="sm" variant="ghost" wire:click="$set('cancellingBillId', null)">{{ __('Cancel') }}</x-button>
                                        </div>
                                    </div>
                                @elseif ($discountBillId === $item->id)
                                    <div class="flex flex-col gap-3 border-l-[3px] border-l-amber bg-surface-alt px-4 py-3">
                                        <p class="text-sm text-ink">{{ __('The :amount left on bill :no will be written off as a discount received from the vendor.', ['no' => $item->reference, 'amount' => $rupees($row['remaining'])]) }}</p>
                                        <x-form.field name="discountReason" :label="__('Reason')" wire:model="discountReason" required />
                                        <div class="flex flex-wrap gap-2">
                                            <x-button size="sm" wire:click="settleDiscount" wire:loading.attr="disabled" wire:target="settleDiscount">{{ __('Settle as discount') }}</x-button>
                                            <x-button size="sm" variant="ghost" wire:click="$set('discountBillId', null)">{{ __('Cancel') }}</x-button>
                                        </div>
                                    </div>
                                @else
                                    <div class="flex flex-wrap gap-x-5 gap-y-1">
                                        @if (bccomp($row['settled'], '0', 2) === 0)
                                            <button type="button" wire:click="askCancelBill({{ $item->id }})" class="t-label text-error">{{ __('Cancel bill') }}</button>
                                        @endif
                                        @if ($canDiscount)
                                            <button type="button" wire:click="askDiscount({{ $item->id }})" class="t-label text-ink-muted transition-colors hover:text-copper">{{ __('Settle rest as discount') }}</button>
                                        @endif
                                    </div>
                                @endif
                            @endif
                        </div>
                    @empty
                        <p class="text-body text-ink-muted">{{ $card === 'bills' ? __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) : __('No pending bills.') }}</p>
                    @endforelse

                    @if (collect($outstanding)->contains(fn ($r) => $r['item']->kind === 'advance') && collect($outstanding)->contains(fn ($r) => $r['item']->kind === 'bill'))
                        <div>
                            <x-button size="sm" variant="ghost" wire:click="applyAdvances" wire:loading.attr="disabled" wire:target="applyAdvances">{{ __('Adjust advance against oldest bills') }}</x-button>
                        </div>
                    @endif
                </x-fieldset>
            @elseif ($tab === 'statement' && $statement)
                <x-fieldset :title="__('Ledger Vouchers')" :note="__('From :from to :to. A Cr balance is payable to the vendor.', ['from' => $date($statementRangeFrom), 'to' => $date($statementRangeTo)])" :columns="1">
                    @include('livewire.accounts.partials.statement-period', ['from' => $statementRangeFrom, 'to' => $statementRangeTo])
                    @if (trim($statementSearch) !== '' && $statement['total'] > 0)
                        <p class="t-label text-ink-muted" role="status">
                            {{ __('Filtered: :count of :total entries. Opening and closing are for all entries.', ['count' => $statement['lines']->total(), 'total' => $statement['total']]) }}
                        </p>
                    @endif
                    <div class="overflow-x-auto" wire:loading.class="opacity-60" wire:target="statementSearch, statementFrom, statementTo, statementQuick, gotoPage, nextPage, previousPage">
                        <table class="w-full min-w-[36rem] border-collapse text-body" data-stack data-pin="1">
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                                    <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Particulars') }}</th>
                                    <th class="t-overline px-3 py-3 text-right font-medium text-ink-muted">{{ __('Debit') }}</th>
                                    <th class="t-overline px-3 py-3 text-right font-medium text-ink-muted">{{ __('Credit') }}</th>
                                    <th class="t-overline px-3 py-3 text-right font-medium text-ink-muted">{{ __('Balance') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr class="border-b border-line-soft">
                                    <td data-cell="identity" class="px-3 py-3 text-ink-soft" colspan="4">{{ __('Opening Balance') }}</td>
                                    <td data-label="{{ __('Balance') }}" class="t-num px-3 py-3 text-right text-ink">{{ $drcr($statement['opening']) }}</td>
                                </tr>
                                @forelse ($statement['lines']->items() as $i => $line)
                                    <tr class="border-b border-line-soft" wire:key="st-{{ $line['voucher_id'] }}-{{ $i }}">
                                        <td data-cell="identity" class="t-num px-3 py-3 whitespace-nowrap text-ink">{{ $date($line['date']) }}</td>
                                        <td data-label="{{ __('Particulars') }}" class="px-3 py-3">
                                            <span class="t-num block text-ink">{{ $line['number'] }} · {{ \App\Models\Accounts\Voucher::label($line['type']) }}</span>
                                            <span class="block text-sm text-ink-muted">{{ $line['narration'] }}</span>
                                            @if ($line['status'] === 'cancelled')
                                                <span class="t-overline text-error">{{ __('Cancelled') }}</span>
                                            @endif
                                        </td>
                                        <td data-label="{{ __('Debit') }}" class="t-num px-3 py-3 text-right text-ink">{{ bccomp($line['debit'], '0', 2) > 0 ? $amt($line['debit']) : '—' }}</td>
                                        <td data-label="{{ __('Credit') }}" class="t-num px-3 py-3 text-right text-ink">{{ bccomp($line['credit'], '0', 2) > 0 ? $amt($line['credit']) : '—' }}</td>
                                        <td data-label="{{ __('Balance') }}" class="t-num px-3 py-3 text-right text-ink-soft">{{ $drcr($line['balance']) }}</td>
                                    </tr>
                                @empty
                                    <tr class="border-b border-line-soft">
                                        <td colspan="5" class="px-3 py-3 text-ink-soft">{{ trim($statementSearch) !== '' ? __('No entries match ":term".', ['term' => trim($statementSearch)]) : __('No vouchers for this vendor from :from to :to.', ['from' => $date($statementRangeFrom), 'to' => $date($statementRangeTo)]) }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                            <tfoot>
                                <tr class="border-t-2 border-ink font-medium text-ink">
                                    <th scope="row" colspan="4" class="px-3 py-3 text-left">{{ __('Closing Balance') }}</th>
                                    <td class="t-num px-3 py-3 text-right">{{ $drcr($statement['closing']) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    @if ($statement['lines']->hasPages())
                        <div class="border-t border-line-soft pt-5">{{ $statement['lines']->links() }}</div>
                    @endif
                </x-fieldset>
            @elseif ($tab === 'ageing' && $ageing)
                <x-fieldset :title="__('Ageing')" :note="__('Open bills by age, counted from the date on each bill. A new financial year does not reset it.')" :columns="1">
                    @php $max = max(array_map(fn ($v) => (float) $v, $ageing['buckets'])) ?: 1; $n = 0; @endphp
                    <div class="flex flex-col gap-4">
                        @foreach ($ageing['buckets'] as $bucket => $amount)
                            <div wire:key="age-{{ $bucket }}" class="flex flex-col gap-1">
                                <div class="flex items-baseline justify-between gap-3">
                                    <span class="t-label text-sm text-ink-soft">{{ $bucket === '90+' ? __('Over 90 days') : __(':range days', ['range' => str_replace('-', '–', $bucket)]) }}</span>
                                    <span class="t-num text-body text-ink">{{ $amt($amount) }}</span>
                                </div>
                                <div class="h-2 w-full bg-surface-sunk" aria-hidden="true">
                                    <div class="u-grow-x h-2 {{ $bucket === '90+' ? 'bg-error' : ($bucket === '61-90' ? 'bg-amber' : 'bg-copper') }}" style="width: {{ round((float) $amount / $max * 100, 1) }}%; --i: {{ $n++ }};"></div>
                                </div>
                            </div>
                        @endforeach
                        <div class="flex items-baseline justify-between gap-3 border-t border-line pt-3">
                            <span class="t-label text-sm text-ink">{{ __('Total outstanding') }}</span>
                            <span class="t-num text-body font-medium text-ink">{{ $amt($ageing['total']) }}</span>
                        </div>
                    </div>
                </x-fieldset>
            @endif


            <x-slot:footer>
                <x-button wire:click="startPay({{ $vendor->id }})">{{ \App\Models\Accounts\Voucher::label('PV') }}</x-button>
                <x-button variant="ghost" wire:click="startBill({{ $vendor->id }})">{{ __('Purchase bill') }}</x-button>
                <x-button variant="ghost" wire:click="edit({{ $vendor->id }})">{{ __('Edit') }}</x-button>
                <x-button variant="ghost-danger" class="ml-auto" wire:click="confirmRemove" dusk="remove-vendor">{{ __('Remove') }}</x-button>
            </x-slot:footer>
        </x-drawer>

        @if ($confirmingRemove)
            <x-confirm
                :title="__('Remove :name?', ['name' => $vendor->name])"
                :body="__('The vendor leaves the list and takes no new Purchase or Payment. Its past vouchers stay in the books.')"
                :confirm="__('Remove vendor')"
                action="removeVendor"
                cancel="cancelRemove"
            />
        @endif
    @elseif ($drawer === 'form')
        <x-drawer wire:key="vendors-drawer" close="close" :label="$vendorId ? __('Edit vendor') : __('Add vendor')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Vendor') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $vendorId ? __('Edit vendor') : __('Add vendor') }}</h2>
            </x-slot:header>

            <form wire:submit="saveVendor" id="vendor-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('Party')" :columns="1">
                    <x-form.field name="vendorForm.name" :label="__('Name')" wire:model="vendorForm.name" required autofocus />
                    <x-form.phone name="vendorForm.phone" :label="__('Phone')" wire:model="vendorForm.phone" />
                    <x-form.field name="vendorForm.email" type="email" :label="__('Email')" wire:model="vendorForm.email" />
                    <x-form.textarea name="vendorForm.address" :label="__('Address')" rows="2" wire:model="vendorForm.address" />
                </x-fieldset>
                <x-fieldset :title="__('Tax')" :note="__('The TDS rate fills TDS on a Payment to this vendor; it can be changed there.')" :columns="1">
                    <x-form.field name="vendorForm.gstin" :label="__('GSTIN')" wire:model="vendorForm.gstin" />
                    <x-form.field name="vendorForm.pan" :label="__('PAN')" wire:model="vendorForm.pan" />
                    <x-form.field name="vendorForm.tds_rate" :label="__('TDS rate (%)')" inputmode="decimal" :helper="__('Blank for none.')" wire:model="vendorForm.tds_rate" />
                    <x-form.textarea name="vendorForm.notes" :label="__('Notes')" rows="2" wire:model="vendorForm.notes" />
                </x-fieldset>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="vendor-form" wire:loading.attr="disabled" wire:target="saveVendor" dusk="save-vendor">
                    <span wire:loading.remove wire:target="saveVendor">{{ __('Save vendor') }}</span>
                    <span wire:loading wire:target="saveVendor">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="{{ $vendorId ? 'open('.$vendorId.')' : 'close' }}">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @elseif ($drawer === 'bill')
        <x-drawer wire:key="vendors-drawer" close="close" :label="__('Purchase bill')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ \App\Models\Accounts\Voucher::label('PU') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Purchase bill') }}</h2>
            </x-slot:header>

            <form wire:submit="saveBill" id="bill-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('Bill')" :note="__('Posted on the bill date; a previous year’s bill goes into that year while it is open.')" :columns="1">
                    @if ($vendorOptions === [])
                        <p class="text-body text-ink-muted">{{ __('Add a vendor first.') }}</p>
                    @endif
                    <x-form.select name="billForm.vendor_id" :label="__('Vendor')" :options="$vendorOptions" :placeholder="__('Choose the vendor')" wire:model.live="billForm.vendor_id" required />
                    <x-form.field name="billForm.bill_no" :label="__('Supplier Invoice No.')" wire:model="billForm.bill_no" required />
                    <x-form.date name="billForm.bill_date" range="past" :value="$billForm['bill_date'] ?? null" :label="__('Bill date')" wire:model="billForm.bill_date" required />
                    <x-form.checkbox
                        name="billForm.prior_period"
                        :label="__('The bill’s year is closed: book it on :date as a prior period expense', ['date' => $date(app(\App\Services\Accounts\AccountsSessionWindow::class)->defaultDate())])"
                        :helper="__('Use with the “Prior period expense” line below. The bill keeps its own date for ageing.')"
                        wire:model="billForm.prior_period"
                    />
                </x-fieldset>

                <x-fieldset :title="__('Particulars')" :columns="1">
                    @foreach ($billForm['lines'] ?? [] as $i => $line)
                        <div wire:key="bill-line-{{ $i }}" class="grid grid-cols-1 gap-4 border-b border-line-soft pb-5 last:border-0">
                            <x-form.select name="billForm.lines.{{ $i }}.ledger_id" :label="__('Ledger')" :options="$billLedgers" :placeholder="__('Choose')" wire:model="billForm.lines.{{ $i }}.ledger_id" required />
                            <x-form.money name="billForm.lines.{{ $i }}.amount" :label="__('Amount')" wire:model.blur="billForm.lines.{{ $i }}.amount" required />
                            <x-form.field name="billForm.lines.{{ $i }}.narration" :label="__('Line narration')" wire:model="billForm.lines.{{ $i }}.narration" />
                            @if (count($billForm['lines']) > 1)
                                <div><button type="button" wire:click="removeBillLine({{ $i }})" class="t-label text-error">{{ __('Remove line') }}</button></div>
                            @endif
                        </div>
                    @endforeach
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <x-button size="sm" variant="ghost" wire:click="addBillLine">{{ __('Add line') }}</x-button>
                        <p class="t-num text-body text-ink">{{ __('Total') }} <span class="font-medium">{{ $amt($billTotal) }}</span></p>
                    </div>
                    <x-form.field name="billForm.narration" :label="__('Narration')" wire:model="billForm.narration" />
                </x-fieldset>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="bill-form" wire:loading.attr="disabled" wire:target="saveBill">
                    <span wire:loading.remove wire:target="saveBill">{{ __('Save voucher') }}</span>
                    <span wire:loading wire:target="saveBill">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @elseif ($drawer === 'pay')
        <x-drawer wire:key="vendors-drawer" close="close" :label="__('Payment to vendor')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ \App\Models\Accounts\Voucher::label('PV') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Payment to vendor') }}</h2>
            </x-slot:header>

            <form wire:submit="savePayment" id="pay-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('Party')" :columns="1">
                    <x-form.select name="payForm.vendor_id" :label="__('Vendor')" :options="$vendorOptions" :placeholder="__('Choose the vendor')" wire:model.live="payForm.vendor_id" required />
                </x-fieldset>

                @if (($payForm['vendor_id'] ?? '') !== '')
                    <x-fieldset :title="__('Bill-wise details')" :note="__('Agst Ref: tick a bill to pay it in full, or change the amount for part.')" :columns="1">
                        @forelse ($openBills as $row)
                            @php $item = $row['item']; $ticked = ($picks[$item->id] ?? '') !== ''; @endphp
                            <div wire:key="pick-{{ $item->id }}" @class(['flex flex-col gap-3 border-b border-line-soft py-3 last:border-0', 'bg-surface-tint -mx-3 px-3' => $ticked])>
                                <label class="flex items-start gap-3">
                                    <input type="checkbox" class="mt-1 h-4 w-4 shrink-0 accent-copper" @checked($ticked) wire:click="toggleBill({{ $item->id }})" />
                                    <span class="min-w-0 flex-1">
                                        <span class="flex flex-wrap items-center gap-2 text-body text-ink">
                                            <span class="font-medium">{{ __('Bill :no', ['no' => $item->reference]) }}</span>
                                            @if ($row['previous_year'])
                                                <span class="t-overline bg-amber-fill px-2 py-0.5 text-copper-text">{{ __('Previous year · :fy', ['fy' => $row['year']]) }}</span>
                                            @endif
                                        </span>
                                        <span class="t-num block text-sm text-ink-muted">{{ $date($item->item_date) }} · {{ __(':amount pending', ['amount' => $amt($row['remaining'])]) }}</span>
                                    </span>
                                </label>
                                @if ($ticked)
                                    <div class="pl-7">
                                        <x-form.money name="picks.{{ $item->id }}" :label="__('Paying against this bill')" wire:model.live.debounce.500ms="picks.{{ $item->id }}" />
                                    </div>
                                @endif
                            </div>
                        @empty
                            <p class="text-body text-ink-muted">{{ __('No pending bills. The amount goes as an Advance.') }}</p>
                        @endforelse
                        @error('picks')
                            <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
                        @enderror
                    </x-fieldset>

                    <x-fieldset :title="__('Payment')" :note="__('Any amount beyond the ticked bills goes as an Advance.')" :columns="1">
                        <x-form.money name="payForm.amount" :label="__('Amount, before TDS')" wire:model.blur="payForm.amount" required />
                        <div class="flex flex-col gap-2">
                            <x-form.money name="payForm.tds_amount" :label="__('TDS deducted')" :helper="__('Credited to TDS payable under Duties & Taxes.')" wire:model.blur="payForm.tds_amount" />
                            <div><x-button size="sm" variant="ghost" wire:click="applyTds">{{ __('Use the vendor’s TDS rate') }}</x-button></div>
                        </div>
                        <x-form.select name="payForm.through_ledger_id" :label="__('Account')" :options="$moneyLedgers" :placeholder="__('Cash / Bank')" wire:model="payForm.through_ledger_id" required />
                        <x-form.date name="payForm.date" range="past" :value="$payForm['date'] ?? null" :label="__('Date')" wire:model="payForm.date" required />
                        <x-form.field name="payForm.reference" :label="__('Cheque / UTR number')" wire:model="payForm.reference" />
                        <x-form.field name="payForm.narration" :label="__('Narration')" :helper="__('Blank: the bills paid are named.')" wire:model="payForm.narration" />
                        @php
                            $gross = (float) (is_numeric($payForm['amount'] ?? null) ? $payForm['amount'] : 0);
                            $tdsNow = (float) (is_numeric($payForm['tds_amount'] ?? null) ? $payForm['tds_amount'] : 0);
                        @endphp
                        @if ($gross > 0)
                            <p class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-body text-ink">
                                {{ __('Cr :out to Cash / Bank; Cr :tds to TDS payable.', ['out' => $rupees(max(0, $gross - $tdsNow)), 'tds' => $rupees($tdsNow)]) }}
                            </p>
                        @endif
                    </x-fieldset>
                @endif
            </form>

            <x-slot:footer>
                <x-button type="submit" form="pay-form" wire:loading.attr="disabled" wire:target="savePayment" dusk="pay">
                    <span wire:loading.remove wire:target="savePayment">{{ __('Pay') }}</span>
                    <span wire:loading wire:target="savePayment">{{ __('Paying…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
