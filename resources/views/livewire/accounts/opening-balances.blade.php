@php
    use App\Services\Accounts\LedgerBalanceService;
    use App\Support\Fees\Money;
    use Illuminate\Support\Carbon;

    $balanced = bccomp($totals['difference'], '0', 2) === 0;
    // Figures as Tally writes them (M10-64); ₹ only inside a sentence.
    $amt = fn ($v) => LedgerBalanceService::grouped((string) $v);
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Opening Balances')"
        :subtitle="__('Opening Balance of every ledger on the Books Beginning date — one Journal, dated the day before.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" href="{{ route('accounts.ledgers') }}" wire:navigate>{{ __('Ledgers') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($journal)
        {{-- Posted: read-only. A mistake is a reversal and a fresh entry, never an edit. --}}
        <x-card :title="__('Posted as :number', ['number' => $journal->number])" tone="raised" accent="copper" :lift="false">
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
                {{ __('Dated :date, so every report from :golive opens with these balances.', [
                    'date' => Carbon::parse($journal->voucher_date)->format('d/m/Y'),
                    'golive' => Carbon::parse($journal->voucher_date)->addDay()->format('d/m/Y'),
                ]) }}
            </p>

            <div class="-mx-6 overflow-x-auto">
                <table class="w-full min-w-[32rem] border-collapse text-body" data-stack>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Ledger') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Debit') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Credit') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($journal->lines as $line)
                            <tr wire:key="jl-{{ $line->id }}" class="border-b border-line-soft last:border-0">
                                <td class="px-6 py-3 align-top" data-cell="identity">
                                    <span class="font-medium text-ink">{{ $line->ledger?->name }}</span>
                                    @if ($line->ledger?->system_key === 'opening_difference')
                                        <span class="block text-sm text-ink-muted">{{ __('Difference in opening balances — clear it with a Journal once traced') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap" data-label="{{ __('Debit') }}">{{ bccomp((string) $line->debit_amount, '0', 2) ? $amt($line->debit_amount) : '' }}</td>
                                <td class="t-num px-6 py-3 text-right align-top whitespace-nowrap" data-label="{{ __('Credit') }}">{{ bccomp((string) $line->credit_amount, '0', 2) ? $amt($line->credit_amount) : '' }}</td>
                            </tr>
                        @endforeach
                        <tr class="bg-surface-sunk font-medium">
                            <td class="px-6 py-3" data-cell="identity">{{ __('Total') }}</td>
                            <td class="t-num px-4 py-3 text-right whitespace-nowrap" data-label="{{ __('Debit') }}">{{ $amt($journal->total_amount) }}</td>
                            <td class="t-num px-6 py-3 text-right whitespace-nowrap" data-label="{{ __('Credit') }}">{{ $amt($journal->total_amount) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="mt-6 flex flex-wrap gap-3">
                <x-button variant="ghost-danger" wire:click="confirmCancel">{{ __('Cancel and re-enter') }}</x-button>
            </div>
        </x-card>

        @if ($confirmingCancel)
            <x-confirm
                :title="__('Cancel :number?', ['number' => $journal->number])"
                :body="__('This posts a reversal Journal of :amount, so every Opening Balance goes back to nil. The figures return to the form to correct and post again.', ['amount' => Money::rupees((float) $journal->total_amount)])"
                :confirm="__('Cancel the Journal')"
                action="cancelJournal"
                cancel="$set('confirmingCancel', false)"
            >
                <div class="mt-5">
                    <x-form.field name="cancelReason" :label="__('Reason')" required :helper="__('Kept with the reversal — e.g. Bank balance was wrong')" wire:model="cancelReason" />
                </div>
            </x-confirm>
        @endif
    @else
        {{-- Find a ledger: rows are hidden in the browser, so an amount typed
             in a hidden row is kept and still counts in the totals. --}}
        <div class="contents" x-data="{ q: '', has(s) { const t = this.q.trim().toLowerCase(); return t === '' || s.includes(t) } }">
        <div class="flex flex-wrap items-end gap-6">
            <div class="w-full sm:w-44">
                <x-form.date name="goLiveOn" :value="$goLiveOn" :label="__('Books Beginning from')" required
                    :helper="__('Usually 1 April.')" wire:model="goLiveOn" />
            </div>
            <div class="w-full sm:w-64">
                <label for="ob-find" class="t-overline text-ink-muted">{{ __('Find a ledger') }}</label>
                <input id="ob-find" type="search" x-model="q" class="u-input mt-2" placeholder="{{ __('Ledger or group name') }}" autocomplete="off" dusk="ob-find" />
            </div>
        </div>

        @error('amounts')
            <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error">{{ $message }}</p>
        @enderror

        <div class="flex flex-col gap-8">
            @foreach ($sections as $groupName => $ledgers)
                @php $groupFind = mb_strtolower($groupName); @endphp
                <section wire:key="ob-{{ $loop->index }}" class="flex flex-col gap-3"
                    data-find="{{ $groupFind.'|'.mb_strtolower($ledgers->pluck('name')->implode('|')) }}" x-show="has($el.dataset.find)">
                    <h2 class="border-b border-line pb-2 text-lg font-medium text-ink">{{ $groupName }}</h2>
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[32rem] border-collapse text-body" data-stack>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Ledger') }}</th>
                                    <th class="t-overline w-48 px-4 py-3 font-medium text-ink-muted">{{ __('Debit (Dr)') }}</th>
                                    <th class="t-overline w-48 px-4 py-3 font-medium text-ink-muted">{{ __('Credit (Cr)') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($ledgers as $ledger)
                                    <tr wire:key="obl-{{ $ledger->id }}" class="border-b border-line-soft last:border-0"
                                        data-find="{{ $groupFind.'|'.mb_strtolower($ledger->name) }}" x-show="has($el.dataset.find)">
                                        <td class="px-4 py-3 align-middle" data-cell="identity">
                                            <span class="font-medium text-ink">{{ $ledger->name }}</span>
                                        </td>
                                        <td class="px-4 py-2 align-top" data-label="{{ __('Debit (Dr)') }}">
                                            <x-form.money name="amounts.{{ $ledger->id }}.dr" :label="__('Debit for :name', ['name' => $ledger->name])" hide-label placeholder="" wire:model.blur="amounts.{{ $ledger->id }}.dr" />
                                        </td>
                                        <td class="px-4 py-2 align-top" data-label="{{ __('Credit (Cr)') }}">
                                            <x-form.money name="amounts.{{ $ledger->id }}.cr" :label="__('Credit for :name', ['name' => $ledger->name])" hide-label placeholder="" wire:model.blur="amounts.{{ $ledger->id }}.cr" />
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endforeach
            <p class="text-body text-ink-muted" x-show="q.trim() !== '' && ! [...$root.querySelectorAll('section[data-find]')].some(e => has(e.dataset.find))" x-cloak>
                {{ __('No ledger matches. Amounts typed in hidden rows are kept.') }}
            </p>
        </div>
        </div>

        {{-- The running totals stay in view while the accountant types. --}}
        <div class="sticky bottom-0 z-10 -mx-(--gutter) border-t border-line-strong bg-surface-raised px-(--gutter) py-3 sm:py-4">
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <dl class="grid grid-cols-3 gap-x-4 sm:gap-x-8">
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('Total Dr') }}</dt>
                        <dd class="t-num text-base text-ink sm:text-lg">{{ $amt($totals['dr']) }}</dd>
                    </div>
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('Total Cr') }}</dt>
                        <dd class="t-num text-base text-ink sm:text-lg">{{ $amt($totals['cr']) }}</dd>
                    </div>
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('Difference') }}</dt>
                        <dd @class(['t-num text-base sm:text-lg', 'text-success' => $balanced, 'text-warning' => ! $balanced])>
                            @if ($balanced)
                                {{ __('Balanced') }}
                            @else
                                {{ LedgerBalanceService::drCr($totals['difference']) }}
                            @endif
                        </dd>
                    </div>
                </dl>
                <div class="flex flex-col gap-2 lg:items-end">
                    @unless ($balanced)
                        <p class="hidden text-sm text-ink-muted sm:block">{{ __('The difference goes to Opening balance difference (Suspense A/c).') }}</p>
                    @endunless
                    <x-button wire:click="post" wire:loading.attr="disabled" wire:target="post"
                        wire:confirm="{{ __('Post the Opening Balances? Dr :dr, Cr :cr. A later correction means cancelling the Journal and entering it again.', ['dr' => Money::rupees((float) $totals['dr']), 'cr' => Money::rupees((float) $totals['cr'])]) }}">
                        <span wire:loading.remove wire:target="post">{{ __('Post Opening Balances') }}</span>
                        <span wire:loading wire:target="post">{{ __('Posting…') }}</span>
                    </x-button>
                </div>
            </div>
        </div>
    @endif
</div>
