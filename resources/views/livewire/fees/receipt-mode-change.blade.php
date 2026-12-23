{{--
 | "Change mode" on a receipt (owner, 2026-11-20). Step 1: the new mode,
 | the account it went into, the reference and a reason. Step 2: a confirm
 | box naming what moves in Accounts. Opened by CollectFees' Receipts list.
--}}
<div>
    @if ($receipt)
        @php
            $needsReference = $modeCode !== 'CASH';
            $bankMode = in_array($modeCode, \App\Services\FeeReceiptModeChangeService::BANK_MODES, true);
        @endphp

        @if ($step === 'form')
            <x-confirm
                :title="__('Change mode of receipt :no', ['no' => $receipt->receipt_no])"
                :body="__(':amount, now :mode. The amount, the fees and the date stay as they are.', ['amount' => $amount, 'mode' => $fromMode.($receipt->depositAccount ? ' · '.$receipt->depositAccount->name : '')])"
                :confirm="__('Next')"
                action="review"
                cancel="close"
                variant="primary"
                ready="($wire.reason ?? '').trim() !== ''"
                center
                wide
                dusk="receipt-mode-box"
            >
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <x-form.select lookup="payment_mode" name="modeCode" :label="__('New mode')" :options="$modes" wire:model.live="modeCode" required dusk="receipt-mode-select" />

                    @if ($modeCode !== 'CASH')
                        @if ($accounts !== [])
                            <x-form.select
                                name="depositLedgerId"
                                :label="__('Paid into')"
                                :options="$accounts"
                                :placeholder="__('Select bank account')"
                                wire:model.live="depositLedgerId"
                                dusk="receipt-mode-account"
                            />
                        @else
                            <div class="flex flex-col gap-2">
                                <p class="t-overline text-ink-muted">{{ __('Paid into') }}</p>
                                <p class="text-sm text-ink-muted">{{ __('No bank account added yet.') }}</p>
                            </div>
                        @endif
                    @endif

                    @if ($needsReference)
                        <x-form.field name="instrumentNo" :label="__('Reference no.')" :helper="__('Cheque, DD, UPI or transaction no.')" wire:model="instrumentNo" />
                    @endif

                    @if ($bankMode)
                        <x-form.select lookup="bank" name="bankCode" :label="__('Cheque / DD bank')" :options="$banks" :placeholder="__('Select bank')" wire:model="bankCode" />
                    @endif

                    <div class="sm:col-span-2">
                        <x-form.field
                            name="reason"
                            :label="__('Why is it changed?')"
                            wire:model="reason"
                            wire:keydown.enter.prevent="review"
                            required
                            dusk="receipt-mode-reason"
                        />
                    </div>
                </div>
            </x-confirm>
        @else
            <x-confirm
                :title="__('Change receipt :no to :mode?', ['no' => $receipt->receipt_no, 'mode' => $toMode])"
                :body="$fromPlace !== $toPlace
                    ? __('In Accounts, :amount moves from :from to :to. The voucher keeps its number and the change is written in its edit log.', ['amount' => $amount, 'from' => $fromPlace, 'to' => $toPlace])
                    : __('The receipt\'s details change; the money stays in :place in Accounts.', ['place' => $toPlace])"
                :confirm="__('Change mode')"
                action="save"
                cancel="close"
                back="back"
                variant="primary"
                center
                dusk="receipt-mode-confirm"
            >
                <dl class="mt-4 flex flex-col gap-1 text-sm">
                    <div class="flex gap-4">
                        <dt class="w-24 shrink-0 text-ink-muted">{{ __('Was') }}</dt>
                        <dd class="text-ink">{{ $fromMode }}@if ($receipt->depositAccount) · {{ $receipt->depositAccount->name }}@endif</dd>
                    </div>
                    <div class="flex gap-4">
                        <dt class="w-24 shrink-0 text-ink-muted">{{ __('Becomes') }}</dt>
                        <dd class="font-medium text-ink">{{ $toMode }}@if ($modeCode !== 'CASH' && $depositLedgerId !== '' && isset($accounts[(int) $depositLedgerId])) · {{ $accounts[(int) $depositLedgerId] }}@endif</dd>
                    </div>
                    <div class="flex gap-4">
                        <dt class="w-24 shrink-0 text-ink-muted">{{ __('Reason') }}</dt>
                        <dd class="text-ink">{{ $reason }}</dd>
                    </div>
                </dl>
            </x-confirm>
        @endif
    @endif
</div>
