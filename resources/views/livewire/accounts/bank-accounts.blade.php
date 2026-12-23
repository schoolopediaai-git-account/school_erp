{{--
 | Bank Accounts (Accounts\BankAccounts): every ledger under Bank Accounts
 | and its closing balance on a day, Cash-in-Hand beside it, and adding or
 | changing a bank ledger. Balances in Tally's Dr / Cr (M10-64): an
 | overdrawn account reads Cr.
--}}
@php
    use App\Services\Accounts\LedgerBalanceService;

    $show = fn (string $balance) => LedgerBalanceService::drCr($balance);
@endphp

<div class="flex flex-col gap-8">
    <x-page-header :title="__('Bank Accounts')"
        :subtitle="__('Ledgers under the Bank Accounts group, with closing balance.')">
        <x-slot:actions>
            @if ($canManage)
                <x-button wire:click="add" wire:loading.attr="disabled" wire:target="add">{{ __('Add bank account') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-stat :label="__('Bank Accounts')" :value="$show($inBanks)" :note="__('Every bank ledger in the list below, on the As on date.')" accent="copper" :index="0" />
        <x-stat :label="__('Cash-in-Hand')" :value="$show($inCash)" :note="__('Every active Cash-in-Hand ledger, on the As on date.')" accent="stone" :index="1" />
        <x-stat :label="__('Total cash and bank')" :value="$show($total)" :note="__('Bank Accounts plus Cash-in-Hand.')" accent="copper" :index="2" />
    </div>

    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-end justify-between gap-4 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">{{ __('Closing Balance as on :date', ['date' => \Carbon\Carbon::parse($on)->format('d/m/Y')]) }}</p>
            <div class="w-full sm:w-44" wire:key="as-on-{{ $on }}">
                <x-form.date name="asOn" :label="__('As on')" :value="$on" range="past" wire:model.live="asOn" />
            </div>
        </div>

        @if ($banks->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('No bank account yet') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ $canManage ? __('Press Add bank account above.') : __('Ask the accountant to add the school’s bank accounts.') }}</p>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Ledger') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Bank') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Account number') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('IFSC · Branch') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Closing Balance') }}</th>
                            <th class="t-overline px-6 py-3 text-right text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($banks as $account)
                            @php $balance = $amounts[$account->id] ?? '0.00'; @endphp
                            <tr class="u-row border-b border-line-soft last:border-0" wire:key="bank-{{ $account->id }}">
                                <td class="px-6 py-3 font-medium text-ink" data-cell="identity">
                                    {{ $account->name }}
                                    @unless ($account->is_active)
                                        <span class="t-overline ml-2 bg-surface-sunk px-2 py-0.5 text-ink-muted">{{ __('Closed') }}</span>
                                    @endunless
                                </td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Bank') }}">{{ $account->bankName() ?? '—' }}</td>
                                <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('Account number') }}">{{ $account->account_no ?: '—' }}</td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('IFSC · Branch') }}">{{ collect([$account->ifsc, $account->branch])->filter()->join(' · ') ?: '—' }}</td>
                                <td @class(['t-num px-4 py-3 text-right font-medium', 'text-error' => bccomp($balance, '0', 2) < 0, 'text-ink' => bccomp($balance, '0', 2) >= 0]) data-label="{{ __('Closing Balance') }}">{{ $show($balance) }}</td>
                                <td class="px-6 py-3 text-right whitespace-nowrap" data-label="{{ __('Actions') }}">
                                    @if ($canReports)
                                        <x-button size="sm" variant="ghost" href="{{ route('accounts.reports', ['report' => 'bank', 'ledger' => $account->id, 'to' => $on]) }}" wire:navigate>{{ __('Ledger Vouchers') }}</x-button>
                                    @endif
                                    @if ($canManage)
                                        <x-button size="sm" variant="ghost" wire:click="edit({{ $account->id }})">{{ __('Edit') }}</x-button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-line bg-surface-sunk font-medium">
                            <td class="px-6 py-3" colspan="4" data-cell="identity">{{ __('Total Bank Accounts') }}</td>
                            <td class="t-num px-4 py-3 text-right" data-label="{{ __('Closing Balance') }}">{{ $show($inBanks) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif

        @if ($cash->isNotEmpty())
            <div class="mt-6 flex flex-col gap-2 border-t border-line-soft pt-4">
                <p class="t-overline text-ink-muted">{{ __('Cash-in-Hand') }}</p>
                @foreach ($cash as $account)
                    <div class="flex items-baseline justify-between gap-4 text-body" wire:key="cash-{{ $account->id }}">
                        <span class="text-ink-soft">{{ $account->name }}</span>
                        <span class="t-num font-medium text-ink">{{ $show($amounts[$account->id] ?? '0.00') }}</span>
                    </div>
                @endforeach
            </div>
        @endif

        <p class="mt-6 text-sm text-ink-muted">{{ __('Posted vouchers only; vouchers pending approval are not counted.') }}</p>
    </x-card>

    {{-- ------------------------------------------------------- add / edit --}}
    @if ($panel !== '')
        <x-drawer wire:key="bank-account-drawer" close="close" :label="$editing ? __('Edit bank account') : __('Add bank account')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Bank account') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editing ? $editing->name : __('Add bank account') }}</h2>
            </x-slot:header>

            <form wire:submit="save" id="bank-account-form" class="flex flex-col gap-7">
                <x-form.select lookup="bank" name="form.bank_code" :label="__('Bank')" :options="$bankOptions" :placeholder="__('Select bank')" wire:model="form.bank_code" required />
                <x-form.field name="form.account_no" :label="__('Account number')" wire:model="form.account_no" required />
                <x-form.field name="form.ifsc" :label="__('IFSC')" :helper="__('Optional. 11 characters, like SBIN0001234.')" wire:model="form.ifsc" />
                <x-form.field name="form.branch" :label="__('Branch')" :helper="__('Optional.')" wire:model="form.branch" />
                <x-form.field name="form.name" :label="__('Account name')"
                    :helper="__('Ledger name, e.g. SBI Fee Collection A/c. Blank: bank name and last 4 digits.')"
                    wire:model="form.name" />
                @if ($editing)
                    <x-form.checkbox name="form.is_active" :label="__('Account is open')"
                        :helper="__('Untick when the account is closed. Past vouchers stay in every report.')"
                        wire:model="form.is_active" />
                @else
                    <p class="text-sm text-ink-muted">{{ __('Enter its balance on the Books Beginning date under Opening Balances.') }}</p>
                @endif
            </form>

            <x-slot:footer>
                <x-button type="submit" form="bank-account-form" wire:loading.attr="disabled" wire:target="save">{{ $editing ? __('Save') : __('Add bank account') }}</x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
