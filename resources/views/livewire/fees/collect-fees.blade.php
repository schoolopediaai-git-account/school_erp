{{--
 | The counter (M08-08).
 |
 | Every figure in the outstanding table is read-only. The cashier chooses a
 | student, a figure and a mode; how that figure is spread is the service's
 | decision, not theirs. That is the whole design, and it is why there is no
 | editable cell anywhere below.
 |
 | The list stays on the page. A student opens in a side panel over it, like
 | a student's record does: "Collect" on a row opens it on taking a payment,
 | the row itself on the assigned fees and dues.
--}}
@php
    $needsReference = fn (?string $mode) => in_array($mode, ['CHEQUE', 'DD', 'BANK', 'UPI', 'CARD', 'ONLINE'], true);
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Collect fees')"
        :subtitle="__('Find the student, see what is owed, take the payment. The amounts are worked out — nothing here is typed over.')"
    />

    {{-- ------------------------------------------------- find the student --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-col gap-5">
            {{-- Search, narrowed by class and section. A class on its own
                 lists that class, so a cashier can walk down it. --}}
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4 lg:items-start">
                <div class="sm:col-span-2">
                    <x-form.field
                        name="search"
                        :label="__('Student')"
                        :helper="__('Name, admission number, or a mobile number.')"
                        wire:model.live.debounce.350ms="search"
                        placeholder="{{ __('Start typing…') }}"
                        autofocus
                    />
                </div>
                <x-form.select name="class" :label="__('Class')" :options="$classes" :placeholder="__('All classes')" wire:model.live="class" />
                <x-form.select
                    name="section"
                    :label="__('Section')"
                    :options="$sections"
                    :placeholder="$class ? __('All sections') : __('Pick a class first')"
                    :disabled="! $class"
                    wire:model.live="section"
                />
            </div>

            @if ($search !== '' || $class)
                <div class="flex items-center justify-between gap-3">
                    <p class="t-overline text-ink-muted">
                        {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $matches->count(), ['count' => $matches->count()]) }}
                    </p>
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                </div>
            @endif

            @if ($matches->isNotEmpty())
                <ul class="flex flex-col border-t border-line-soft">
                    @foreach ($matches as $match)
                        <li wire:key="match-{{ $match->id }}" @class([
                            'flex items-center gap-3 border-b border-line-soft pr-2 transition-colors hover:bg-surface-alt',
                            'bg-surface-tint' => $studentId === $match->id,
                        ])>
                            {{-- The row opens the details; Collect is the quick way. --}}
                            <button
                                type="button"
                                wire:click="choose({{ $match->id }})"
                                class="flex min-w-0 flex-1 items-center gap-4 px-2 py-3 text-left"
                            >
                                <x-person-photo :person="$match" size="sm" />
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium text-ink">{{ $match->fullName() }}</span>
                                    <span class="t-num block text-sm text-ink-muted">
                                        {{ $match->admission_no }}
                                        @if ($match->enrollments->first()?->schoolClass)
                                            · {{ $match->enrollments->first()->classLabel() }}
                                        @endif
                                    </span>
                                </span>
                                <span class="t-label hidden shrink-0 text-sm text-ink-muted sm:inline">{{ __('Details') }} →</span>
                            </button>
                            <x-button size="sm" wire:click="collectFor({{ $match->id }})" wire:loading.attr="disabled" wire:target="collectFor({{ $match->id }})">
                                {{ __('Collect') }}
                            </x-button>
                        </li>
                    @endforeach
                </ul>
            @elseif (mb_strlen(trim($search)) >= 2)
                <p class="border-t border-line-soft pt-4 text-body text-ink-muted">
                    {{ __('Nobody matches “:term”.', ['term' => $search]) }}
                </p>
            @elseif ($class)
                <p class="border-t border-line-soft pt-4 text-body text-ink-muted">
                    {{ __('No students in this class this session.') }}
                </p>
            @endif
        </div>
    </x-card>

    {{-- A quiet, honest note: these figures follow rules nobody has signed. --}}
    <p class="text-sm text-ink-muted">
        {{ __('Working to proposed rules pending the accountant’s sign-off:') }}
        {{ implode(' · ', $unsigned) }}.
    </p>

    {{-- ======================================================= the side panel
         One panel, two views: Collect (take a payment, with every fee
         assigned) and Details (the assigned fees and dues, as a report). --}}
    @if ($student && $quote && $sheet)
        @php
            $statusLabel = [
                'PAID' => [__('Paid'), 'bg-success-fill text-success'],
                'PART_PAID' => [__('Part paid'), 'bg-warning-fill text-warning'],
                'OVERDUE' => [__('Overdue'), 'bg-error-fill text-error'],
                'DUE' => [__('Due'), 'bg-surface-sunk text-ink-soft'],
                'WRITTEN_OFF' => [__('Written off'), 'bg-surface-sunk text-ink-muted'],
                'CARRIED' => [__('Carried forward'), 'bg-surface-sunk text-ink-muted'],
            ];
            $money = fn ($value) => \App\Support\Fees\Money::group($value);
        @endphp

        <x-drawer wire:key="fees-drawer" close="clearStudent" :label="__('Fees for :name', ['name' => $student->fullName()])" :wide="true">
            <x-slot:header>
                <div class="flex flex-col gap-4">
                    <div class="flex items-center gap-4">
                        <x-person-photo :person="$student" size="md" />
                        <div class="min-w-0">
                            <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $student->admission_no }}</span></p>
                            <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $student->fullName() }}</h2>
                            <p class="flex flex-wrap items-center gap-2 pt-2 text-sm text-ink-soft">
                                {{ $enrollment?->classLabel() ?? __('Not enrolled this session') }}
                                @if ($quote['advance'] > 0)
                                    <span class="t-overline bg-surface-tint px-2 py-0.5 text-copper-text">
                                        {{ __(':amount in credit', ['amount' => \App\Support\Fees\Money::rupees($quote['advance'])]) }}
                                    </span>
                                @endif
                            </p>
                        </div>
                    </div>

                    {{-- The two views of one student. --}}
                    <div class="flex gap-6 border-b border-line" role="tablist">
                        @foreach (['collect' => __('Collect'), 'details' => __('Assigned fees & dues')] as $key => $label)
                            <button
                                type="button"
                                role="tab"
                                aria-selected="{{ $panel === $key ? 'true' : 'false' }}"
                                wire:click="showPanel('{{ $key }}')"
                                @class([
                                    't-label -mb-px border-b-2 pb-2 text-sm transition-colors',
                                    'border-copper text-copper-text' => $panel === $key,
                                    'border-transparent text-ink-muted hover:text-ink' => $panel !== $key,
                                ])
                            >{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
            </x-slot:header>

            <div class="flex flex-col gap-8">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <x-stat :label="__('Assigned')" :value="\App\Support\Fees\Money::rupees($sheet['totals']['gross'])" />
                    <x-stat :label="__('Paid')" :value="\App\Support\Fees\Money::rupees($sheet['totals']['paid'])" />
                    <x-stat
                        :label="__('Outstanding')"
                        :value="\App\Support\Fees\Money::rupees($quote['total'])"
                        :meta="$quote['overdue'] > 0 ? __(':amount overdue', ['amount' => \App\Support\Fees\Money::rupees($quote['overdue'])]) : null"
                    />
                </div>

                @if ($panel === 'collect')
                    {{-- ------------------------------------------ take the money --}}
                    <x-fieldset :title="__('Take the payment')" :note="__('A payment clears the oldest instalment first, and the fine before the fee.')" :columns="2">
                        {{-- Waive off first: what is given up comes off what is
                             paid, and the amount follows it. --}}
                        @can('fees.waive')
                            <div class="col-span-full grid grid-cols-1 gap-5 border-l-[3px] border-l-amber bg-surface-alt px-4 py-4 sm:grid-cols-2">
                                <x-form.field
                                    name="waive"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    :label="__('Waive off (₹)')"
                                    :helper="__('Given up, oldest instalment first. Leave blank for none.')"
                                    wire:model.live.debounce.400ms="waive"
                                />
                                <x-form.field
                                    name="waiveReason"
                                    :label="__('Reason')"
                                    :required="(float) ($waive ?: 0) > 0"
                                    :helper="__('Kept with the waiver on the student\'s fee record.')"
                                    wire:model="waiveReason"
                                />
                            </div>
                        @endcan

                        <div class="flex flex-col gap-2">
                            <x-form.field
                                name="amount"
                                type="number"
                                step="0.01"
                                min="0"
                                :label="__('Amount to pay')"
                                :helper="(float) ($waive ?: 0) > 0 ? __('What is left after the waiver') : null"
                                wire:model="amount"
                                required
                            />
                            @if ($quote['total'] > 0 && (float) ($waive ?: 0) <= 0)
                                <x-button wire:click="payAll" variant="ghost" size="sm">
                                    {{ __('Pay all — :amount', ['amount' => \App\Support\Fees\Money::rupees($quote['total'])]) }}
                                </x-button>
                            @endif
                        </div>

                        <x-form.select name="modeCode" :label="__('Mode')" :options="$modes" wire:model.live="modeCode" required />
                        <x-form.date name="payDate" :value="$payDate" :label="__('Date')" wire:model.live="payDate" required />
                        <x-form.field name="remark" :label="__('Remark')" wire:model="remark" />

                        @if ($needsReference($modeCode))
                            <x-form.field name="instrumentNo" :label="__('Reference number')" :helper="__('Cheque, DD, UPI or transaction number.')" wire:model="instrumentNo" />
                            <x-form.field name="bankName" :label="__('Bank')" wire:model="bankName" />
                        @endif
                    </x-fieldset>

                    {{-- ------------------------------------ the receipt just issued --}}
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

                    {{-- ------------------------------------------- fees assigned --}}
                    <x-fieldset :title="__('Fees assigned')" :note="__('Every fee on this student for the session, paid or not.')" :columns="1">
                        @forelse ($sheet['lines'] as $line)
                            <div wire:key="assigned-{{ $line['demand']->id }}" class="flex items-center justify-between gap-4 border-b border-line-soft py-2.5 last:border-0">
                                <div class="min-w-0">
                                    <p class="text-body text-ink">
                                        {{ $line['head'] }}
                                        <span class="text-ink-muted">· {{ __('Instalment :n', ['n' => $line['instalment']]) }}</span>
                                    </p>
                                    <p class="t-num text-sm text-ink-muted">{{ __('Due :date', ['date' => $line['due_date']->format('d M Y')]) }}</p>
                                </div>
                                <div class="flex shrink-0 items-center gap-3 text-right">
                                    <span class="t-num text-sm text-ink-soft">{{ $money($line['gross']) }}</span>
                                    <span @class(['t-overline px-2 py-0.5', $statusLabel[$line['status']][1]])>{{ $statusLabel[$line['status']][0] }}</span>
                                    <span class="t-num w-20 text-body font-medium text-ink">{{ $money($line['balance']) }}</span>
                                </div>
                            </div>
                        @empty
                            <p class="text-body text-ink-muted">{{ __('No fees are assigned to this student this session.') }}</p>
                        @endforelse
                    </x-fieldset>
                @else
                    {{-- ------------------------------------- the dues report --}}
                    <x-fieldset :title="__('Assigned fees and dues')" :note="__('Worked out from the price list, concessions, late fees, waivers and payments. Nothing here is typed.')" :columns="1">
                        @if ($sheet['lines'] === [])
                            <p class="py-6 text-body text-ink-muted">{{ __('No fees are assigned to this student this session.') }}</p>
                        @else
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                                    <thead>
                                        <tr class="border-b border-line">
                                            <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Fee') }}</th>
                                            <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Due') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Concession') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Fine') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Waived') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Paid') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Balance') }}</th>
                                            <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Status') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($sheet['lines'] as $line)
                                            <tr class="border-b border-line-soft" wire:key="due-{{ $line['demand']->id }}">
                                                <td data-cell="identity" class="px-3 py-3 text-left font-medium text-ink">
                                                    {{ $line['head'] }}
                                                    <span class="t-overline block text-ink-muted">{{ __('Instalment :n', ['n' => $line['instalment']]) }}</span>
                                                </td>
                                                <td data-label="{{ __('Due') }}" class="px-3 py-3 whitespace-nowrap">
                                                    <span class="t-num block text-ink">{{ $line['due_date']->format('d M Y') }}</span>
                                                    @if ($line['days_overdue'] > 0)
                                                        <span class="t-overline block text-error">{{ trans_choice('{1}1 day late|[2,*]:count days late', $line['days_overdue'], ['count' => $line['days_overdue']]) }}</span>
                                                    @endif
                                                </td>
                                                <td data-label="{{ __('Amount') }}" class="t-num px-3 py-3 text-right text-ink">{{ $money($line['gross']) }}</td>
                                                <td data-label="{{ __('Concession') }}" class="t-num px-3 py-3 text-right {{ $line['concession'] > 0 ? 'text-copper-text' : 'text-ink-muted' }}">
                                                    {{ $line['concession'] > 0 ? '−'.$money($line['concession']) : '—' }}
                                                </td>
                                                <td data-label="{{ __('Fine') }}" class="t-num px-3 py-3 text-right {{ $line['fine'] > 0 ? 'text-error' : 'text-ink-muted' }}">
                                                    {{ $line['fine'] > 0 ? '+'.$money($line['fine']) : '—' }}
                                                </td>
                                                <td data-label="{{ __('Waived') }}" class="t-num px-3 py-3 text-right {{ $line['relief'] > 0 ? 'text-copper-text' : 'text-ink-muted' }}">
                                                    {{ $line['relief'] > 0 ? '−'.$money($line['relief']) : '—' }}
                                                </td>
                                                <td data-label="{{ __('Paid') }}" class="t-num px-3 py-3 text-right text-ink-soft">{{ $line['paid'] > 0 ? $money($line['paid']) : '—' }}</td>
                                                <td data-label="{{ __('Balance') }}" class="t-num px-3 py-3 text-right font-medium text-ink">{{ $money($line['balance']) }}</td>
                                                <td data-label="{{ __('Status') }}" class="px-3 py-3">
                                                    <span @class(['t-overline px-2 py-0.5 whitespace-nowrap', $statusLabel[$line['status']][1]])>{{ $statusLabel[$line['status']][0] }}</span>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                    <tfoot>
                                        <tr class="border-t-2 border-ink font-medium text-ink">
                                            <th scope="row" colspan="2" class="px-3 py-3 text-left">{{ __('Total') }}</th>
                                            <td class="t-num px-3 py-3 text-right">{{ $money($sheet['totals']['gross']) }}</td>
                                            <td class="t-num px-3 py-3 text-right">{{ $sheet['totals']['concession'] > 0 ? '−'.$money($sheet['totals']['concession']) : '—' }}</td>
                                            <td class="t-num px-3 py-3 text-right">{{ $sheet['totals']['fine'] > 0 ? '+'.$money($sheet['totals']['fine']) : '—' }}</td>
                                            <td class="t-num px-3 py-3 text-right">{{ $sheet['totals']['relief'] > 0 ? '−'.$money($sheet['totals']['relief']) : '—' }}</td>
                                            <td class="t-num px-3 py-3 text-right">{{ $money($sheet['totals']['paid']) }}</td>
                                            <td class="t-num px-3 py-3 text-right text-lead">{{ $money($sheet['totals']['balance']) }}</td>
                                            <td></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        @endif
                    </x-fieldset>
                @endif

                {{-- ----------------------------------------------- past receipts --}}
                @if ($history->isNotEmpty())
                    <x-fieldset :title="__('Receipts')" :columns="1">
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[30rem] border-collapse text-body" data-stack data-pin="1">
                                <thead>
                                    <tr class="border-b border-line">
                                        <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Number') }}</th>
                                        <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Date') }}</th>
                                        <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Mode') }}</th>
                                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                                        <th class="t-overline px-3 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Print') }}</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($history as $receipt)
                                        <tr class="border-b border-line-soft" wire:key="rcpt-{{ $receipt->id }}">
                                            <td data-label="{{ __('Number') }}" class="t-num px-3 py-3 text-ink">
                                                {{ $receipt->receipt_no }}
                                                @if ($receipt->isCancelled())
                                                    <span class="t-overline ml-2 text-error">{{ __('Cancelled') }}</span>
                                                @endif
                                            </td>
                                            <td data-label="{{ __('Date') }}" class="t-num px-3 py-3 text-ink-soft">{{ $receipt->receipt_date->format('d M Y') }}</td>
                                            <td data-label="{{ __('Mode') }}" class="px-3 py-3 text-ink-soft">{{ $receipt->mode?->name }}</td>
                                            <td data-label="{{ __('Amount') }}" class="t-num px-3 py-3 text-right text-ink">{{ $money((float) $receipt->total_amount) }}</td>
                                            <td data-cell="actions" class="px-3 py-3 text-right">
                                                <x-button href="{{ route('fees.receipt', $receipt) }}" target="_blank" variant="ghost" size="sm">{{ __('Print') }}</x-button>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </x-fieldset>
                @endif
            </div>

            <x-slot:footer>
                @if ($panel === 'collect')
                    <x-button wire:click="collect" wire:loading.attr="disabled" wire:target="collect" dusk="collect">
                        <span wire:loading.remove wire:target="collect">{{ __('Collect & issue receipt') }}</span>
                        <span wire:loading wire:target="collect">{{ __('Collecting…') }}</span>
                    </x-button>
                @else
                    <x-button wire:click="collectFor({{ $student->id }})">{{ __('Collect fees') }}</x-button>
                @endif
                <x-button href="{{ route('fees.student', $student->id) }}" wire:navigate variant="ghost">{{ __('Full record') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
