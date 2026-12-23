{{--
 | Fees -> LWTC students (Left Without TC): students who took admission but
 | neither pay nor come. The school types what each owes, records money as it
 | comes (part payments, each with a receipt), and can make a student active
 | again. LwtcListQuery reads the list; LwtcService makes every change.
--}}
@php
    use App\Services\LwtcListQuery;
    use App\Support\Fees\Money;

    // Every time here is on the school's clock (IST, no UTC anywhere): the
    // stamps the app writes and a receipt's received_at as typed alike.
    $ist = fn ($at) => $at ? \Illuminate\Support\Carbon::parse($at)->timezone('Asia/Kolkata') : null;
    $wall = fn ($at) => $at ? \Illuminate\Support\Carbon::parse($at) : null;
    $isOpenTab = $state === LwtcListQuery::OPEN;
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('LWTC students')"
        :subtitle="__('Students who left without a TC: they took admission but do not pay or come. Type what each one owes, and record money when it comes.')"
    >
        <x-slot:actions>
            @if ($rows->total() > 0)
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export" dusk="lwtc-export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            @endif
            @can('students.view')
                <x-button variant="ghost" href="{{ route('students.index') }}" wire:navigate>{{ __('Go to Students') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    {{-- Open / made active again: the count is always beside the word. --}}
    <nav class="-mb-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="{{ __('Show') }}">
        @foreach ([LwtcListQuery::OPEN => __('LWTC now'), LwtcListQuery::REACTIVATED => __('Made active again')] as $value => $label)
            <button
                type="button"
                wire:click="$set('state', '{{ $value }}')"
                @class([
                    't-label shrink-0 border-b-[3px] px-4 py-3 text-sm transition-colors',
                    'border-b-copper text-ink' => $state === $value,
                    'border-b-transparent text-ink-muted hover:text-ink' => $state !== $value,
                ])
                @if ($state === $value) aria-current="page" @endif
                dusk="lwtc-tab-{{ $value }}"
            >
                {{ $label }} <span class="t-num text-ink-muted">{{ $counts[$value] ?? 0 }}</span>
            </button>
        @endforeach
    </nav>

    <x-card tone="raised" accent="copper" :lift="false" class="min-w-0">
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
            <div class="lg:max-w-xs lg:flex-1">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('Name or admission no.')" wire:model.live.debounce.300ms="search" />
            </div>

            <div class="grid grid-cols-2 gap-4 sm:gap-6 lg:w-auto">
                <x-form.select name="class" :label="__('Class')" :options="$classes" :placeholder="__('All classes')" class="lg:w-36" wire:model.live="class" />
                {{-- A section belongs to a class, so it waits for one. --}}
                <x-form.select name="section" :label="__('Section')" :options="$sections" keyed
                    :placeholder="$class ? __('All sections') : __('Pick a class first')" :disabled="! $class" class="lg:w-36" wire:model.live="section" />
            </div>

            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,class,section,state,sortOn">
                    {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $rows->total(), ['count' => $rows->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,class,section,state,sortOn">{{ __('Searching…') }}</p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
                <div class="w-28">
                    <x-rows-per-page :options="$pageSizes" />
                </div>
            </div>
        </div>

        @if ($rows->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" dusk="lwtc-empty">
                <p class="t-overline text-ink-muted">{{ __('No students here') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($this->hasFilters())
                        {{ __('No LWTC student matches this search. Press Clear to see all of them.') }}
                    @elseif ($isOpenTab)
                        {{ __('No student is marked LWTC. To mark one, go to Students, open the Actions of a student (or tick many) and press Mark as LWTC.') }}
                    @else
                        {{ __('No LWTC student has been made active again yet.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $rows->hasPages()])>
                <table class="w-full min-w-[56rem] border-collapse text-body" data-stack data-pin="1" dusk="lwtc-table">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <x-sort-header column="name" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="class" :label="__('Class')" :sort="$sort" :dir="$dir" class="px-2 py-3 text-ink-muted" />
                            <x-sort-header column="marked" :label="__('Marked on')" :sort="$sort" :dir="$dir" class="px-2 py-3 text-ink-muted" />
                            <x-sort-header column="due" :label="__('Due')" :sort="$sort" :dir="$dir" align="right" class="px-2 py-3 text-right text-ink-muted" />
                            <x-sort-header column="received" :label="__('Received')" :sort="$sort" :dir="$dir" align="right" class="px-2 py-3 text-right text-ink-muted" />
                            <x-sort-header column="balance" :label="__('Balance')" :sort="$sort" :dir="$dir" align="right" class="px-2 py-3 text-right text-ink-muted" />
                            <x-sort-header column="last" :label="__('Last received')" :sort="$sort" :dir="$dir" class="px-2 py-3 text-ink-muted" />
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $student = $row->student;
                                $enrollment = $student?->currentEnrollment;
                                $due = (float) $row->due_amount;
                                $received = (float) $row->received();
                                $balance = round($due - $received, 2);
                                $last = $wall($row->last_received_at);
                            @endphp
                            <tr wire:key="lwtc-{{ $row->id }}" class="u-row border-b border-line-soft last:border-0" dusk="lwtc-row-{{ $row->id }}">
                                <td class="px-4 py-3" data-cell="identity">
                                    <span class="font-medium text-ink">
                                        @if ($student)
                                            <x-student-link :student="$student" />
                                        @else
                                            —
                                        @endif
                                    </span>
                                    @if ($student)
                                        <x-rte-badge :student="$student" class="ml-1" />
                                    @endif
                                    {{-- The admission number under the name, as on RTE claims. --}}
                                    <span class="t-num block text-sm text-ink-muted">{{ __('Adm. no') }} {{ $student?->admission_no ?? '—' }}</span>
                                    {{-- Father's name and mobile, else the mother's - as on Collect fees (owner, 2026-11-23). --}}
                                    @php $parent = $student?->namedParent(); @endphp
                                    @if ($parent)
                                        <span class="block text-sm text-ink-muted" dusk="lwtc-parent-{{ $row->id }}">
                                            {{ $parent->relationshipLabel() }}: <span class="text-ink-soft">{{ $parent->name }}</span>@if (filled($parent->mobile)) · <span class="t-num">{{ $parent->mobile }}</span>@endif
                                        </span>
                                    @endif
                                    @if ($row->reactivated_at)
                                        <span class="block text-sm text-ink-muted">{{ __('Active again since :date', ['date' => $ist($row->reactivated_at)?->format('d/m/Y')]) }}</span>
                                    @endif
                                </td>
                                
                                <td class="px-2 py-3" data-label="{{ __('Class') }}">
                                    @if ($enrollment?->schoolClass)
                                        {{ $enrollment->schoolClass->name }}@if ($enrollment->section) &middot; {{ $enrollment->section->name }}@endif
                                    @else
                                        <span class="text-sm text-ink-muted">{{ __('Not in this session') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-2 py-3 text-sm whitespace-nowrap text-ink-soft" data-label="{{ __('Marked on') }}">{{ $row->marked_on?->format('d/m/Y') ?? '—' }}</td>
                                <td class="t-num px-2 py-3 text-right whitespace-nowrap" data-label="{{ __('Due') }}" dusk="lwtc-due-{{ $row->id }}">{{ $due > 0 ? Money::group($due) : '—' }}</td>
                                <td class="t-num px-2 py-3 text-right whitespace-nowrap" data-label="{{ __('Received') }}" dusk="lwtc-received-{{ $row->id }}">{{ $received > 0 ? Money::group($received) : '—' }}</td>
                                <td class="px-2 py-3 text-right whitespace-nowrap" data-label="{{ __('Balance') }}" dusk="lwtc-balance-{{ $row->id }}">
                                    <span class="t-num block font-medium text-ink">{{ Money::group($balance) }}</span>
                                    {{-- The word, not only a colour. --}}
                                    @if ($due > 0 && $balance <= 0)
                                        <span class="t-overline mt-1 inline-block bg-success-fill px-2 py-0.5 text-success">{{ __('Fully paid') }}</span>
                                    @elseif ($received > 0)
                                        <span class="t-overline mt-1 inline-block bg-warning-fill px-2 py-0.5 text-warning">{{ __('Part paid') }}</span>
                                    @elseif ($due <= 0)
                                        <span class="t-overline mt-1 inline-block bg-surface-sunk px-2 py-0.5 text-ink-muted">{{ __('No due typed') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-2 py-3 text-sm whitespace-nowrap text-ink-soft" data-label="{{ __('Last received') }}">
                                    @if ($last)
                                        {{ $last->format('d/m/Y') }}
                                        <span class="block text-ink-muted">{{ $last->format('h:i A') }}</span>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-4 py-3" data-cell="actions">
                                    <div class="flex items-center justify-end">
                                        <x-row-actions :menu="true" :actions="[
                                            $row->isOpen() ? ['label' => __('Receive money'), 'click' => 'openReceive('.$row->id.')', 'can' => 'fees.lwtc.collect', 'dusk' => 'lwtc-receive-'.$row->id] : null,
                                            ['label' => __('Receipts'), 'click' => 'openHistory('.$row->id.')', 'dusk' => 'lwtc-history-'.$row->id],
                                            $row->isOpen() ? ['label' => __('Change due'), 'click' => 'editDue('.$row->id.')', 'can' => 'students.lwtc', 'dusk' => 'lwtc-edit-due-'.$row->id] : null,
                                            $row->isOpen() ? ['label' => __('Make active again'), 'click' => 'askReactivate('.$row->id.')', 'can' => 'students.lwtc', 'dusk' => 'lwtc-reactivate-'.$row->id] : null,
                                        ]" />
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="hidden md:table-footer-group">
                        <tr class="border-t border-line bg-surface-sunk">
                            <td colspan="3" class="t-overline px-4 py-3 text-ink-muted">{{ __('Total (all pages)') }}</td>
                            <td class="t-num px-2 py-3 text-right font-medium whitespace-nowrap text-ink" dusk="lwtc-total-due">{{ Money::group($totals['due']) }}</td>
                            <td class="t-num px-2 py-3 text-right font-medium whitespace-nowrap text-ink" dusk="lwtc-total-received">{{ Money::group($totals['received']) }}</td>
                            <td class="t-num px-2 py-3 text-right font-medium whitespace-nowrap text-ink" dusk="lwtc-total-balance">{{ Money::group($totals['balance']) }}</td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            {{-- On a phone the rows are cards and the table footer is hidden. --}}
            <div class="mt-4 grid grid-cols-3 gap-3 border-t border-line-soft pt-4 md:hidden">
                <div><p class="t-overline text-ink-muted">{{ __('Due') }}</p><p class="t-num font-medium text-ink">{{ Money::group($totals['due']) }}</p></div>
                <div><p class="t-overline text-ink-muted">{{ __('Received') }}</p><p class="t-num font-medium text-ink">{{ Money::group($totals['received']) }}</p></div>
                <div><p class="t-overline text-ink-muted">{{ __('Balance') }}</p><p class="t-num font-medium text-ink">{{ Money::group($totals['balance']) }}</p></div>
            </div>

            @if ($rows->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $rows->onEachSide(0)->links() }}</div>
            @endif
        @endif
    </x-card>

    {{-- ------------------------------------------------------- change due --}}
    @if ($dueRow)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="lwtc-due-modal">
            <form wire:submit="saveDue" class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="dialog" aria-modal="true" aria-labelledby="lwtc-due-title" dusk="lwtc-due-form">
                <h2 id="lwtc-due-title" class="t-title text-xl">{{ __('Change due') }}</h2>
                <p class="mt-2 text-body leading-6 text-ink-soft">
                    {{ __('How much :name owes the school. Type it by hand. It does not change the normal fee dues.', ['name' => $dueRow->student?->fullName() ?? '']) }}
                </p>
                @if ((float) $dueRow->received() > 0)
                    <p class="mt-2 text-sm text-ink-muted">{{ __(':amount is already received, so the due cannot be less than that.', ['amount' => Money::rupees((float) $dueRow->received())]) }}</p>
                @endif
                <div class="mt-5">
                    <x-form.money name="dueAmount" :label="__('Due amount')" wire:model="dueAmount" required autofocus />
                </div>
                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button type="button" variant="ghost" wire:click="closeDue">{{ __('Cancel') }}</x-button>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="saveDue" dusk="lwtc-due-save">
                        <span wire:loading.remove wire:target="saveDue">{{ __('Save') }}</span>
                        <span wire:loading wire:target="saveDue">{{ __('Saving…') }}</span>
                    </x-button>
                </div>
            </form>
        </div>
    @endif

    {{-- ---------------------------------------------------------- receive --}}
    @if ($receiveRow && $canReceive)
        @php
            $rStudent = $receiveRow->student;
            $rBalance = (float) $receiveRow->balance();
            $needsReference = ! in_array($modeCode, ['CASH'], true);
        @endphp
        <x-drawer wire:key="lwtc-panel" close="closeReceive" :label="__('Receive money')">
            <x-slot:header>
                <div class="flex flex-col gap-1" dusk="lwtc-receive">
                    <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $rStudent?->admission_no }}</span>
                        @if ($receiveCompany)
                            <x-company-chip :name="$receiveCompany" class="ml-2" />
                        @endif
                    </p>
                    <h2 class="text-xl leading-7 font-medium text-ink">{{ __('Receive money from :name', ['name' => $rStudent?->fullName() ?? '']) }}</h2>
                    <p class="t-num text-sm text-ink-soft">
                        {{ __('Due :due · Received :received · Balance :balance', [
                            'due' => Money::rupees((float) $receiveRow->due_amount),
                            'received' => Money::rupees((float) $receiveRow->received()),
                            'balance' => Money::rupees($rBalance),
                        ]) }}
                    </p>
                </div>
            </x-slot:header>

            @if ($rBalance <= 0)
                <div class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink" role="status">
                    {{ (float) $receiveRow->due_amount <= 0
                        ? __('No due is typed for this student yet. Press Cancel, then Change due, and type how much they owe.')
                        : __('Nothing is left to pay. The whole due is received.') }}
                </div>
            @endif

            <form wire:submit="saveReceive" id="lwtc-receive-form" class="grid max-w-3xl grid-cols-1 gap-6 sm:grid-cols-2">
                <x-form.money name="amount" :label="__('Amount received')" wire:model="amount" required autofocus
                    :helper="$rBalance > 0 ? __('Up to :amount. Part payment is fine.', ['amount' => Money::rupees($rBalance)]) : null" />
                <x-form.select name="modeCode" :label="__('Paid by')" :options="$modes" :keyed="true" wire:model.live="modeCode" required />
                <x-form.date name="receivedOn" :label="__('Date received')" :value="$receivedOn" wire:model="receivedOn" range="past" required />
                <x-form.field type="time" name="receivedTime" :label="__('Time received')" :value="$receivedTime" wire:model="receivedTime" required />

                @if ($modeCode !== 'CASH')
                    {{-- Which of the school's accounts it goes into (Accounts -> Bank Accounts). --}}
                    @if ($bankAccounts !== [])
                        <x-form.select
                            name="depositLedgerId"
                            :label="__('Paid into')"
                            :options="$bankAccounts"
                            :keyed="true"
                            :placeholder="__('Select bank account')"
                            :helper="__('The school bank account this money goes into.')"
                            wire:model="depositLedgerId"
                        />
                    @else
                        <div class="flex flex-col gap-2">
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

                @if ($needsReference)
                    <x-form.field name="reference" :label="__('Reference number')" :helper="__('Cheque, DD, UPI or transaction number.')" wire:model="reference" maxlength="100" />
                @endif

                <div class="sm:col-span-2">
                    <x-form.field name="note" :label="__('Note')" :helper="__('Optional. Printed on the receipt.')" wire:model="note" maxlength="500" />
                </div>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="lwtc-receive-form" wire:loading.attr="disabled" wire:target="saveReceive" dusk="lwtc-receive-save">
                    <span wire:loading.remove wire:target="saveReceive">{{ __('Save receipt') }}</span>
                    <span wire:loading wire:target="saveReceive">{{ __('Saving…') }}</span>
                </x-button>
                <x-button wire:click="closeReceive" variant="ghost">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ---------------------------------------------------------- receipts --}}
    @if ($historyRow)
        @php $hStudent = $historyRow->student; @endphp
        <x-drawer wire:key="lwtc-panel" close="closeHistory" :label="__('Receipts')">
            <x-slot:header>
                <div class="flex flex-col gap-1" dusk="lwtc-history">
                    <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $hStudent?->admission_no }}</span></p>
                    <h2 class="text-xl leading-7 font-medium text-ink">{{ __('Receipts of :name', ['name' => $hStudent?->fullName() ?? '']) }}</h2>
                    <p class="t-num text-sm text-ink-soft">
                        {{ __('Due :due · Received :received · Balance :balance', [
                            'due' => Money::rupees((float) $historyRow->due_amount),
                            'received' => Money::rupees((float) $historyRow->received()),
                            'balance' => Money::rupees((float) $historyRow->balance()),
                        ]) }}
                    </p>
                </div>
            </x-slot:header>

            @if ($historyRow->receipts->isEmpty())
                <p class="text-body text-ink-muted" dusk="lwtc-history-empty">{{ __('No money is received from this student yet.') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[56rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Receipt no') }}</th>
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Received on') }}</th>
                                <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Paid by') }}</th>
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Received by') }}</th>
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Cancelled') }}</th>
                                <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($historyRow->receipts as $receipt)
                                @php $at = $wall($receipt->received_at); @endphp
                                <tr @class(['border-b border-line-soft', 'text-ink-muted' => $receipt->isCancelled()]) wire:key="lwtc-rcp-{{ $receipt->id }}" dusk="lwtc-receipt-{{ $receipt->id }}">
                                    <td class="t-num px-3 py-3 font-medium whitespace-nowrap" data-cell="identity">
                                        {{ $receipt->receipt_no }}
                                        @if ($receipt->isCancelled())
                                            <span class="t-overline ml-1 inline-block bg-error-fill px-2 py-0.5 text-error">{{ __('Cancelled') }}</span>
                                        @endif
                                    </td>
                                    <td class="t-num px-3 py-3 whitespace-nowrap" data-label="{{ __('Received on') }}">{{ $at?->format('d/m/Y h:i A') }}</td>
                                    <td @class(['t-num px-3 py-3 text-right whitespace-nowrap', 'line-through' => $receipt->isCancelled()]) data-label="{{ __('Amount') }}">{{ Money::group((float) $receipt->amount) }}</td>
                                    <td class="px-3 py-3 text-sm" data-label="{{ __('Paid by') }}">
                                        {{ $modes[$receipt->mode_code] ?? $receipt->mode_code }}
                                        @if ($receipt->reference)
                                            <span class="t-num block text-ink-muted">{{ $receipt->reference }}</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 text-sm" data-label="{{ __('Received by') }}">{{ $receipt->receivedBy?->name ?? '—' }}</td>
                                    <td class="px-3 py-3 text-sm" data-label="{{ __('Cancelled') }}">
                                        @if ($receipt->isCancelled())
                                            <span class="block">{{ $receipt->cancelledBy?->name ?? '—' }}</span>
                                            <span class="t-num block">{{ $ist($receipt->cancelled_at)?->format('d/m/Y h:i A') }}</span>
                                            <span class="block text-ink-soft">{{ $receipt->cancel_reason }}</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="px-3 py-3" data-cell="actions">
                                        <div class="flex flex-wrap items-center justify-end gap-2">
                                            <x-button size="sm" variant="ghost" href="{{ route('fees.lwtc.receipt', $receipt) }}" target="_blank" dusk="lwtc-print-{{ $receipt->id }}">{{ __('Print') }}</x-button>
                                            @if ($canCancel && ! $receipt->isCancelled())
                                                <x-button size="sm" variant="ghost-danger" wire:click="askCancel({{ $receipt->id }})" class="ml-2" dusk="lwtc-cancel-{{ $receipt->id }}">{{ __('Cancel receipt') }}</x-button>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <x-slot:footer>
                @if ($canReceive && $historyRow->isOpen())
                    <x-button wire:click="openReceive({{ $historyRow->id }})" dusk="lwtc-history-receive">{{ __('Receive money') }}</x-button>
                @endif
                <x-button wire:click="closeHistory" variant="ghost">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ------------------------------------------------- cancel a receipt --}}
    @if ($cancelRow)
        <div class="fixed inset-0 z-[60] flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="lwtc-cancel-modal">
            <form wire:submit="confirmCancel" class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="lwtc-cancel-title" dusk="lwtc-cancel-form">
                <h2 id="lwtc-cancel-title" class="t-title text-xl">{{ __('Cancel receipt :no?', ['no' => $cancelRow->receipt_no]) }}</h2>
                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ __('This will cancel a receipt of :amount. The money comes off Received, and its entry in Accounts is reversed. The receipt keeps its number and shows as cancelled.', ['amount' => Money::rupees((float) $cancelRow->amount)]) }}
                </p>
                <div class="mt-5">
                    <x-form.field name="cancelReason" :label="__('Why is it cancelled?')" wire:model="cancelReason" maxlength="300" required autofocus />
                </div>
                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button type="button" variant="ghost" wire:click="closeCancel">{{ __('Cancel') }}</x-button>
                    <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="confirmCancel" dusk="lwtc-cancel-confirm">{{ __('Cancel this receipt') }}</x-button>
                </div>
            </form>
        </div>
    @endif

    {{-- ------------------------------------------------ make active again --}}
    @if ($reactivateRow)
        <x-confirm
            :title="__('Make :name active again?', ['name' => $reactivateRow->student?->fullName() ?? ''])"
            :body="__('The student goes back on the Students list and on registers, with the status they had before. The due and the receipts stay here, under Made active again.')"
            :confirm="__('Make active again')"
            action="confirmReactivate"
            cancel="closeReactivate"
            variant="primary"
        />
    @endif
</div>
