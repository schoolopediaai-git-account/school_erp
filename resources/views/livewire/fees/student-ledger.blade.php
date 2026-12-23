{{--
 | One student's fee record, and the four ways to change it (M08-26).
 |
 | Every action here needs a reason and an ability. None of them deletes
 | anything — a waiver is an entry, a write-off is a set of entries, and both
 | leave the original standing. That is the answer to the legacy system's
 | "Less" box, which did all of this invisibly.
--}}
@php use App\Support\Fees\Money; @endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="$student->fullName()"
        :subtitle="__('Fee record for the current session — every charge, concession, fine and payment, in the order the money moved.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button href="{{ route('fees.collect', ['student' => $student->id]) }}" wire:navigate variant="secondary" size="sm" data-guide="collect-button">
                {{ __('Collect fees') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="student-fee-statement" :steps="$guide" />

    {{-- ------------------------------------------------------------ summary --}}
    {{-- The balance opens the counter's dues report, every fee assigned line
         by line; what is outstanding opens the counter ready to take it; the
         class opens its roll. None of them while an action below is half
         filled in - the link would take the typed reason with it. --}}
    @php
        $linkable = $doing === '';
        $counter = fn (string $view) => route('fees.collect', ['student' => $student->id, 'view' => $view]);
    @endphp
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3" data-guide="fee-summary">
        <x-stat
            :label="__('Balance')"
            :value="Money::rupees($balance)"
            :meta="$balance < 0 ? __('in credit') : null"
            :note="__('All charges this session less all payments and relief.')"
            :href="$linkable && Gate::allows('fees.collect') ? $counter('details') : null"
        />
        <x-stat
            :label="__('Outstanding now')"
            :value="Money::rupees($quote['total'])"
            :note="__('Fees still to pay this session, late fee included.')"
            :href="$linkable ? match (true) {
                Gate::allows('fees.collect:add') => $counter('collect'),
                Gate::allows('fees.collect') => $counter('details'),
                default => null,
            } : null"
        />
        <x-stat
            :label="__('Class')"
            :value="$enrollment?->schoolClass?->name ?? '—'"
            :meta="$student->admission_no"
            :note="__('Class this student is in for the session.')"
            :href="$linkable && $enrollment && Gate::allows('students.view') ? route('students.index', ['class' => $enrollment->school_class_id]) : null"
        />
    </div>

    {{-- ------------------------------------------------- the action dialog --}}
    {{-- A centred dialog over the page (owner 2026-11-16): it opens where the
         button was pressed - Cancel on a receipt far down the page included -
         not at the top, where nobody saw it. Cancelling a receipt names it. --}}
    @if ($doing)
        @php
            $titles = [
                'waive' => __('Waive a fine'),
                'adjust' => __('Adjust this bill line'),
                'writeoff' => __('Write off the whole balance'),
                'refund' => __('Refund money'),
                'cancel' => __('Cancel a receipt'),
                'delete' => __('Delete fees from this receipt?'),
                'cancel-refund' => __('Cancel a refund'),
            ];
            $notes = [
                'waive' => __('Gives up a late fee that has already fallen due. The fee itself is untouched.'),
                'adjust' => __('A correction that is neither a concession nor a waiver. A minus reduces what is owed; a plus increases it.'),
                'writeoff' => __('Gives up every open balance this student has. Reversible, and recorded line by line.'),
                'refund' => __('Hands money back. The student owes it again from this moment.'),
                'cancel' => __('The receipt keeps its number and stays in the series. Every payment it made is reversed.'),
                'delete' => __('The ticked fees are deleted everywhere, Accounts too, and the student owes them again. Tick all to delete the whole receipt. It cannot be brought back.'),
                'cancel-refund' => __('Only if the refund was made by mistake. It keeps its number, its entry in Accounts is reversed, and the instalments can be refunded again.'),
            ];
            $confirmWords = [
                'waive' => __('Waive'),
                'adjust' => __('Adjust'),
                'writeoff' => __('Write off'),
                'refund' => __('Refund'),
                'cancel' => __('Cancel receipt'),
                'delete' => __('Delete'),
                'cancel-refund' => __('Cancel refund'),
            ];
            $cancelling = in_array($doing, ['cancel', 'delete'], true) ? $receipts->firstWhere('id', $targetId) : null;
        @endphp
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="action-dialog-{{ $doing }}-{{ $targetId }}">
            <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto border border-line-strong bg-surface-raised p-6" role="dialog" aria-modal="true" aria-labelledby="action-title" data-guide="action-box" dusk="action-box"
                 x-data x-init="$nextTick(() => $el.querySelector('input')?.focus())" x-on:keydown.escape.window="$wire.cancelAction()">
                <h2 id="action-title" class="t-title text-xl">{{ $titles[$doing] ?? '' }}</h2>
                <p class="mt-3 text-body leading-6 text-ink-soft">{{ $notes[$doing] ?? '' }}</p>

                @if ($cancelling)
                    <div class="mt-4 flex flex-wrap items-baseline justify-between gap-2 border-l-[3px] border-l-error bg-error-fill px-4 py-3" dusk="cancelling-receipt">
                        <span class="t-num text-ink">{{ $cancelling->receipt_no }} · {{ $cancelling->receipt_date->format('d M Y') }}</span>
                        <span class="t-num font-medium text-ink">{{ Money::rupees((float) $cancelling->total_amount) }}</span>
                    </div>
                @endif

                @if ($deletingParts !== [])
                    @include('livewire.fees.partials.delete-parts', ['parts' => $deletingParts, 'model' => 'deleteParts'])
                @endif

                @if ($doing === 'writeoff' && $secondApprovalAbove && $quote['total'] > $secondApprovalAbove)
                    <p class="mt-4 border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error">
                        {{ __('This is over :limit, which the fee rules say needs a second approval. Record whose approval in the reason.', [
                            'limit' => Money::rupees($secondApprovalAbove),
                        ]) }}
                    </p>
                @endif

                <div class="mt-5 flex flex-col gap-5">
                    @if (in_array($doing, ['waive', 'adjust', 'refund'], true))
                        <x-form.field
                            name="amount" type="number" step="0.01" :label="__('Amount')"
                            wire:model="amount" required
                            :helper="$doing === 'adjust' ? __('Use a minus to reduce what is owed.') : null"
                        />
                    @endif
                    <x-form.field name="reason" :label="__('Reason')" wire:model="reason" required
                        :helper="__('Kept for good, against your name.')" wire:keydown.enter="confirm" />
                </div>

                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button wire:click="cancelAction" variant="ghost">{{ __('Cancel') }}</x-button>
                    <x-button wire:click="confirm" wire:loading.attr="disabled" :variant="in_array($doing, ['cancel', 'delete', 'writeoff', 'cancel-refund'], true) ? 'danger' : 'primary'" dusk="confirm-action">{{ $confirmWords[$doing] ?? __('Confirm') }}</x-button>
                </div>
            </div>
        </div>
    @endif

    {{-- ------------------------------------------------------- outstanding --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0" data-guide="outstanding">
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">{{ __('Outstanding') }}</p>
            <div class="flex flex-wrap gap-2">
                @if ($split['can'] && $split['options'] !== [])
                    <x-button wire:click="openSplit" wire:loading.attr="disabled" wire:target="openSplit" variant="secondary" size="sm" dusk="open-split" data-guide="pay-monthly">{{ __('Pay monthly') }}</x-button>
                @endif
                @can('fees.writeoff')
                    @if ($quote['total'] > 0)
                        <x-button wire:click="start('writeoff')" variant="ghost" size="sm" data-guide="write-off">{{ __('Write off') }}</x-button>
                    @endif
                @endcan
            </div>
        </div>

        @if ($quote['lines'] === [])
            <p class="px-2 py-8 text-center text-body text-ink-muted">{{ __('Nothing outstanding.') }}</p>
        @else
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line">
                            <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Fee') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Due') }}</th>
                            <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Amount') }}</th>
                            <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Fine') }}</th>
                            <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Balance') }}</th>
                            @canany(['fees.waive', 'fees.adjust'])
                                <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                            @endcanany
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($quote['lines'] as $line)
                            <tr class="border-b border-line-soft" wire:key="out-{{ $line['demand']->id }}">
                                <td data-cell="identity" class="px-6 py-3 text-left font-medium text-ink">
                                    {{ $line['head'] }}
                                    <span class="t-overline block text-ink-muted">{{ $line['label'] }}</span>
                                </td>
                                <td data-label="{{ __('Due') }}" class="px-4 py-3 t-num whitespace-nowrap text-ink-soft">{{ $line['due_date']->format('d M Y') }}</td>
                                <td data-label="{{ __('Amount') }}" class="px-4 py-3 t-num text-right text-ink">{{ Money::group($line['gross']) }}</td>
                                @php
                                    // A waived late fee reads 0 (owner, 2026-11-18), the waived amount under it.
                                    $fineWaived = (float) ($line['fine_waived'] ?? 0);
                                    $fineShown = max(0.0, (float) $line['fine'] - $fineWaived);
                                @endphp
                                <td data-label="{{ __('Fine') }}" class="px-4 py-3 t-num text-right {{ $fineShown > 0.004 ? 'text-error' : 'text-ink-muted' }}">
                                    {{ $fineShown > 0.004 ? Money::group($fineShown) : ($fineWaived > 0.004 ? Money::group(0) : '—') }}
                                    @if ($fineWaived > 0.004)
                                        <span class="block text-sm text-ink-muted">{{ __('waived :amount', ['amount' => Money::group($fineWaived)]) }}</span>
                                    @endif
                                </td>
                                <td data-label="{{ __('Balance') }}" class="px-4 py-3 t-num text-right font-medium text-ink">{{ Money::group($line['balance']) }}</td>
                                @canany(['fees.waive', 'fees.adjust'])
                                <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap" @if ($loop->first) data-guide="row-actions" @endif>
                                    @can('fees.waive')
                                        @if ((float) ($line['fine_owing'] ?? $line['fine']) > 0.004)
                                            <x-button wire:click="start('waive', {{ $line['demand']->id }})" variant="ghost" size="sm">{{ __('Waive fine') }}</x-button>
                                        @endif
                                    @endcan
                                    @can('fees.adjust')
                                        <x-button wire:click="start('adjust', {{ $line['demand']->id }})" variant="ghost" size="sm">{{ __('Adjust') }}</x-button>
                                    @endcan
                                </td>
                                @endcanany
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>

    {{-- ------------------------------------------------------ paid monthly --}}
    @if ($split['active'] !== [])
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <x-fieldset :title="__('Paid monthly')" :note="__('Instalments this student pays month by month. Undo puts them back to one bill, until a monthly bill is paid.')" :columns="1">
                <ul class="flex flex-col">
                    @foreach ($split['active'] as $row)
                        <li class="flex flex-col gap-2 border-b border-line-soft py-3 sm:flex-row sm:items-center sm:justify-between" wire:key="split-{{ $row['split']->id }}">
                            <div class="min-w-0">
                                <p class="text-ink">
                                    {{ __('From instalment :n · :count monthly bills · :amount', ['n' => $row['split']->from_seq, 'count' => count($row['months']), 'amount' => Money::rupees($row['total'])]) }}
                                </p>
                                <p class="text-sm text-ink-muted">
                                    {{ __(':note · by :who on :date', ['note' => $row['split']->note, 'who' => $row['split']->splitBy?->name ?? '—', 'date' => $row['split']->created_at->format('d/m/Y')]) }}
                                </p>
                            </div>
                            @if ($row['undoable'])
                                <x-button wire:click="askUndoSplit({{ $row['split']->id }})" variant="ghost" size="sm" dusk="undo-split-{{ $row['split']->id }}">{{ __('Undo monthly') }}</x-button>
                            @else
                                <span class="text-sm text-ink-muted">{{ __('A monthly bill is paid, so it stays monthly.') }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-fieldset>
        </x-card>
    @endif

    @include('livewire.fees.partials.pay-monthly')

    {{-- ---------------------------------------------------------- receipts --}}
    @if ($receipts->isNotEmpty())
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0" data-guide="receipts">
            <x-fieldset :title="__('Receipts')" :columns="1">
                {{-- By the fee they paid, as on Collect fees (owner, 2026-11-17). --}}
                @include('livewire.fees.partials.receipt-groups', ['groups' => $receiptGroups, 'cancelling' => true, 'refundable' => $refundable, 'refunds' => $refunds])
            </x-fieldset>
        </x-card>
    @endif

    {{-- ------------------------------------------------ refund instalments --}}
    {{-- The ticked instalments handed back (owner, 2026-11-19): only the fee
         paid, never the late fee; the school may keep a part. The money goes
         back the way it came - the mode and bank account start as the
         instalment's latest receipt's. --}}
    @if ($refund)
        @php
            $sums = $refund['sums'];
            $needsReference = $refundMode !== 'CASH';
        @endphp
        <x-drawer wire:key="refund-panel" close="closeRefund" :label="__('Refund instalments')">
            <x-slot:header>
                <div class="flex flex-col gap-1" dusk="refund-drawer">
                    <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $student->admission_no }}</span></p>
                    <h2 class="text-xl leading-7 font-medium text-ink">{{ __('Refund fees to :name', ['name' => $student->fullName()]) }}</h2>
                    <p class="text-sm text-ink-soft">{{ __('Only the fee paid is given back, never the late fee. The instalments are then closed and are not due again.') }}</p>
                </div>
            </x-slot:header>

            <form wire:submit="askRefund" id="refund-form" class="grid max-w-3xl grid-cols-1 gap-6 sm:grid-cols-2">
                {{-- What is being refunded. --}}
                <div class="sm:col-span-2">
                    <table class="w-full border-collapse text-body">
                        <thead>
                            <tr class="border-b border-line">
                                <th class="t-overline px-2 py-2 text-left text-ink-muted">{{ __('Instalment') }}</th>
                                <th class="t-overline px-2 py-2 text-right text-ink-muted">{{ __('Fee paid') }}</th>
                                <th class="t-overline px-2 py-2 text-right text-ink-muted">{{ __('Kept') }}</th>
                                <th class="t-overline px-2 py-2 text-right text-ink-muted">{{ __('Given back') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($refund['rows'] as $id => $row)
                                @php $share = $sums['lines'][$id] ?? null; @endphp
                                <tr class="border-b border-line-soft" wire:key="refund-line-{{ $id }}">
                                    <td class="px-2 py-2 text-ink">{{ collect($receiptGroups)->firstWhere('demand_id', $id)['what'] ?? $row['head_name'] }}</td>
                                    <td class="t-num px-2 py-2 text-right text-ink">{{ Money::group($row['paid']) }}</td>
                                    <td class="t-num px-2 py-2 text-right text-ink-soft">{{ $share ? Money::group($share['deduction']) : '—' }}</td>
                                    <td class="t-num px-2 py-2 text-right font-medium text-ink">{{ $share ? Money::group($share['net']) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        @if ($sums)
                            <tfoot>
                                <tr class="border-t-2 border-ink">
                                    <th scope="row" class="px-2 py-2 text-left font-medium text-ink">{{ __('Total') }}</th>
                                    <td class="t-num px-2 py-2 text-right font-medium text-ink">{{ Money::group($sums['gross']) }}</td>
                                    <td class="t-num px-2 py-2 text-right font-medium text-ink" dusk="refund-kept">{{ Money::group($sums['deduction']) }}</td>
                                    <td class="t-num px-2 py-2 text-right text-lead font-medium text-ink" dusk="refund-net">{{ Money::group($sums['net']) }}</td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>

                <div class="sm:col-span-2">
                    <x-form.radio-group name="deductType" :label="__('Does the school keep any part?')" wire:model.live="deductType"
                        :options="[
                            \App\Models\FeeRefund::DEDUCT_NONE => __('No, give it all back'),
                            \App\Models\FeeRefund::DEDUCT_PERCENT => __('Yes, a percentage'),
                            \App\Models\FeeRefund::DEDUCT_AMOUNT => __('Yes, an amount'),
                        ]" />
                    @error('deductType') <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                </div>

                @if ($deductType === \App\Models\FeeRefund::DEDUCT_PERCENT)
                    <x-form.field name="deductValue" type="number" step="0.01" min="0" max="100" :label="__('Percentage kept')"
                        wire:model.live.debounce.400ms="deductValue" required :helper="__('Of the fee paid. Goes into Accounts as Fee refund deduction.')" dusk="deduct-value" />
                @elseif ($deductType === \App\Models\FeeRefund::DEDUCT_AMOUNT)
                    <x-form.money name="deductValue" :label="__('Amount kept')" wire:model.live.debounce.400ms="deductValue" required
                        :helper="__('Goes into Accounts as Fee refund deduction.')" />
                @endif
                @if ($refund['problem'] && $deductType !== \App\Models\FeeRefund::DEDUCT_NONE)
                    <p class="text-sm text-error sm:col-span-2" role="status">{{ $refund['problem'] }}</p>
                @endif

                <x-form.date name="refundOn" :label="__('Date given back')" :value="$refundOn" wire:model="refundOn" range="past" required />
                <x-form.select name="refundMode" :label="__('Given back by')" :options="$refund['modes']" :keyed="true" wire:model.live="refundMode" required />

                @if ($refundMode !== 'CASH')
                    {{-- Out of the account the fee came into, unless changed. --}}
                    @if ($refund['banks'] !== [])
                        <x-form.select name="refundBank" :label="__('Paid from')" :options="$refund['banks']" :keyed="true"
                            :placeholder="__('Select bank account')" :helper="__('The school bank account the money goes out of. It starts as the one the fee was paid into.')"
                            wire:model="refundBank" />
                    @else
                        <div class="flex flex-col gap-2">
                            <p class="t-overline text-ink-muted">{{ __('Paid from') }}</p>
                            <p class="text-sm text-ink-muted">{{ __('No bank account added yet.') }}</p>
                        </div>
                    @endif
                @endif

                @if ($needsReference)
                    <x-form.field name="refundReference" :label="__('Reference number')" :helper="__('Cheque, UPI or transaction number.')" wire:model="refundReference" maxlength="100" />
                @endif

                <div class="sm:col-span-2">
                    <x-form.field name="refundReason" :label="__('Reason')" wire:model="refundReason" required maxlength="300"
                        :helper="__('Kept for good, against your name.')" dusk="refund-reason" />
                </div>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="refund-form" wire:loading.attr="disabled" wire:target="askRefund" dusk="refund-save">
                    {{ $sums ? __('Refund :amount', ['amount' => Money::rupees($sums['net'])]) : __('Refund') }}
                </x-button>
                <x-button wire:click="closeRefund" variant="ghost">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>

        {{-- Money is going out: asked once more, with the figures. --}}
        @if ($refundConfirming && $sums)
            <x-confirm
                :title="__('Give back :amount to :name?', ['amount' => Money::rupees($sums['net']), 'name' => $student->fullName()])"
                :body="__('The ticked instalments will be closed as refunded. Accounts gets a Payment entry straight away.')"
                :confirm="__('Refund')"
                action="confirmRefund"
                cancel="cancelRefundConfirm"
                variant="primary"
                center
                dusk="refund-confirm"
            >
                <dl class="mt-4 flex flex-col gap-2 border-t border-line-soft pt-4 text-body">
                    <div class="flex justify-between gap-4"><dt class="text-ink-soft">{{ __('Fee paid') }}</dt><dd class="t-num text-ink">{{ Money::rupees($sums['gross']) }}</dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-ink-soft">{{ __('School keeps') }}</dt><dd class="t-num text-ink">{{ Money::rupees($sums['deduction']) }}</dd></div>
                    <div class="flex justify-between gap-4"><dt class="font-medium text-ink">{{ __('Given back') }}</dt><dd class="t-num font-medium text-ink">{{ Money::rupees($sums['net']) }}</dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-ink-soft">{{ __('By') }}</dt><dd class="text-ink">{{ $refund['modes'][$refundMode] ?? $refundMode }}@if ($refundMode !== 'CASH' && $refundBank !== '') · {{ $refund['banks'][(int) $refundBank] ?? '' }}@endif</dd></div>
                </dl>
            </x-confirm>
        @endif
    @endif

    {{-- --------------------------------------------------------- statement --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0" data-guide="statement">
        <x-fieldset
            :title="__('Statement')"
            :note="__('Every entry, oldest first. A positive figure is something owed; a negative one reduces it. Nothing is ever removed — a correction is a new line.')"
            :columns="1"
        >
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line">
                            <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Date') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Entry') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Against') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Reason') }}</th>
                            <th class="px-6 py-3 t-overline text-right text-ink-muted">{{ __('Amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($statement as $entry)
                            <tr class="border-b border-line-soft {{ $entry->isReversal() ? 'text-ink-muted' : '' }}" wire:key="e-{{ $entry->id }}">
                                <td data-label="{{ __('Date') }}" class="px-6 py-3 t-num whitespace-nowrap text-ink-soft">{{ $entry->value_date->format('d M Y') }}</td>
                                <td data-label="{{ __('Entry') }}" class="px-4 py-3">
                                    <span class="t-overline {{ (float) $entry->amount > 0 ? 'text-ink' : 'text-copper-text' }}">{{ str_replace('_', ' ', $entry->type) }}</span>
                                </td>
                                <td data-label="{{ __('Against') }}" class="px-4 py-3 text-ink-soft">
                                    @if ($entry->demand)
                                        {{ $entry->demand->head?->name }} · {{ $entry->demand->instalmentLabel() }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td data-label="{{ __('Reason') }}" class="px-4 py-3 text-sm text-ink-muted">{{ $entry->reason ?? '—' }}</td>
                                <td data-label="{{ __('Amount') }}" class="px-6 py-3 t-num text-right {{ (float) $entry->amount > 0 ? 'text-ink' : 'text-copper-text' }}">
                                    {{ (float) $entry->amount > 0 ? '+' : '−' }}{{ Money::group(abs((float) $entry->amount)) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t-2 border-ink">
                            <th scope="row" colspan="4" class="px-6 py-3 text-right font-medium text-ink">{{ __('Balance') }}</th>
                            <td class="px-6 py-3 t-num text-right text-lead font-medium text-ink">{{ Money::rupees($balance) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </x-fieldset>
    </x-card>
</div>
