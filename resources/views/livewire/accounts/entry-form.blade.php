{{--
 | The entry drawers (M10-05): income, expense, transfer, journal.
 |
 | Said in the clerk's words - "paid from", "received in" - never Dr/Cr,
 | except in the journal, which is the accountant's own form. Every list is
 | the school's chart of accounts.
--}}
<div>
    @if ($kind !== null)
        <x-drawer wire:key="entry-drawer" close="close" :label="$titles[$kind]">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('New voucher') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $titles[$kind] }}</h2>
            </x-slot:header>

            <form wire:submit="save" id="entry-form" class="flex flex-col gap-6">
                @if ($kind === 'income' || $kind === 'expense')
                    <x-form.select
                        name="ledgerId" wire:model="ledgerId" required
                        :label="$kind === 'income' ? __('Income head') : __('Expense type')"
                        :options="$options['heads']" :placeholder="__('Choose…')"
                    />
                    <x-form.money name="amount" :label="__('Amount')" required wire:model="amount" />
                    {{-- Cash or bank first; Bank then asks which account. --}}
                    <x-form.radio-group name="mode" wire:model.live="mode" required
                        :label="$kind === 'income' ? __('Received in') : __('Paid from')"
                        :options="['cash' => __('Cash'), 'bank' => __('Bank')]" />
                    @if ($mode === 'bank')
                        @if ($options['bank'] === [])
                            <div class="flex flex-col items-start gap-2 border border-line bg-surface-tint px-4 py-3">
                                <p class="text-body text-ink">{{ __('No bank account is added yet.') }}</p>
                                @if ($canAddBank)
                                    <x-button size="sm" variant="ghost" href="{{ route('accounts.bank-accounts', ['panel' => 'add']) }}" wire:navigate>{{ __('Add bank account') }}</x-button>
                                @else
                                    <p class="text-sm text-ink-muted">{{ __('Ask the accountant to add the school’s bank accounts.') }}</p>
                                @endif
                            </div>
                            @error('throughId')<p class="font-mono text-sm text-error">{{ $message }}</p>@enderror
                        @else
                            <x-form.select name="throughId" wire:model="throughId" required keyed
                                :label="__('Bank account')" :options="$options['bank']" :placeholder="__('Select bank account')" />
                        @endif
                    @elseif (count($options['cash']) > 1)
                        <x-form.select name="throughId" wire:model="throughId" required keyed
                            :label="__('Cash account')" :options="$options['cash']" :placeholder="__('Select cash account')" />
                    @else
                        @error('throughId')<p class="font-mono text-sm text-error">{{ $message }}</p>@enderror
                    @endif
                    <x-form.date name="date" :label="__('Date')" :value="$date" range="any" required wire:model="date" />
                    <x-form.field
                        name="party" wire:model="party"
                        :label="$kind === 'income' ? __('Received from') : __('Paid to')"
                        :helper="__('Optional. Written into the narration.')"
                    />
                    <x-form.field
                        name="reference" wire:model="reference"
                        :label="$kind === 'income' ? __('Reference no.') : __('Bill no.')"
                    />
                @elseif ($kind === 'transfer')
                    <x-form.select name="fromId" wire:model="fromId" required :label="__('From')" :options="$options['money']" :placeholder="__('Choose…')" />
                    <x-form.select name="toId" wire:model="toId" required :label="__('To')" :options="$options['money']" :placeholder="__('Choose…')" />
                    <x-form.money name="amount" :label="__('Amount')" required wire:model="amount" />
                    <x-form.date name="date" :label="__('Date')" :value="$date" range="any" required wire:model="date" />
                    <x-form.field name="reference" wire:model="reference" :label="__('Reference no.')" :helper="__('Deposit slip or cheque number.')" />
                @else
                    <x-form.date name="date" :label="__('Date')" :value="$date" range="any" required wire:model="date" />

                    <x-fieldset :title="__('Lines')" :note="__('Debits and credits must be equal.')" :columns="1">
                        <div class="flex flex-col gap-4">
                            @foreach ($lines as $i => $line)
                                <div wire:key="jv-line-{{ $i }}" class="grid grid-cols-1 gap-3 border-b border-line-soft pb-4 sm:grid-cols-[minmax(0,1fr)_6rem_9rem_auto] sm:items-end">
                                    <x-form.select
                                        name="lines.{{ $i }}.ledger_id" wire:model="lines.{{ $i }}.ledger_id"
                                        :label="__('Ledger')" :options="$options['all']" :placeholder="__('Choose…')"
                                    />
                                    <x-form.select
                                        name="lines.{{ $i }}.side" wire:model.live="lines.{{ $i }}.side"
                                        :label="__('Dr / Cr')" :options="['Dr' => __('Dr'), 'Cr' => __('Cr')]" :keyed="true"
                                    />
                                    <x-form.money name="lines.{{ $i }}.amount" :label="__('Amount')" wire:model.blur="lines.{{ $i }}.amount" />
                                    @if (count($lines) > 2)
                                        <x-button wire:click="removeLine({{ $i }})" variant="ghost-danger" size="sm" :aria-label="__('Remove line :n', ['n' => $i + 1])">
                                            {{ __('Remove') }}
                                        </x-button>
                                    @endif
                                </div>
                            @endforeach
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <x-button wire:click="addLine" variant="ghost" size="sm">{{ __('Add line') }}</x-button>
                            <p class="t-num text-sm text-ink-soft">
                                {{ __('Dr') }} {{ \App\Support\Fees\Money::rupees($totals['dr']) }}
                                · {{ __('Cr') }} {{ \App\Support\Fees\Money::rupees($totals['cr']) }}
                                @if (abs($totals['dr'] - $totals['cr']) >= 0.005)
                                    <span class="t-overline ml-2 text-error">{{ __('Not balanced') }}</span>
                                @else
                                    <span class="t-overline ml-2 text-copper-text">{{ __('Balanced') }}</span>
                                @endif
                            </p>
                        </div>
                        @error('lines')
                            <p class="text-sm text-error" role="alert">{{ $message }}</p>
                        @enderror
                    </x-fieldset>

                    <x-form.field name="reference" wire:model="reference" :label="__('Reference no.')" />
                @endif

                <x-form.textarea name="narration" :label="__('Narration')" rows="2" wire:model="narration" />
            </form>

            <x-slot:footer>
                <x-button type="submit" form="entry-form" wire:loading.attr="disabled" wire:target="save" dusk="entry-save">
                    <span wire:loading.remove wire:target="save">{{ __('Save voucher') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button wire:click="close" variant="ghost">{{ __('Close') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
