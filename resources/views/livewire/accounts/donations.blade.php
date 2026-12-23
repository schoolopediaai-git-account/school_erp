{{--
 | Donations (M10-27). The list of donations received, newest first, with
 | each receipt's PDF; "Record donation" opens the form in the side panel.
--}}
@php
    use App\Support\Fees\Money;

    $rupees = fn ($v) => Money::rupees((float) $v);
    // Figures in a column as Tally writes them (M10-64); ₹ only inside a sentence.
    $amt = fn ($v) => \App\Services\Accounts\LedgerBalanceService::grouped((string) $v);
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Donations')"
        :subtitle="__('Donations received — general or earmarked to a fund — each with a numbered receipt and 80G statement where needed.')"
    >
        <x-slot:actions>
            <x-button wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding">{{ __('Record donation') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-card :title="__('Donations received')" tone="raised" accent="copper" :lift="false">
        <div class="mb-5 flex flex-wrap items-end gap-4 border-b border-line-soft pb-5">
            <div class="w-full sm:w-64">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('Donor, receipt or vch no., PAN, amount')" wire:model.live.debounce.400ms="search" />
            </div>
        </div>

        <div wire:loading.class="opacity-60" wire:target="search,gotoPage,nextPage,previousPage">
            @if ($donations->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    @if (trim($search) !== '')
                        <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                        <p class="text-body text-ink-soft">{{ __('No donation matches “:q”.', ['q' => trim($search)]) }}</p>
                        <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
                    @else
                        <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No donations recorded yet. Each donation posts a Receipt voucher and prints a donor receipt.') }}</p>
                        <x-button size="sm" wire:click="startAdding">{{ __('Record donation') }}</x-button>
                    @endif
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Donor') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Receipt') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($donations as $d)
                                @php $standing = $d->voucher?->status === $posted; @endphp
                                <tr wire:key="don-{{ $d->id }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="px-6 py-4 align-top" data-cell="identity">
                                        <span class="font-medium text-ink">{{ $d->donor_name }}</span>
                                        <span class="t-overline block text-ink-muted">{{ collect([$d->donor_pan ? 'PAN '.$d->donor_pan : null, $d->purpose])->filter()->implode(' · ') ?: '—' }}</span>
                                    </td>
                                    <td class="px-4 py-4 align-top" data-label="{{ __('Receipt') }}">
                                        <span class="t-num block text-ink">{{ $d->receipt_no }}</span>
                                        @if ($d->is_80g)
                                            <span class="t-overline text-copper-text">{{ __('80G') }}</span>
                                        @endif
                                        @unless ($standing)
                                            <span class="t-overline text-error">{{ $d->voucher?->status === 'cancelled' ? __('Cancelled') : __('Not posted') }}</span>
                                        @endunless
                                    </td>
                                    <td class="t-num px-4 py-4 align-top text-ink-soft" data-label="{{ __('Date') }}">{{ $d->voucher?->voucher_date?->format('d/m/Y') }}</td>
                                    <td @class(['t-num px-4 py-4 text-right align-top', 'text-ink' => $standing, 'text-ink-muted line-through' => ! $standing]) data-label="{{ __('Amount') }}">{{ $amt($d->voucher?->total_amount ?? 0) }}</td>
                                    <td class="px-6 py-4 text-right align-top whitespace-nowrap" data-cell="actions">
                                        <div class="flex flex-wrap justify-end gap-2">
                                            <x-button size="sm" variant="ghost" :href="route('accounts.donations.receipt', $d)" target="_blank">{{ __('Receipt') }}</x-button>
                                            @if ($canCancel && $standing)
                                                <x-button size="sm" variant="ghost-danger" wire:click="askCancel({{ $d->id }})">{{ __('Cancel') }}</x-button>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($donations->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $donations->links() }}</div>
                @endif
            @endif
        </div>
    </x-card>

    @if ($adding)
        <x-drawer wire:key="donations-drawer" close="close" :label="__('Record donation')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Donation') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Record a donation') }}</h2>
            </x-slot:header>

            <form wire:submit="save" id="donation-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('Donor')" :columns="1">
                    <x-form.field name="form.donor_name" :label="__('Donor’s name')" wire:model="form.donor_name" required autofocus />
                    <x-form.field name="form.donor_pan" :label="__('PAN')" :placeholder="__('ABCDE1234F')" :helper="__('Needed for an 80G receipt.')" wire:model="form.donor_pan" />
                    <x-form.textarea name="form.donor_address" :label="__('Address')" rows="2" wire:model="form.donor_address" />
                </x-fieldset>

                <x-fieldset :title="__('The donation')" :columns="1">
                    <x-form.date name="form.date" range="past" :value="$form['date'] ?? null" :label="__('Date')" wire:model="form.date" required />
                    <x-form.money name="form.amount" :label="__('Amount')" wire:model.blur="form.amount" required />
                    <x-form.select name="form.ledger_id" :label="__('Ledger (Cr)')" :options="$creditLedgers" :keyed="true" :helper="__('Donations for a general gift; a fund ledger (e.g. Building fund) when earmarked.')" wire:model="form.ledger_id" required />
                    <x-form.field name="form.purpose" :label="__('Purpose')" :placeholder="__('e.g. New science lab')" wire:model="form.purpose" />
                    <x-form.select name="form.through_id" :label="__('Account (Dr)')" :options="$moneyLedgers" :keyed="true" wire:model="form.through_id" required />
                    <x-form.field name="form.reference" :label="__('Cheque / UTR no.')" wire:model="form.reference" />
                </x-fieldset>

                <x-fieldset :title="__('80G')" :columns="1">
                    <x-form.checkbox name="form.is_80g" :label="__('Give an 80G receipt')" :helper="__('Prints the section 80G statement on the receipt.')" wire:model.live="form.is_80g" />
                    @if (! empty($form['is_80g']))
                        <x-form.field name="form.registration_80g" :label="__('School’s 80G registration no.')" wire:model="form.registration_80g" required />
                    @endif
                </x-fieldset>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="donation-form" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Record donation') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($cancelling)
        <x-confirm
            :title="__('Cancel :no?', ['no' => $cancelling->receipt_no])"
            :body="__('This will cancel a :amount donation from :name. A reversal voucher is posted; the receipt keeps its number and prints “Cancelled”.', ['amount' => $rupees($cancelling->voucher?->total_amount ?? 0), 'name' => $cancelling->donor_name])"
            :confirm="__('Cancel donation')"
            action="cancelDonation"
            cancel="keepDonation"
        >
            <div class="mt-4">
                <x-form.field name="cancelReason" :label="__('Reason')" wire:model="cancelReason" required />
            </div>
        </x-confirm>
    @endif
</div>
