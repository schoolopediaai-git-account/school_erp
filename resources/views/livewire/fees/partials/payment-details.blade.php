{{--
    How the money comes in: mode, date, remark and - for anything but cash -
    the account it is paid into, the reference number and the cheque / DD
    bank. Shown on the Collect panel and again in the confirm box, the last
    step before the receipt (owner, 2026-11-17); both are the same fields.

    $guides  true on the panel only: the page guide points at those.
--}}
@php $guides = $guides ?? false; @endphp
<div @if ($guides) data-guide="pay-mode" @endif>
    <x-form.select lookup="payment_mode" name="modeCode" :label="__('Mode')" :options="$modes" wire:model.live="modeCode" required />
</div>
<x-form.date name="payDate" :value="$payDate" :label="__('Date')" wire:model.live="payDate" required />
<x-form.field name="remark" :label="__('Remark')" wire:model="remark" />

@if ($modeCode !== 'CASH')
    {{-- Which of the school's accounts it goes into, with the
         account number (Accounts -> Bank Accounts). --}}
    @if ($depositAccounts !== [])
        <div @if ($guides) data-guide="paid-into" @endif>
            <x-form.select
                name="depositLedgerId"
                :label="__('Paid into')"
                :options="$depositAccounts"
                :placeholder="__('Select bank account')"
                wire:model="depositLedgerId"
            />
        </div>
    @else
        <div class="flex flex-col gap-2" @if ($guides) data-guide="paid-into" @endif>
            <p class="t-overline text-ink-muted">{{ __('Paid into') }}</p>
            <p class="text-sm text-ink-muted">
                {{ __('No bank account added yet.') }}
                @can('accounts.settings')
                    <a href="{{ route('accounts.bank-accounts', ['panel' => 'add']) }}" wire:navigate class="text-copper-text underline">{{ __('Add one in Accounts → Bank Accounts') }}</a>
                @endcan
            </p>
        </div>
    @endif
@endif

@if ($needsReference($modeCode))
    <div @if ($guides) data-guide="reference" @endif>
        <x-form.field name="instrumentNo" :label="__('Reference no.')" :helper="__('Cheque, DD, UPI or transaction no.')" wire:model="instrumentNo" />
    </div>
@endif
@if (in_array($modeCode, ['CHEQUE', 'DD'], true))
    {{-- The bank the cheque or DD is drawn on - for the cheque register. --}}
    <x-form.select lookup="bank" name="bankCode" :label="__('Cheque / DD bank')" :options="$banks" :placeholder="__('Select bank')" wire:model="bankCode" />
@endif
