{{--
 | The counter (M08-08).
 |
 | Every figure in the outstanding table is read-only. The cashier chooses a
 | student, a figure and a mode; how that figure is spread is the service's
 | decision, not theirs. That is the whole design, and it is why there is no
 | editable cell anywhere below.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Collect fees')"
        :subtitle="__('Find the student, see what is owed, take the payment. The amounts are worked out — nothing here is typed over.')"
    />

    {{-- ------------------------------------------------- find the student --}}
    @if (! $student)
        <x-card :lift="false" tone="raised" accent="copper">
            <div class="flex flex-col gap-5">
                <x-form.field
                    name="search"
                    :label="__('Student')"
                    :helper="__('Name, admission number, or a mobile number.')"
                    wire:model.live.debounce.350ms="search"
                    placeholder="{{ __('Start typing…') }}"
                    autofocus
                />

                @if ($matches->isNotEmpty())
                    <ul class="flex flex-col border-t border-line-soft">
                        @foreach ($matches as $match)
                            <li wire:key="match-{{ $match->id }}">
                                <button
                                    type="button"
                                    wire:click="choose({{ $match->id }})"
                                    class="flex w-full items-center gap-4 border-b border-line-soft px-2 py-3 text-left transition-colors hover:bg-surface-alt"
                                >
                                    <x-person-photo :person="$match" size="sm" />
                                    <span class="min-w-0 flex-1">
                                        <span class="block font-medium text-ink">{{ $match->fullName() }}</span>
                                        <span class="t-num block text-sm text-ink-muted">
                                            {{ $match->admission_no }}
                                            @if ($match->enrollments->first()?->schoolClass)
                                                · {{ $match->enrollments->first()->schoolClass->name }}
                                            @endif
                                        </span>
                                    </span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @elseif (mb_strlen(trim($search)) >= 2)
                    <p class="border-t border-line-soft pt-4 text-body text-ink-muted">
                        {{ __('Nobody matches “:term”.', ['term' => $search]) }}
                    </p>
                @endif
            </div>
        </x-card>
    @endif

    @if ($student && $quote)
        {{-- ----------------------------------------------------- the person --}}
        <x-card :lift="false" tone="raised" accent="copper">
            <div class="flex flex-col gap-6 sm:flex-row sm:items-start sm:justify-between">
                <div class="flex items-center gap-4">
                    <x-person-photo :person="$student" size="md" />
                    <div class="min-w-0">
                        <p class="text-lead font-medium text-ink">{{ $student->fullName() }}</p>
                        <p class="t-num text-sm text-ink-muted">
                            {{ $student->admission_no }}
                            @if ($enrollment?->schoolClass)
                                · {{ $enrollment->schoolClass->name }}@if ($enrollment->section) ({{ $enrollment->section->name }})@endif
                            @endif
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    @if ($quote['advance'] > 0)
                        <span class="t-overline border border-line-soft bg-surface-tint px-3 py-2 text-copper-text">
                            {{ __(':amount in credit', ['amount' => \App\Support\Fees\Money::rupees($quote['advance'])]) }}
                        </span>
                    @endif
                    <x-button href="{{ route('fees.student', $student->id) }}" wire:navigate variant="ghost" size="sm">{{ __('Full record') }}</x-button>
                    <x-button wire:click="clearStudent" variant="ghost" size="sm">{{ __('Change student') }}</x-button>
                </div>
            </div>

            <div class="mt-6 grid grid-cols-1 gap-4 border-t border-line-soft pt-6 sm:grid-cols-3">
                <x-stat :label="__('Outstanding')" :value="\App\Support\Fees\Money::rupees($quote['total'])" />
                <x-stat
                    :label="__('Of which overdue')"
                    :value="\App\Support\Fees\Money::rupees($quote['overdue'])"
                    :meta="$quote['overdue'] > 0 ? __('past the grace period') : null"
                />
                <x-stat :label="__('Bill lines open')" :value="count($quote['lines'])" />
            </div>
        </x-card>

        {{-- --------------------------------------------------- what is owed --}}
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <x-fieldset :title="__('What is owed')" :note="__('Worked out from the price list, the concessions granted and the late-fee rule. Nothing here is typed.')" :columns="1">
                @if ($quote['lines'] === [])
                    <div class="px-2 py-10 text-center">
                        <p class="text-lead text-ink">{{ __('Nothing outstanding') }}</p>
                        <p class="mt-1 text-body text-ink-muted">{{ __('This student is fully paid up for the session.') }}</p>
                    </div>
                @else
                    <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                        <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1">
                            <thead>
                                <tr class="border-b border-line">
                                    <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Fee') }}</th>
                                    <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Due') }}</th>
                                    <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Amount') }}</th>
                                    <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Concession') }}</th>
                                    <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Fine') }}</th>
                                    <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Paid') }}</th>
                                    <th class="px-6 py-3 t-overline text-right text-ink-muted">{{ __('Balance') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($quote['lines'] as $line)
                                    <tr class="border-b border-line-soft" wire:key="line-{{ $line['demand']->id }}">
                                        <td data-cell="identity" class="px-6 py-3 text-left font-medium text-ink">
                                            {{ $line['head'] }}
                                            <span class="t-overline block text-ink-muted">{{ __('Instalment :n', ['n' => $line['instalment']]) }}</span>
                                        </td>
                                        <td data-label="{{ __('Fee') }}" class="px-4 py-3 whitespace-nowrap">
                                            <span class="t-num block text-ink">{{ $line['due_date']->format('d M Y') }}</span>
                                            @if ($line['days_overdue'] > 0)
                                                <span class="t-overline block text-error">{{ trans_choice('{1}1 day late|[2,*]:count days late', $line['days_overdue'], ['count' => $line['days_overdue']]) }}</span>
                                            @endif
                                        </td>
                                        <td data-label="{{ __('Due') }}" class="px-4 py-3 t-num text-right text-ink">{{ \App\Support\Fees\Money::group($line['gross']) }}</td>
                                        <td data-label="{{ __('Concession') }}" class="px-4 py-3 t-num text-right {{ $line['concession'] > 0 ? 'text-copper-text' : 'text-ink-muted' }}">
                                            {{ $line['concession'] > 0 ? '−'.\App\Support\Fees\Money::group($line['concession']) : '—' }}
                                        </td>
                                        <td data-label="{{ __('Fine') }}" class="px-4 py-3 t-num text-right {{ $line['fine'] > 0 ? 'text-error' : 'text-ink-muted' }}">
                                            {{ $line['fine'] > 0 ? '+'.\App\Support\Fees\Money::group($line['fine']) : '—' }}
                                        </td>
                                        <td data-label="{{ __('Fine') }}" class="px-4 py-3 t-num text-right text-ink-muted">
                                            {{ $line['paid'] > 0 ? \App\Support\Fees\Money::group($line['paid']) : '—' }}
                                        </td>
                                        <td data-label="{{ __('Paid') }}" class="px-6 py-3 t-num text-right font-medium text-ink">{{ \App\Support\Fees\Money::group($line['balance']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr class="border-t-2 border-ink">
                                    <th scope="row" colspan="6" class="px-6 py-3 text-right font-medium text-ink">{{ __('Total outstanding') }}</th>
                                    <td class="px-6 py-3 t-num text-right text-lead font-medium text-ink">{{ \App\Support\Fees\Money::group($quote['total']) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @endif
            </x-fieldset>
        </x-card>

        {{-- ------------------------------------------------- take the money --}}
        <x-card :lift="false" tone="raised" accent="copper">
            <x-fieldset :title="__('Take the payment')" :columns="3">
                <div class="flex flex-col gap-2">
                    <x-form.field name="amount" type="number" step="0.01" min="0" :label="__('Amount')" wire:model="amount" required />
                    @if ($quote['total'] > 0)
                        <x-button wire:click="payAll" variant="ghost" size="sm">
                            {{ __('Pay all — :amount', ['amount' => \App\Support\Fees\Money::rupees($quote['total'])]) }}
                        </x-button>
                    @endif
                </div>

                <x-form.select name="modeCode" :label="__('Mode')" :options="$modes" wire:model.live="modeCode" required />
                <x-form.date name="payDate" :label="__('Date')" wire:model.live="payDate" required />

                @if (in_array($modeCode, ['CHEQUE', 'DD', 'BANK', 'UPI', 'CARD', 'ONLINE'], true))
                    <x-form.field name="instrumentNo" :label="__('Reference number')" :helper="__('Cheque, DD, UPI or transaction number.')" wire:model="instrumentNo" />
                    <x-form.field name="bankName" :label="__('Bank')" wire:model="bankName" />
                @endif

                <x-form.field name="remark" :label="__('Remark')" wire:model="remark" />
            </x-fieldset>

            <div class="mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-line-soft pt-6">
                <p class="text-sm text-ink-muted">
                    {{ __('A payment clears the oldest instalment first, and the fine before the fee.') }}
                </p>
                <x-button wire:click="collect" wire:loading.attr="disabled" wire:target="collect" dusk="collect">
                    <span wire:loading.remove wire:target="collect">{{ __('Collect & issue receipt') }}</span>
                    <span wire:loading wire:target="collect">{{ __('Collecting…') }}</span>
                </x-button>
            </div>
        </x-card>

        {{-- ------------------------------------------------ the receipt just issued --}}
        @if ($lastReceipt)
            <div class="border-l-[3px] border-l-copper bg-surface-tint px-5 py-4">
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <p class="t-overline text-copper-text">{{ __('Receipt issued') }}</p>
                        <p class="mt-1 text-lead text-ink">
                            {{ $lastReceipt->receipt_no }} · {{ \App\Support\Fees\Money::rupees((float) $lastReceipt->total_amount) }}
                        </p>
                        @if ((float) $lastReceipt->advance_amount > 0)
                            <p class="text-sm text-ink-soft">
                                {{ __(':amount held as credit against the next instalment.', ['amount' => \App\Support\Fees\Money::rupees((float) $lastReceipt->advance_amount)]) }}
                            </p>
                        @endif
                    </div>
                    <x-button href="{{ route('fees.receipt', $lastReceipt) }}" target="_blank" variant="secondary" size="sm">
                        {{ __('Print receipt') }}
                    </x-button>
                </div>
            </div>
        @endif

        {{-- ------------------------------------------------------- past receipts --}}
        @if ($history->isNotEmpty())
            <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
                <x-fieldset :title="__('Earlier receipts')" :columns="1">
                    <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                        <table class="w-full min-w-[34rem] border-collapse text-body" data-stack data-pin="1">
                            <thead>
                                <tr class="border-b border-line">
                                    <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Number') }}</th>
                                    <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Date') }}</th>
                                    <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Mode') }}</th>
                                    <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Amount') }}</th>
                                    <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Print') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($history as $receipt)
                                    <tr class="border-b border-line-soft" wire:key="rcpt-{{ $receipt->id }}">
                                        <td data-label="{{ __('Number') }}" class="px-6 py-3 t-num text-ink">
                                            {{ $receipt->receipt_no }}
                                            @if ($receipt->isCancelled())
                                                <span class="t-overline ml-2 text-error">{{ __('Cancelled') }}</span>
                                            @endif
                                        </td>
                                        <td data-label="{{ __('Date') }}" class="px-4 py-3 t-num text-ink-soft">{{ $receipt->receipt_date->format('d M Y') }}</td>
                                        <td data-label="{{ __('Mode') }}" class="px-4 py-3 text-ink-soft">{{ $receipt->mode?->name }}</td>
                                        <td data-label="{{ __('Amount') }}" class="px-4 py-3 t-num text-right text-ink">{{ \App\Support\Fees\Money::group((float) $receipt->total_amount) }}</td>
                                        <td data-cell="actions" class="px-6 py-3 text-right">
                                            <x-button href="{{ route('fees.receipt', $receipt) }}" target="_blank" variant="ghost" size="sm">{{ __('Print') }}</x-button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-fieldset>
            </x-card>
        @endif

        {{-- A quiet, honest note: these figures follow rules nobody has signed. --}}
        <p class="text-sm text-ink-muted">
            {{ __('Working to proposed rules pending the accountant’s sign-off:') }}
            {{ implode(' · ', $unsigned) }}.
        </p>
    @endif
</div>
