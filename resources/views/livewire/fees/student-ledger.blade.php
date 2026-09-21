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
            <x-button href="{{ route('fees.collect', ['student' => $student->id]) }}" wire:navigate variant="secondary" size="sm">
                {{ __('Collect fees') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- ------------------------------------------------------------ summary --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-stat :label="__('Balance')" :value="Money::rupees($balance)" :meta="$balance < 0 ? __('in credit') : null" />
        <x-stat :label="__('Outstanding now')" :value="Money::rupees($quote['total'])" />
        <x-stat
            :label="__('Class')"
            :value="$enrollment?->schoolClass?->name ?? '—'"
            :meta="$student->admission_no"
        />
    </div>

    {{-- ------------------------------------------------- the action drawer --}}
    @if ($doing)
        <x-card :lift="false" tone="raised" accent="copper">
            @php
                $titles = [
                    'waive' => __('Waive a fine'),
                    'adjust' => __('Adjust this bill line'),
                    'writeoff' => __('Write off the whole balance'),
                    'refund' => __('Refund money'),
                    'cancel' => __('Cancel a receipt'),
                ];
                $notes = [
                    'waive' => __('Gives up a late fee that has already fallen due. The fee itself is untouched.'),
                    'adjust' => __('A correction that is neither a concession nor a waiver. A minus reduces what is owed; a plus increases it.'),
                    'writeoff' => __('Gives up every open balance this student has. Reversible, and recorded line by line.'),
                    'refund' => __('Hands money back. The student owes it again from this moment.'),
                    'cancel' => __('The receipt keeps its number and stays in the series. Every payment it made is reversed.'),
                ];
            @endphp

            <x-fieldset :title="$titles[$doing] ?? ''" :note="$notes[$doing] ?? ''" :columns="2">
                @if (in_array($doing, ['waive', 'adjust', 'refund'], true))
                    <x-form.field
                        name="amount" type="number" step="0.01" :label="__('Amount')"
                        wire:model="amount" required
                        :helper="$doing === 'adjust' ? __('Use a minus to reduce what is owed.') : null"
                    />
                @endif

                @if ($doing === 'writeoff' && $secondApprovalAbove && $quote['total'] > $secondApprovalAbove)
                    <div class="sm:col-span-2">
                        <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error">
                            {{ __('This is over :limit, which the fee rules say needs a second approval. Record whose approval in the reason.', [
                                'limit' => Money::rupees($secondApprovalAbove),
                            ]) }}
                        </p>
                    </div>
                @endif

                <div class="{{ in_array($doing, ['waive', 'adjust', 'refund'], true) ? '' : 'sm:col-span-2' }}">
                    <x-form.field name="reason" :label="__('Reason')" wire:model="reason" required
                        :helper="__('Kept for good, against your name.')" />
                </div>
            </x-fieldset>

            <div class="mt-6 flex flex-wrap items-center justify-end gap-3 border-t border-line-soft pt-6">
                <x-button wire:click="cancelAction" variant="ghost" size="sm">{{ __('Never mind') }}</x-button>
                <x-button wire:click="confirm" dusk="confirm-action">{{ __('Confirm') }}</x-button>
            </div>
        </x-card>
    @endif

    {{-- ------------------------------------------------------- outstanding --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">{{ __('Outstanding') }}</p>
            <div class="flex flex-wrap gap-2">
                @can('fees.writeoff')
                    @if ($quote['total'] > 0)
                        <x-button wire:click="start('writeoff')" variant="ghost" size="sm">{{ __('Write off') }}</x-button>
                    @endif
                @endcan
                @can('fees.refund')
                    <x-button wire:click="start('refund')" variant="ghost" size="sm">{{ __('Refund') }}</x-button>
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
                            <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($quote['lines'] as $line)
                            <tr class="border-b border-line-soft" wire:key="out-{{ $line['demand']->id }}">
                                <td data-cell="identity" class="px-6 py-3 text-left font-medium text-ink">
                                    {{ $line['head'] }}
                                    <span class="t-overline block text-ink-muted">{{ __('Instalment :n', ['n' => $line['instalment']]) }}</span>
                                </td>
                                <td data-label="{{ __('Fee') }}" class="px-4 py-3 t-num whitespace-nowrap text-ink-soft">{{ $line['due_date']->format('d M Y') }}</td>
                                <td data-label="{{ __('Due') }}" class="px-4 py-3 t-num text-right text-ink">{{ Money::group($line['gross']) }}</td>
                                <td data-label="{{ __('Fine') }}" class="px-4 py-3 t-num text-right {{ $line['fine'] > 0 ? 'text-error' : 'text-ink-muted' }}">
                                    {{ $line['fine'] > 0 ? Money::group($line['fine']) : '—' }}
                                </td>
                                <td data-label="{{ __('Fine') }}" class="px-4 py-3 t-num text-right font-medium text-ink">{{ Money::group($line['balance']) }}</td>
                                <td data-label="{{ __('Balance') }}" class="px-6 py-3 text-right whitespace-nowrap">
                                    @can('fees.waive')
                                        @if ($line['fine'] > 0)
                                            <x-button wire:click="start('waive', {{ $line['demand']->id }})" variant="ghost" size="sm">{{ __('Waive fine') }}</x-button>
                                        @endif
                                    @endcan
                                    @can('fees.adjust')
                                        <x-button wire:click="start('adjust', {{ $line['demand']->id }})" variant="ghost" size="sm">{{ __('Adjust') }}</x-button>
                                    @endcan
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>

    {{-- ---------------------------------------------------------- receipts --}}
    @if ($receipts->isNotEmpty())
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <x-fieldset :title="__('Receipts')" :columns="1">
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[36rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line">
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Number') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Date') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Mode') }}</th>
                                <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Amount') }}</th>
                                <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($receipts as $receipt)
                                <tr class="border-b border-line-soft" wire:key="r-{{ $receipt->id }}">
                                    <td data-label="{{ __('Number') }}" class="px-6 py-3 t-num text-ink">
                                        {{ $receipt->receipt_no }}
                                        @if ($receipt->isCancelled())
                                            <span class="t-overline ml-2 text-error">{{ __('Cancelled') }}</span>
                                        @endif
                                    </td>
                                    <td data-label="{{ __('Date') }}" class="px-4 py-3 t-num text-ink-soft">{{ $receipt->receipt_date->format('d M Y') }}</td>
                                    <td data-label="{{ __('Mode') }}" class="px-4 py-3 text-ink-soft">{{ $receipt->mode?->name }}</td>
                                    <td data-label="{{ __('Amount') }}" class="px-4 py-3 t-num text-right text-ink">{{ Money::group((float) $receipt->total_amount) }}</td>
                                    <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap">
                                        <x-button href="{{ route('fees.receipt', $receipt) }}" target="_blank" variant="ghost" size="sm">{{ __('Print') }}</x-button>
                                        @can('fees.receipt.cancel')
                                            @unless ($receipt->isCancelled())
                                                <x-button wire:click="start('cancel', {{ $receipt->id }})" variant="ghost" size="sm">{{ __('Cancel') }}</x-button>
                                            @endunless
                                        @endcan
                                    </td>
                                </tr>
                                @if ($receipt->isCancelled() && $receipt->cancel_reason)
                                    <tr wire:key="rc-{{ $receipt->id }}">
                                        <td colspan="5" class="pb-3 text-sm text-ink-muted">{{ $receipt->cancel_reason }}</td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-fieldset>
        </x-card>
    @endif

    {{-- --------------------------------------------------------- statement --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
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
                                        {{ $entry->demand->head?->name }} · {{ $entry->demand->instalment_seq }}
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
