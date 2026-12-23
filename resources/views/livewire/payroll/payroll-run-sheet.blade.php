{{--
 | Payroll -> one month's salary sheet (M16-04, M16-06; payroll design §3,
 | §5, §7). Totals, what needs attention, the staff rows (a row opens to its
 | components and, on a draft, the amounts typed on the sheet), and the
 | sheet's steps: build again, approve, pay, reverse. Phase 2A: hours for
 | staff paid by the hour, hold / part payment on a row, and paying what was
 | held after the sheet (its own side panel).
--}}
@php
    use App\Models\Payroll\PayrollRun;
    use App\Support\Fees\Money;

    $rupees = fn ($v) => Money::rupees((float) $v);
    $days = fn ($v) => rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.');

    $badge = [
        PayrollRun::STATUS_DRAFT => 'bg-warning-fill text-warning',
        PayrollRun::STATUS_APPROVED => 'bg-surface-tint text-copper-text',
        PayrollRun::STATUS_PAID => 'bg-success-fill text-success',
        PayrollRun::STATUS_REVERSED => 'bg-surface-sunk text-ink-muted',
    ];
    $statusLabel = [
        PayrollRun::STATUS_DRAFT => __('Draft'),
        PayrollRun::STATUS_APPROVED => __('Approved'),
        PayrollRun::STATUS_PAID => __('Paid'),
        PayrollRun::STATUS_REVERSED => __('Reversed'),
    ];

    $draft = $run->isDraft();
    $canReverse = $can['approve'] && in_array($run->status, [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID], true);
    $nonTeachingGross = bcsub((string) $run->total_gross, $teachingGross, 2);
    $employer = bcadd((string) $run->total_employer_pf, (string) $run->total_employer_esi, 2);
    $pendingDays = $warnings ? (float) $warnings['pending_days'] : 0;
    $advanceChanged = $warnings['advance_changed'] ?? [];
    $paidNow = bcsub((string) $run->total_net, $heldTotal, 2);
    $holdable = in_array($run->status, [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_APPROVED], true);
@endphp

<div class="flex flex-col gap-10">
    <x-page-header :title="__('Salary sheet · :month', ['month' => $run->label()])">
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if ($draft && $can['prepare'])
                <x-button
                    variant="ghost"
                    data-guide="sheet-rebuild"
                    wire:click="rebuild"
                    wire:loading.attr="disabled"
                    wire:target="rebuild"
                    wire:confirm="{{ __('Build the :month sheet again? Every line is worked out afresh from today’s salary structures and deduction decisions. Amounts typed on it (TDS, bonus) are kept.', ['month' => $run->label()]) }}"
                    data-confirm-label="{{ __('Build again') }}"
                >
                    <span wire:loading.remove wire:target="rebuild">{{ __('Build again') }}</span>
                    <span wire:loading wire:target="rebuild">{{ __('Working it out…') }}</span>
                </x-button>
            @endif
            @if ($draft && $can['approve'] && $staffCount > 0)
                <x-button wire:click="askApprove" data-guide="sheet-approve">{{ __('Approve') }}</x-button>
            @endif
            @if ($run->status === PayrollRun::STATUS_APPROVED && $can['pay'])
                <x-button wire:click="startPay" wire:loading.attr="disabled" wire:target="startPay" data-guide="sheet-pay">{{ __('Pay salary') }}</x-button>
            @endif
            @if ($staffCount > 0)
                <x-button variant="ghost" :href="route('payroll.payslips', $run)" target="_blank" data-guide="sheet-payslips">{{ __('Payslips') }}</x-button>
            @endif
            @if ($staffCount > 0 && $can['pay'] && in_array($run->status, [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID], true))
                {{-- The generic NEFT layout (Excel): one row per person paid with the sheet. --}}
                <x-button variant="ghost" :href="route('payroll.bank-file', ['run' => $run, 'format' => 'xlsx'])" dusk="bank-file">{{ __('Bank file') }}</x-button>
            @endif
            @if ($canReverse)
                <x-button variant="ghost-danger" wire:click="askReverse" data-guide="sheet-reverse">{{ __('Reverse') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="payroll-run-sheet" :steps="$guide" />

    {{-- Where the sheet stands --}}
    <div class="flex flex-col gap-3 border-b border-line pb-6 sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-8" data-guide="sheet-status">
        <span class="t-overline w-fit px-2 py-1 {{ $badge[$run->status] ?? '' }}">{{ $statusLabel[$run->status] ?? $run->status }}</span>
        <p class="text-body text-ink-soft">
            {{ __(':from to :to', ['from' => $run->period_start->format('d/m/Y'), 'to' => $run->period_end->format('d/m/Y')]) }}
            @if ($run->approved_at)
                · {{ __('Approved :date by :name', ['date' => $run->approved_at->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y'), 'name' => $run->approver?->name ?? '—']) }}
            @endif
            @if ($run->paid_on)
                · {{ __('Paid :date from :ledger', ['date' => $run->paid_on->format('d/m/Y'), 'ledger' => $paidThrough ?? '—']) }}
            @endif
            @if ($run->reversed_at)
                · {{ __('Reversed :date: :reason', ['date' => $run->reversed_at->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y'), 'reason' => $run->reversal_reason]) }}
            @endif
        </p>
        @if ($run->voucher_id !== null && $can['accounts'])
            <a href="{{ route('accounts.voucher.print', $run->voucher_id) }}" target="_blank" class="t-label text-copper-text underline underline-offset-4">{{ __('Accounts voucher') }}</a>
        @elseif ($run->status === PayrollRun::STATUS_PAID && $run->voucher_id === null)
            <span class="t-overline text-error">{{ __('Not in accounts yet') }}</span>
        @endif
    </div>

    {{-- Totals --}}
    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 2xl:grid-cols-4" data-guide="sheet-totals">
        <x-stat accent="amber" :label="__('Gross pay')" :value="$rupees($run->total_gross)" :meta="__('Teaching :t · non-teaching :n', ['t' => $rupees($teachingGross), 'n' => $rupees($nonTeachingGross)])" :index="0" :note="__('Salary earned by everyone on this sheet, before cuts.')" />
        <x-stat accent="copper" :label="__('Deductions')" :value="$rupees($run->total_deductions)" :meta="__('PF, ESI, PT, TDS and the rest')" :index="1" :note="__('Amount cut from salaries on this sheet.')" />
        <x-stat accent="stone" :label="__('Net pay')" :value="$rupees($run->total_net)" :meta="trans_choice(':count staff member|:count staff members', $staffCount, ['count' => $staffCount])" :index="2" :note="__('Money paid to staff: gross minus deductions.')" />
        <x-stat accent="ink" :label="__('School’s share')" :value="$rupees($employer)" :meta="__('Employer PF :pf · ESI :esi', ['pf' => $rupees($run->total_employer_pf), 'esi' => $rupees($run->total_employer_esi)])" :index="3" :note="__('PF and ESI the school pays on top of salary.')" />
    </div>

    {{-- What needs attention before approving --}}
    @if ($warnings && ($pendingDays > 0 || $warnings['stale'] !== [] || $warnings['salary_changed'] !== [] || $advanceChanged !== [] || $warnings['without_structure'] !== []))
        <ul class="flex flex-col gap-3" aria-label="{{ __('Before approving') }}" data-guide="sheet-attention">
            @if ($pendingDays > 0)
                <li class="flex flex-col gap-2 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-body text-ink">
                        <span class="t-overline mr-2 text-warning">{{ __('Awaiting approval') }}</span>
                        {{ __(':days day(s) await the principal’s decision. They are not cut, and the sheet cannot be approved until they are decided.', ['days' => $days($pendingDays)]) }}
                    </p>
                    @if ($can['decide'])
                        <x-button size="sm" variant="ghost" class="shrink-0 whitespace-nowrap" :href="route('payroll.deductions')" wire:navigate>{{ __('Decide them') }}</x-button>
                    @endif
                </li>
            @endif
            @if ($warnings['stale'] !== [])
                <li class="flex flex-col gap-2 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-body text-ink">
                        <span class="t-overline mr-2 text-warning">{{ __('Out of date') }}</span>
                        {{ __('Deductions were decided after this sheet was built for :names. Build it again to bring them in.', ['names' => implode(', ', array_slice($warnings['stale'], 0, 4)).(count($warnings['stale']) > 4 ? '…' : '')]) }}
                    </p>
                </li>
            @endif
            @if ($warnings['salary_changed'] !== [])
                <li class="flex flex-col gap-2 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3">
                    <p class="text-body text-ink">
                        <span class="t-overline mr-2 text-warning">{{ __('Salary changed') }}</span>
                        {{ __('The salary of :names changed after this sheet was built. Build it again to bring the change in.', ['names' => implode(', ', array_slice($warnings['salary_changed'], 0, 4)).(count($warnings['salary_changed']) > 4 ? '…' : '')]) }}
                    </p>
                </li>
            @endif
            @if ($advanceChanged !== [])
                <li class="flex flex-col gap-2 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3">
                    <p class="text-body text-ink">
                        <span class="t-overline mr-2 text-warning">{{ __('Advance changed') }}</span>
                        {{ __('An advance of :names was given, skipped, changed or closed after this sheet was built. Build it again to cut the right instalment.', ['names' => implode(', ', array_slice($advanceChanged, 0, 4)).(count($advanceChanged) > 4 ? '…' : '')]) }}
                    </p>
                </li>
            @endif
            @if ($warnings['without_structure'] !== [])
                <li class="flex flex-col gap-1 border-l-[3px] border-l-line-strong bg-surface-alt px-4 py-3">
                    <p class="text-body text-ink">
                        <span class="t-overline mr-2 text-ink-muted">{{ __('No salary set') }}</span>
                        {{ __('Not on this sheet, for want of a salary structure: :names.', ['names' => implode(', ', array_slice($warnings['without_structure'], 0, 6)).(count($warnings['without_structure']) > 6 ? '…' : '')]) }}
                    </p>
                </li>
            @endif
        </ul>
    @endif

    {{-- The staff --}}
    <x-card :title="__('Staff')" tone="raised" accent="copper" :lift="false">
        <div class="mb-5 w-full border-b border-line-soft pb-5 lg:max-w-sm" data-guide="sheet-search">
            <x-form.field name="search" :label="__('Search')" :placeholder="__('Name or employee code')" wire:model.live.debounce.350ms="search" />
        </div>

        <div wire:loading.class="opacity-60" wire:target="search,gotoPage,nextPage,previousPage,rebuild">
            @if ($lines->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    @if (trim($search) !== '')
                        <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                        <p class="text-body text-ink-soft">{{ __('Nobody on this sheet matches “:q”.', ['q' => trim($search)]) }}</p>
                        <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
                    @else
                        <p class="t-overline text-ink-muted">{{ __('Nobody on this sheet') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No staff member on the roll this month has a salary structure. Set salaries under Payroll → Salary setup, then build the sheet again.') }}</p>
                    @endif
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Staff') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Paid days') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Cut') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Gross') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Deductions') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Net pay') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $line)
                                @php $isOpen = $open !== null && $open->id === $line->id; @endphp
                                <tr wire:key="line-{{ $line->id }}" @class(['u-row border-b border-line-soft', 'bg-surface-tint' => $isOpen])>
                                    <td class="min-w-44 px-6 py-4 align-top" data-cell="identity">
                                        <span class="font-medium text-ink">{{ $line->staff_name }}</span>
                                        @if ($line->designation)
                                            <span class="block text-sm text-ink-soft">{{ $line->designation }}</span>
                                        @endif
                                        <span class="t-overline block text-ink-muted">
                                            {{ collect([$line->employee_code, $line->is_teaching ? __('Teaching') : __('Non-teaching')])->filter()->implode(' · ') }}
                                        </span>
                                        @if ($line->payslip_no)
                                            <span class="t-num block text-sm text-ink-soft">{{ $line->payslip_no }}</span>
                                        @endif
                                    </td>
                                    <td class="t-num px-4 py-4 text-right align-top whitespace-nowrap text-ink" data-label="{{ __('Paid days') }}">
                                        {{ $days($line->payable_days) }} / {{ $days($line->days_in_month) }}
                                        @if ($line->hours !== null)
                                            <span class="t-overline block text-copper-text">{{ __(':n hours', ['n' => $days($line->hours)]) }}</span>
                                        @endif
                                        @if (bccomp((string) $line->eligible_days, (string) $line->days_in_month, 1) < 0)
                                            <span class="t-overline block text-ink-muted">{{ __('On the roll :n', ['n' => $days($line->eligible_days)]) }}</span>
                                        @endif
                                    </td>
                                    <td class="t-num px-4 py-4 text-right align-top" data-label="{{ __('Cut') }}">
                                        <span class="{{ (float) $line->lop_days > 0 ? 'text-ink' : 'text-ink-muted' }}">{{ (float) $line->lop_days > 0 ? __(':n day(s)', ['n' => $days($line->lop_days)]) : '—' }}</span>
                                        @if ((float) $line->pending_days > 0)
                                            <span class="t-overline block text-warning">{{ __(':n awaiting', ['n' => $days($line->pending_days)]) }}</span>
                                        @endif
                                    </td>
                                    <td class="t-num px-4 py-4 text-right align-top text-ink" data-label="{{ __('Gross') }}">{{ $rupees($line->gross_earned) }}</td>
                                    <td class="t-num px-4 py-4 text-right align-top text-ink-soft" data-label="{{ __('Deductions') }}">{{ $rupees($line->total_deductions) }}</td>
                                    <td @class(['t-num px-4 py-4 text-right align-top font-medium', 'text-ink' => (float) $line->net >= 0, 'text-error' => (float) $line->net < 0]) data-label="{{ __('Net pay') }}">
                                        {{ $rupees($line->net) }}
                                        @if ($line->held)
                                            @if ($line->released_at !== null)
                                                <span class="t-overline block text-success">{{ __('Held · paid :date', ['date' => $line->release_paid_on?->format('d/m/Y')]) }}</span>
                                            @elseif ($line->pay_now !== null)
                                                <span class="t-overline block text-warning">{{ __('Part · :part now', ['part' => $rupees($line->pay_now)]) }}</span>
                                            @else
                                                <span class="t-overline block text-warning">{{ __('Held') }}</span>
                                            @endif
                                            @if ($run->status === PayrollRun::STATUS_PAID && $line->released_at === null && $can['pay'])
                                                <button type="button" class="t-label mt-1 text-copper-text underline underline-offset-4" wire:click="startRelease({{ $line->id }})">{{ __('Pay rest') }}</button>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="py-4 pr-6 pl-2 text-right align-top whitespace-nowrap" data-cell="actions">
                                        <div class="flex justify-end gap-2">
                                            <x-button size="sm" variant="ghost" wire:click="toggle({{ $line->id }})" :active="$isOpen" aria-expanded="{{ $isOpen ? 'true' : 'false' }}" :data-guide="$loop->first ? 'sheet-details' : null">
                                                {{ $isOpen ? __('Hide') : __('Details') }}
                                            </x-button>
                                            <x-button size="sm" variant="ghost" :href="route('payroll.payslip', $line)" target="_blank">{{ __('Payslip') }}</x-button>
                                        </div>
                                    </td>
                                </tr>

                                @if ($isOpen)
                                    <tr wire:key="line-{{ $line->id }}-detail" class="border-b border-line-soft bg-surface-alt">
                                        {{-- data-cell="identity": on a phone the stacked-table rule shows it as one full-width block, unlabelled. --}}
                                        <td colspan="7" class="px-6 py-6" data-cell="identity">
                                            <div class="grid grid-cols-1 gap-8 lg:grid-cols-2">
                                                @foreach (['earning' => __('Earnings'), 'deduction' => __('Deductions')] as $kind => $kindLabel)
                                                    <div class="flex flex-col gap-3">
                                                        <p class="t-overline text-ink-muted">{{ $kindLabel }}</p>
                                                        <dl class="flex flex-col">
                                                            @forelse ($open->components->where('kind', $kind)->sortBy('sort_order') as $c)
                                                                <div class="flex items-baseline justify-between gap-4 border-b border-line-soft py-2">
                                                                    <dt class="text-body text-ink-soft">
                                                                        {{ $c->name }}
                                                                        @if ($c->system_code === 'ADVANCE')<span class="t-overline ml-1 text-copper-text">{{ __('Advance instalment') }}</span>@elseif ($c->is_manual)<span class="t-overline ml-1 text-copper-text">{{ __('Typed') }}</span>@endif
                                                                    </dt>
                                                                    <dd class="t-num text-body text-ink">
                                                                        {{ $rupees($c->amount) }}
                                                                        @if (bccomp((string) $c->full_amount, (string) $c->amount, 2) !== 0)
                                                                            <span class="block text-right text-sm text-ink-muted">{{ __('of :full', ['full' => $rupees($c->full_amount)]) }}</span>
                                                                        @endif
                                                                    </dd>
                                                                </div>
                                                            @empty
                                                                <p class="py-2 text-body text-ink-muted">{{ __('None') }}</p>
                                                            @endforelse
                                                        </dl>
                                                    </div>
                                                @endforeach
                                            </div>

                                            @if ((float) $open->employer_pf > 0 || (float) $open->employer_esi > 0)
                                                <p class="mt-4 text-sm text-ink-muted">{{ __('School’s share, not deducted:') }} {{ collect([(float) $open->employer_pf > 0 ? __('employer PF :amount', ['amount' => $rupees($open->employer_pf)]) : null, (float) $open->employer_esi > 0 ? __('employer ESI :amount', ['amount' => $rupees($open->employer_esi)]) : null])->filter()->implode(' · ') }}</p>
                                            @endif

                                            @if ($draft && $can['prepare'] && $open->hours !== null)
                                                <form wire:submit="saveHours" class="mt-8 flex flex-col gap-5 border-t border-line pt-6">
                                                    <div>
                                                        <p class="t-overline text-ink-muted">{{ __('Paid by the hour') }}</p>
                                                        <p class="mt-1 text-sm text-ink-soft">{{ __('Basic is the hourly rate times the hours worked this month. Days are not cut.') }}</p>
                                                    </div>
                                                    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3">
                                                        <x-form.field name="hours" type="text" inputmode="decimal" :label="__('Hours worked')" wire:model="hours" wire:key="hours-{{ $line->id }}" />
                                                    </div>
                                                    <div class="flex flex-wrap gap-3">
                                                        <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="saveHours">
                                                            <span wire:loading.remove wire:target="saveHours">{{ __('Save hours') }}</span>
                                                            <span wire:loading wire:target="saveHours">{{ __('Saving…') }}</span>
                                                        </x-button>
                                                    </div>
                                                </form>
                                            @endif

                                            @if ($open->held)
                                                <div class="mt-8 flex flex-col gap-3 border-t border-line pt-6">
                                                    <p class="t-overline text-ink-muted">{{ $open->pay_now !== null ? __('Part payment') : __('Salary held') }}</p>
                                                    <p class="text-body text-ink">
                                                        @if ($open->pay_now !== null)
                                                            {{ __(':part is paid with the sheet; :rest is held.', ['part' => $rupees($open->pay_now), 'rest' => $rupees(bcsub((string) $open->net, (string) $open->pay_now, 2))]) }}
                                                        @else
                                                            {{ __('The whole net pay of :net is held.', ['net' => $rupees($open->net)]) }}
                                                        @endif
                                                        {{ __('Reason: :reason', ['reason' => $open->hold_reason]) }}
                                                    </p>
                                                    @if ($open->released_at !== null)
                                                        <p class="text-body text-success">{{ __('The held amount was paid on :date.', ['date' => $open->release_paid_on?->format('d/m/Y')]) }}</p>
                                                    @elseif ($holdable && $can['pay'])
                                                        <div>
                                                            <x-button size="sm" variant="ghost" wire:click="unholdLine" wire:loading.attr="disabled" wire:target="unholdLine">{{ __('Remove hold') }}</x-button>
                                                        </div>
                                                    @elseif ($run->status === PayrollRun::STATUS_PAID && $can['pay'])
                                                        <div>
                                                            <x-button size="sm" wire:click="startRelease({{ $open->id }})">{{ __('Pay the held :amount', ['amount' => $rupees($open->owed())]) }}</x-button>
                                                        </div>
                                                    @endif
                                                </div>
                                            @elseif ($holdable && $can['pay'] && (float) $open->net > 0)
                                                <form wire:submit="holdLine" class="mt-8 flex flex-col gap-5 border-t border-line pt-6">
                                                    <div>
                                                        <p class="t-overline text-ink-muted">{{ __('Hold or pay in part') }}</p>
                                                        <p class="mt-1 text-sm text-ink-soft">{{ __('What is held stays in salary payable and is paid from here after the sheet is paid. Leave “Paid now” empty to hold it all.') }}</p>
                                                    </div>
                                                    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3">
                                                        <x-form.field name="hold.reason" :label="__('Reason')" :placeholder="__('Documents pending')" wire:model="hold.reason" wire:key="hold-reason-{{ $line->id }}" required />
                                                        <x-form.money name="hold.pay_now" :label="__('Paid now (optional)')" wire:model="hold.pay_now" wire:key="hold-now-{{ $line->id }}" />
                                                    </div>
                                                    <div class="flex flex-wrap gap-3">
                                                        <x-button type="submit" size="sm" variant="ghost" wire:loading.attr="disabled" wire:target="holdLine">{{ __('Hold salary') }}</x-button>
                                                    </div>
                                                </form>
                                            @endif

                                            @if ($draft && $can['prepare'] && $typable->isNotEmpty())
                                                <form wire:submit="saveAmounts" class="mt-8 flex flex-col gap-5 border-t border-line pt-6">
                                                    <div>
                                                        <p class="t-overline text-ink-muted">{{ __('Typed on the sheet') }}</p>
                                                        <p class="mt-1 text-sm text-ink-soft">{{ __('TDS, a bonus, an arrear: this month only. Zero removes one the salary structure does not carry.') }}</p>
                                                    </div>
                                                    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3">
                                                        @foreach ($typable as $piece)
                                                            <x-form.money
                                                                name="amounts.{{ $piece->id }}"
                                                                :label="$piece->name.' ('.($piece->isEarning() ? __('earning') : __('deduction')).')'"
                                                                wire:model="amounts.{{ $piece->id }}"
                                                                wire:key="amount-{{ $line->id }}-{{ $piece->id }}"
                                                            />
                                                        @endforeach
                                                    </div>
                                                    <div class="flex flex-wrap gap-3">
                                                        <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="saveAmounts">
                                                            <span wire:loading.remove wire:target="saveAmounts">{{ __('Save amounts') }}</span>
                                                            <span wire:loading wire:target="saveAmounts">{{ __('Saving…') }}</span>
                                                        </x-button>
                                                    </div>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($lines->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $lines->links() }}</div>
                @endif
            @endif
        </div>
    </x-card>

    <div>
        <x-button variant="ghost" size="sm" :href="route('payroll.index')" wire:navigate>{{ __('All salary sheets') }}</x-button>
    </div>

    {{-- Approve --}}
    @if ($approving)
        <x-confirm
            :title="__('Approve the :month sheet?', ['month' => $run->label()])"
            :body="__('This will lock the sheet for :count staff, net pay :net, and give each a payslip number. Nothing on it can change afterwards; a mistake means reversing it.', ['count' => $staffCount, 'net' => $rupees($run->total_net)])"
            :confirm="__('Approve')"
            variant="primary"
            action="approve"
            cancel="cancelApprove"
        />
    @endif

    {{-- Reverse --}}
    @if ($reversing)
        <x-confirm
            :title="__('Reverse the :month sheet?', ['month' => $run->label()])"
            :body="$run->status === PayrollRun::STATUS_PAID
                ? __('This will reverse a paid salary of :net: the salary voucher is cancelled in accounts and the payslips stop counting. The money already paid is not taken back by this; the month can then be built again.', ['net' => $rupees($run->total_net)])
                : __('This will reverse the approved sheet (net :net) and void its payslip numbers. The month can then be built again.', ['net' => $rupees($run->total_net)])"
            :confirm="__('Reverse sheet')"
            action="reverse"
            cancel="keepRun"
        >
            <div class="mt-4">
                <x-form.field name="reason" :label="__('Reason')" wire:model="reason" required />
            </div>
        </x-confirm>
    @endif

    {{-- Pay --}}
    @if ($paying)
        <x-drawer wire:key="payroll-pay-drawer" close="closePay" :label="__('Pay salary')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Pay salary') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __(':month · :net', ['month' => $run->label(), 'net' => $rupees($paidNow)]) }}</h2>
            </x-slot:header>

            <form wire:submit="pay" id="payroll-pay-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('Payment')" :columns="1">
                    @if ($companyOptions !== [])
                        {{-- Split between accounts companies: each pays its part from its own cash or bank. --}}
                        @foreach ($companyOptions as $co)
                            <x-form.select wire:key="pay-co-{{ $co['company_id'] }}" name="companyLedgers.{{ $co['company_id'] }}" :label="__(':school · paid from', ['school' => $co['name']])" :options="$co['ledgers']" :keyed="true" :helper="__(':amount goes out of this school’s bank account or cash.', ['amount' => $rupees($co['amount'])])" wire:model="companyLedgers.{{ $co['company_id'] }}" required />
                        @endforeach
                    @else
                        <x-form.select name="payment.ledger_id" :label="__('Paid from')" :options="$ledgers" :keyed="true" :helper="__('The bank account or cash the salaries went out of.')" wire:model="payment.ledger_id" required />
                    @endif
                    <x-form.date name="payment.paid_on" range="past" :value="$payment['paid_on'] ?? null" :label="__('Date paid')" wire:model="payment.paid_on" required />
                </x-fieldset>

                <div class="flex flex-col gap-2 border border-line bg-surface-alt px-5 py-4">
                    <p class="t-overline text-ink-muted">{{ __('What this records') }}</p>
                    <p class="text-body text-ink-soft">{{ __('Net pay of :net to :count staff, and one voucher in accounts: salary :gross and the school’s PF and ESI :employer as expense; PF, ESI, PT and TDS held as payable until they are deposited.', ['net' => $rupees($paidNow), 'count' => $staffCount, 'gross' => $rupees($run->total_gross), 'employer' => $rupees($employer)]) }}</p>
                    @if ($companyOptions !== [])
                        <p class="text-body text-ink">{{ __('The salaries are split between schools, so each school gets its own voucher in its own accounts.') }}</p>
                    @endif
                    @if ($heldCount > 0)
                        <p class="text-body text-ink">{{ trans_choice(':amount of :count held salary stays in salary payable, to be paid from this sheet later.|:amount of :count held salaries stays in salary payable, to be paid from this sheet later.', $heldCount, ['amount' => $rupees($heldTotal), 'count' => $heldCount]) }}</p>
                    @endif
                </div>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="payroll-pay-form" wire:loading.attr="disabled" wire:target="pay">
                    <span wire:loading.remove wire:target="pay">{{ __('Record payment of :net', ['net' => $rupees($paidNow)]) }}</span>
                    <span wire:loading wire:target="pay">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closePay">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- Pay what was held --}}
    @if ($releasing !== null)
        <x-drawer wire:key="payroll-release-drawer" close="closeRelease" :label="__('Pay held salary')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Pay held salary') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __(':name · :amount', ['name' => $releasing->staff_name, 'amount' => $rupees($releasing->owed())]) }}</h2>
            </x-slot:header>

            <form wire:submit="releaseLine" id="payroll-release-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('Payment')" :columns="1">
                    @if ($companyOptions !== [])
                        @foreach ($companyOptions as $co)
                            <x-form.select wire:key="release-co-{{ $co['company_id'] }}" name="companyLedgers.{{ $co['company_id'] }}" :label="__(':school · paid from', ['school' => $co['name']])" :options="$co['ledgers']" :keyed="true" :helper="__(':amount goes out of this school’s bank account or cash.', ['amount' => $rupees($co['amount'])])" wire:model="companyLedgers.{{ $co['company_id'] }}" required />
                        @endforeach
                    @else
                        <x-form.select name="release.ledger_id" :label="__('Paid from')" :options="$ledgers" :keyed="true" wire:model="release.ledger_id" required />
                    @endif
                    <x-form.date name="release.paid_on" range="past" :value="$release['paid_on'] ?? null" :label="__('Date paid')" wire:model="release.paid_on" required />
                </x-fieldset>

                <div class="flex flex-col gap-2 border border-line bg-surface-alt px-5 py-4">
                    <p class="t-overline text-ink-muted">{{ __('What this records') }}</p>
                    <p class="text-body text-ink-soft">{{ __('The :month salary of :name held on the sheet (:reason). One payment voucher in accounts: salary payable against the cash or bank account.', ['month' => $run->label(), 'name' => $releasing->staff_name, 'reason' => $releasing->hold_reason]) }}</p>
                </div>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="payroll-release-form" wire:loading.attr="disabled" wire:target="releaseLine">
                    <span wire:loading.remove wire:target="releaseLine">{{ __('Record payment of :amount', ['amount' => $rupees($releasing->owed())]) }}</span>
                    <span wire:loading wire:target="releaseLine">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closeRelease">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
