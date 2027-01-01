{{--
 | Stock in (Maal aaya, §5.1, M19-22). One big button, one drawer: the bill
 | (vendor or none, number, date, store, photo), then the items from the
 | shared line editor. Save keeps the drawer open and empty for the next bill.
 | Under the button, today's bills. Store keepers never see "GRN" or
 | "voucher" here (§2.1).
--}}
@php
    use App\Support\Fees\Money;
    use App\Support\Files\Attachment;

    $oneStore = count($stores) <= 1;
    $tz = config('app.display_timezone', 'Asia/Kolkata');
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Stock in')"
        :subtitle="__('Things that came into the store - bought from a shop, or for cash.')"
    >
        <x-slot:actions>
            <x-button wire:click="start" wire:loading.attr="disabled" wire:target="start" dusk="stock-in-start">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true"><path d="M8 2v9M4 7l4 4 4-4M2.5 14h11" /></svg>
                {{ __('Stock in (Maal aaya)') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- ------------------------------------------------------- today's bills --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-4 flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                {{ __('Entered today') }}
                <span class="t-num ml-2 text-ink-muted">{{ trans_choice('{0}no bills yet|{1}1 bill|[2,*]:count bills', $today->count(), ['count' => $today->count()]) }}</span>
            </p>
            @can('inventory.view')
                <a href="{{ route('inventory.entries', ['type' => 'receive']) }}" wire:navigate class="t-label text-sm text-copper-text underline-offset-4 hover:underline">{{ __('All entries') }}</a>
            @endcan
        </div>

        @if ($today->isEmpty())
            <div class="px-2 py-8 text-center">
                <p class="text-lead text-ink">{{ __('Nothing entered today') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Press “Stock in (Maal aaya)”, pick the shop and add the items on the bill. The rate fills in from the last time you bought it.') }}</p>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1" dusk="stock-in-today">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Number') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Shop') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Bill') }}</th>
                            @unless ($oneStore)
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Store') }}</th>
                            @endunless
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Items') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Total') }}</th>
                            <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Entered') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($today as $row)
                            <tr wire:key="today-{{ $row->id }}" @class(['u-row border-b border-line-soft last:border-0', 'text-ink-muted' => $row->isReversed()])>
                                <td class="t-num px-6 py-3 whitespace-nowrap" data-cell="identity">
                                    @can('inventory.view')
                                        <a href="{{ route('inventory.entries', ['open' => $row->id, 'period' => 'all']) }}" wire:navigate @class(['font-medium underline-offset-4 hover:underline', 'text-ink' => ! $row->isReversed(), 'line-through' => $row->isReversed()])>{{ $row->number }}</a>
                                    @else
                                        <span class="font-medium">{{ $row->number }}</span>
                                    @endcan
                                    @if ($row->isReversed())
                                        <span class="t-overline block text-ink-muted">{{ __('Corrected') }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Shop') }}">{{ $row->vendor?->name ?? __('No shop (cash)') }}</td>
                                <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('Bill') }}">
                                    {{ $row->bill_no ?? '—' }}
                                    @if ($row->attachment_path && ($url = $billUrl($row)))
                                        <a href="{{ $url }}" target="_blank" rel="noopener" class="t-label ml-2 text-sm text-copper-text underline-offset-4 hover:underline">{{ Attachment::isPhoto($row->attachment_mime) ? __('Photo') : __('PDF') }}</a>
                                    @endif
                                </td>
                                @unless ($oneStore)
                                    <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Store') }}">{{ $row->store?->name }}</td>
                                @endunless
                                <td class="t-num px-4 py-3 text-right text-ink-soft" data-label="{{ __('Items') }}">{{ $row->lines_count }}</td>
                                <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Total') }}">{{ Money::rupees((float) $row->total_amount) }}</td>
                                <td class="t-num px-6 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Entered') }}">{{ $row->created_at?->timezone($tz)->format('H:i') }} · {{ $row->creator?->name }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>

    {{-- ------------------------------------------------------------ the bill --}}
    @if ($showForm)
        <x-drawer wire:key="stock-in-drawer" close="close" :label="__('Stock in')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Stock in (Maal aaya)') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('What came in') }}</h2>
            </x-slot:header>

            @if ($justSaved)
                <div class="flex flex-col gap-1 border-l-[3px] border-l-success bg-success-fill px-4 py-3" role="status" dusk="stock-in-saved">
                    <p class="text-body text-success">
                        <span class="t-overline">{{ __('Saved') }}</span>
                        <span class="t-num ml-2 font-medium">{{ $justSaved['number'] }}</span>
                        <span class="t-num"> · {{ $justSaved['total'] }} · {{ trans_choice('{1}1 item|[2,*]:count items', $justSaved['lines'], ['count' => $justSaved['lines']]) }}</span>
                    </p>
                    <p class="text-sm text-ink-soft">{{ __('Enter the next bill below, or close.') }}</p>
                </div>
            @endif

            @if ($order)
                {{-- M19-09: "Got the goods" from an order to a shop. --}}
                <p class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-body text-ink" role="status" data-state="against-order">
                    {{ __('Goods for order :number from :shop. What is still to come is filled in - change the numbers to what actually came, and remove what did not come.', ['number' => $order->number, 'shop' => $order->vendor?->name ?? __('the shop')]) }}
                </p>
            @endif

            <form wire:submit="save" id="stock-in-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('The bill')" :columns="2">
                    @if ($companies !== [])
                        {{-- Multi-company: whose accounts the bill goes in; the shop list follows it. --}}
                        <x-form.select name="form.account_company_id" :label="__('School accounts')" :options="$companies" :keyed="true" wire:model.live="form.account_company_id" required :disabled="$order !== null" :helper="$order !== null ? __('The school of the order.') : __('Whose accounts this bill goes in.')" />
                    @endif
                    <x-form.select name="form.vendor_ledger_id" :label="__('Shop')" :options="$vendors" :keyed="true" :placeholder="__('No shop (cash)')" wire:model="form.vendor_ledger_id" :disabled="$order !== null" :helper="$order !== null ? __('The shop of the order.') : ($vendors === [] ? __('No shops yet - Accounts adds them on the Vendors page. Save as cash for now.') : null)" />
                    <x-form.field name="form.bill_no" :label="__('Bill number')" wire:model="form.bill_no" autocomplete="off" />
                    <x-form.date name="form.entry_date" range="past" :value="$form['entry_date']" :label="__('Date')" wire:model="form.entry_date" required />
                    @if ($oneStore)
                        <div>
                            <p class="t-overline text-ink-muted">{{ __('Store') }}</p>
                            <p class="pt-3 text-body text-ink">{{ $stores[(int) $form['store_id']] ?? '—' }}</p>
                            @error('form.store_id')
                                <p class="pt-2 font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                    @else
                        <x-form.select name="form.store_id" :label="__('Store')" :options="$stores" :keyed="true" wire:model.live="form.store_id" required />
                    @endif
                </x-fieldset>

                <x-fieldset :title="__('Items')" :columns="1">
                    @include('livewire.inventory.partials.stock-lines')
                </x-fieldset>

                <x-fieldset :title="__('Bill photo and notes')" :columns="2">
                    <div class="flex min-w-0 flex-col gap-2" wire:key="stock-in-file">
                        <span class="t-overline text-ink-muted">{{ __('Photo or PDF of the bill') }}</span>
                        @if ($attachment && ! $errors->has('attachment'))
                            <x-form.pending-file :file="$attachment" />
                            <div>
                                <button type="button" wire:click="removeAttachment" class="t-label text-sm text-error hover:underline">{{ __('Remove file') }}</button>
                            </div>
                        @else
                            <input
                                type="file"
                                wire:model="attachment"
                                accept="image/*,application/pdf"
                                aria-label="{{ __('Photo or PDF of the bill') }}"
                                aria-describedby="stock-in-file-helper"
                                class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize"
                                dusk="stock-in-file"
                            />
                            <p id="stock-in-file-helper" class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('Optional. A phone photo is fine - JPG, PNG or PDF, up to 10 MB.') }}</p>
                        @endif
                        <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="attachment">{{ __('Reading file…') }}</p>
                        @error('attachment')
                            <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <x-form.textarea name="form.notes" :label="__('Notes')" rows="2" wire:model="form.notes" />
                </x-fieldset>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="stock-in-form" wire:loading.attr="disabled" wire:target="save,attachment" dusk="stock-in-save">
                    <span wire:loading.remove wire:target="save">{{ __('Save') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                @if ($lines !== [])
                    <p class="t-num self-center text-body text-ink-soft">{{ __('Total') }} <span class="font-medium text-ink">{{ Money::rupees((float) $this->stockLinesTotal()) }}</span></p>
                @endif
                @if ($lines !== [])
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
                    <x-button variant="ghost" wire:click="close" class="ml-auto">{{ $justSaved ? __('Done') : __('Cancel') }}</x-button>
                @endif
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
