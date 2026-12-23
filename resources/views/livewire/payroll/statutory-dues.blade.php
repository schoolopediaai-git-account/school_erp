{{--
 | Payroll -> PF, ESI, PT and TDS (M16-12; payroll design §7, §10). For one
 | salary month: what is due to the government, deposited and left, per kind;
 | a side panel to record a deposit; the deposits with a reverse; earlier
 | months still open; and the four returns with their downloads.
--}}
@php
    use App\Models\Payroll\PayrollRun;
    use App\Models\Payroll\StatutoryPayment;
    use App\Services\Payroll\StatutoryReportService;
    use App\Support\Fees\Money;

    $rupees = fn ($v) => Money::rupees((float) $v);

    $names = [
        StatutoryPayment::PF => __('Provident fund (PF)'),
        StatutoryPayment::ESI => __('ESI'),
        StatutoryPayment::PT => __('Professional tax (PT)'),
        StatutoryPayment::TDS => __('Income tax (TDS)'),
    ];
    $accents = [StatutoryPayment::PF => 'copper', StatutoryPayment::ESI => 'amber', StatutoryPayment::PT => 'stone', StatutoryPayment::TDS => 'ink'];
    $moneyKeys = array_flip(StatutoryReportService::MONEY_KEYS);
    $sheetPaid = $run !== null && $run->status === PayrollRun::STATUS_PAID;
    $reversing = $reversingId !== null ? $payments->firstWhere('id', $reversingId) : null;
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('PF, ESI, PT and TDS')"
        :subtitle="__('What a paid salary month owes the government, what has been deposited, and the returns to file it with.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="payroll-statutory" :steps="$guide" />

    {{-- The month --}}
    <x-card :title="__('Salary month')" tone="raised" accent="copper" :lift="false" data-guide="statutory-month">
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3 lg:items-end">
            <x-form.select name="month" :label="__('Month')" :options="$months" :keyed="true" wire:model.live="month" />
            <div class="lg:col-span-2">
                @if ($run === null)
                    <p class="text-body text-ink-soft">{{ __('No salary sheet for :month. Nothing is due until it is built, approved and paid.', ['month' => $monthLabel]) }}</p>
                @elseif ($sheetPaid)
                    <p class="text-body text-ink-soft">
                        <span class="t-overline mr-2 bg-success-fill px-2 py-1 text-success">{{ __('Paid') }}</span>
                        {{ __('The :month salary was paid on :date. Its PF, ESI, PT and TDS are below.', ['month' => $monthLabel, 'date' => $run->paid_on?->format('d/m/Y') ?? '—']) }}
                        <a href="{{ route('payroll.run', $run) }}" wire:navigate class="t-label ml-1 text-copper-text underline underline-offset-4">{{ __('Open the sheet') }}</a>
                    </p>
                @else
                    <p class="text-body text-ink-soft">
                        <span class="t-overline mr-2 bg-warning-fill px-2 py-1 text-warning">{{ $run->status === PayrollRun::STATUS_APPROVED ? __('Approved') : __('Draft') }}</span>
                        {{ $run->status === PayrollRun::STATUS_APPROVED
                            ? __('The :month salary is approved but not paid. Its dues count from the day it is paid; the returns below can be checked now.', ['month' => $monthLabel])
                            : __('The :month sheet is a draft. Nothing is due until it is approved and paid.', ['month' => $monthLabel]) }}
                        <a href="{{ route('payroll.run', $run) }}" wire:navigate class="t-label ml-1 text-copper-text underline underline-offset-4">{{ __('Open the sheet') }}</a>
                    </p>
                @endif
            </div>
        </div>
    </x-card>

    {{-- Due, deposited, balance - one card per kind --}}
    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 2xl:grid-cols-4" wire:loading.class="opacity-60" wire:target="month,showMonth" data-guide="statutory-dues">
        @foreach ($dues as $kind => $d)
            @php
                $state = bccomp($d['balance'], '0', 2);
            @endphp
            <x-card :title="$names[$kind]" tone="raised" :accent="$accents[$kind]" :lift="false" wire:key="due-{{ $kind }}">
                <dl class="flex flex-col">
                    <div class="flex items-baseline justify-between gap-4 border-b border-line-soft py-2">
                        <dt class="text-body text-ink-soft">{{ __('Due') }}</dt>
                        <dd class="t-num text-body text-ink">{{ $rupees($d['due']) }}</dd>
                    </div>
                    @if (in_array($kind, [StatutoryPayment::PF, StatutoryPayment::ESI], true) && bccomp($d['due'], '0', 2) > 0)
                        <p class="pt-1 text-sm text-ink-muted">{{ __('Staff :ee + school :er', ['ee' => $rupees($d['employee']), 'er' => $rupees($d['employer'])]) }}</p>
                    @endif
                    <div class="flex items-baseline justify-between gap-4 border-b border-line-soft py-2">
                        <dt class="text-body text-ink-soft">{{ __('Deposited') }}</dt>
                        <dd class="t-num text-body text-ink">{{ $rupees($d['paid']) }}</dd>
                    </div>
                    <div class="flex items-baseline justify-between gap-4 py-2">
                        <dt class="text-body font-medium text-ink">{{ $state < 0 ? __('Deposited extra') : __('Balance') }}</dt>
                        <dd @class(['t-num text-lead font-medium', 'text-ink' => $state > 0, 'text-ink-muted' => $state === 0, 'text-error' => $state < 0])>{{ $rupees(ltrim($d['balance'], '-')) }}</dd>
                    </div>
                </dl>

                <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                    @if ($state > 0)
                        <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('To deposit') }}</span>
                    @elseif ($state < 0)
                        <span class="t-overline bg-error-fill px-2 py-1 text-error">{{ __('More than due') }}</span>
                    @elseif (bccomp($d['due'], '0', 2) > 0)
                        <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('Settled') }}</span>
                    @else
                        <span class="t-overline text-ink-muted">{{ __('Nothing due') }}</span>
                    @endif

                    @if ($canPay)
                        <x-button size="sm" :variant="$state > 0 ? 'primary' : 'ghost'" wire:click="startPay('{{ $kind }}')" wire:loading.attr="disabled" wire:target="startPay" :data-guide="$loop->first ? 'statutory-deposit' : null">
                            {{ __('Record deposit') }}
                        </x-button>
                    @endif
                </div>
            </x-card>
        @endforeach
    </div>

    {{-- Earlier months that still carry a balance --}}
    @if ($outstanding !== [])
        <x-card :title="__('Other months not settled')" tone="raised" accent="stone" :lift="false" data-guide="statutory-other">
            <ul class="flex flex-col">
                @foreach ($outstanding as $o)
                    @php $key = sprintf('%04d-%02d', $o['year'], $o['month']); @endphp
                    <li wire:key="open-{{ $key }}" class="flex flex-col gap-2 border-b border-line-soft py-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <p class="font-medium text-ink">{{ $o['label'] }}</p>
                            <p class="t-num text-sm text-ink-soft">
                                {{ collect($o['balances'])->map(fn ($b, $k) => bccomp($b, '0', 2) > 0 ? __(':kind :amount to deposit', ['kind' => $k, 'amount' => $rupees($b)]) : __(':kind :amount extra', ['kind' => $k, 'amount' => $rupees(ltrim($b, '-'))]))->implode(' · ') }}
                            </p>
                        </div>
                        @if (array_key_exists($key, $months))
                            <x-button size="sm" variant="ghost" class="shrink-0" wire:click="showMonth('{{ $key }}')">{{ __('Show :month', ['month' => $o['label']]) }}</x-button>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-card>
    @endif

    {{-- Deposits for the month --}}
    <x-card :title="__('Deposits for :month', ['month' => $monthLabel])" tone="raised" accent="copper" :lift="false" data-guide="statutory-deposits">
        @if ($payments->isEmpty())
            <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('No deposits yet') }}</p>
                <p class="text-body text-ink-soft">{{ __('When PF, ESI, PT or TDS for :month is paid to the government, record it here with the challan number. It clears the payable in accounts.', ['month' => $monthLabel]) }}</p>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Deposit') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Challan no.') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Paid from') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($payments as $p)
                            <tr wire:key="payment-{{ $p->id }}" @class(['u-row border-b border-line-soft', 'text-ink-muted' => ! $p->isPosted()])>
                                <td class="px-6 py-4 align-top" data-cell="identity">
                                    <span class="font-medium {{ $p->isPosted() ? 'text-ink' : 'text-ink-muted line-through' }}">{{ $names[$p->kind] ?? $p->kind }}</span>
                                    @if ($p->isPosted())
                                        <span class="t-overline block text-success">{{ __('Posted') }}</span>
                                    @else
                                        <span class="t-overline block text-error">{{ __('Reversed') }}</span>
                                        <span class="block text-sm text-ink-soft">{{ __(':date by :name: :reason', ['date' => $p->reversed_at?->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y') ?? '—', 'name' => $p->reverser?->name ?? '—', 'reason' => $p->reversal_reason]) }}</span>
                                    @endif
                                    @if ($p->note)
                                        <span class="block text-sm text-ink-soft">{{ $p->note }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-4 py-4 align-top whitespace-nowrap" data-label="{{ __('Date') }}">{{ $p->paid_on->format('d/m/Y') }}</td>
                                <td class="t-num px-4 py-4 align-top" data-label="{{ __('Challan no.') }}">{{ $p->challan_no ?? '—' }}</td>
                                <td class="px-4 py-4 align-top" data-label="{{ __('Paid from') }}">{{ $p->throughLedger?->name ?? '—' }}</td>
                                <td class="t-num px-4 py-4 text-right align-top font-medium" data-label="{{ __('Amount') }}">{{ $rupees($p->amount) }}</td>
                                <td class="py-4 pr-6 pl-2 text-right align-top whitespace-nowrap" data-cell="actions">
                                    <div class="flex justify-end gap-2">
                                        @if ($p->voucher_id !== null && $canAccounts)
                                            <x-button size="sm" variant="ghost" :href="route('accounts.voucher.print', $p->voucher_id)" target="_blank">{{ __('Voucher') }}</x-button>
                                        @endif
                                        @if ($p->isPosted() && $canPay)
                                            <x-button size="sm" variant="ghost-danger" wire:click="askReverse({{ $p->id }})" :data-guide="$loop->first ? 'statutory-reverse' : null">{{ __('Reverse') }}</x-button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>

    {{-- The returns --}}
    <x-card :title="__('Returns for :month', ['month' => $monthLabel])" tone="raised" accent="copper" :lift="false">
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div class="flex flex-wrap gap-x-6 gap-y-2 border-b border-line" role="tablist" aria-label="{{ __('Returns') }}" data-guide="statutory-returns">
                @foreach (StatutoryPayment::KINDS as $kind)
                    <button type="button" role="tab" aria-selected="{{ $report === $kind ? 'true' : 'false' }}" wire:click="showReport('{{ $kind }}')" @class([
                        't-label -mb-px border-b-2 pb-2 text-sm transition-colors',
                        'border-copper text-copper-text' => $report === $kind,
                        'border-transparent text-ink-muted hover:text-ink' => $report !== $kind,
                    ])>{{ $kind }}</button>
                @endforeach
            </div>
            @if ($table['rows'] !== [])
                <div class="flex flex-wrap gap-3" data-guide="statutory-download">
                    <x-button size="sm" variant="ghost" wire:click="download('{{ $report }}')" wire:loading.attr="disabled" wire:target="download">
                        <span wire:loading.remove wire:target="download">{{ __('Download Excel') }}</span>
                        <span wire:loading wire:target="download">{{ __('Preparing…') }}</span>
                    </x-button>
                    @if ($report === StatutoryPayment::PF)
                        <x-button size="sm" variant="ghost" wire:click="downloadEcr" wire:loading.attr="disabled" wire:target="downloadEcr">{{ __('Download ECR file') }}</x-button>
                    @endif
                </div>
            @endif
        </div>

        <div wire:loading.delay wire:target="showReport" class="t-overline mb-4 text-ink-muted">{{ __('Loading…') }}</div>

        @if ($report === StatutoryPayment::PF && $table['rows'] !== [])
            <p class="mb-4 text-sm text-ink-soft">{{ __('Employer PF is split into pension (EPS, 8.33% of wages up to ₹15,000, at most ₹1,250) and EPF (the rest). Check the ECR file against the current EPFO format before uploading it.') }}</p>
            @if ($missingUan !== [])
                <p class="mb-4 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink">
                    <span class="t-overline mr-2 text-warning">{{ __('No UAN') }}</span>
                    {{ __('Left out of the ECR file until their UAN is on the staff record and the sheet is built again: :names.', ['names' => implode(', ', array_slice($missingUan, 0, 6)).(count($missingUan) > 6 ? '…' : '')]) }}
                </p>
            @endif
        @endif

        @if ($table['rows'] === [])
            <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('Nothing to report') }}</p>
                <p class="text-body text-ink-soft">
                    {{ $run === null || $run->status === PayrollRun::STATUS_DRAFT
                        ? __('The :kind return is made from the approved or paid sheet of :month.', ['kind' => $report, 'month' => $monthLabel])
                        : __('Nobody on the :month sheet has :kind.', ['kind' => $report, 'month' => $monthLabel]) }}
                </p>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            @foreach ($headings as $i => $h)
                                @php $k = $keys[$i]; $right = isset($moneyKeys[$k]) || in_array($k, ['ncp_days', 'days'], true); @endphp
                                <th @class(['t-overline py-3 font-medium text-ink-muted', 'px-6' => $i === 0, 'px-4' => $i > 0, 'text-right' => $right])>{{ $h }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($table['rows'] as $n => $row)
                            <tr wire:key="ret-{{ $report }}-{{ $n }}" class="u-row border-b border-line-soft">
                                @foreach ($keys as $i => $k)
                                    @php $right = isset($moneyKeys[$k]) || in_array($k, ['ncp_days', 'days'], true); @endphp
                                    <td @class(['py-3 align-top', 'px-6' => $i === 0, 'px-4' => $i > 0, 't-num text-right whitespace-nowrap' => $right, 't-num' => in_array($k, ['uan', 'ip_number', 'pan', 'employee_code'], true), 'font-medium text-ink min-w-36' => $k === 'name'])
                                        @if ($i === 0) data-cell="identity" @else data-label="{{ $headings[$i] }}" @endif>
                                        @if (isset($moneyKeys[$k]))
                                            {{ $rupees($row[$k]) }}
                                        @elseif ($row[$k] === null || $row[$k] === '')
                                            <span class="text-ink-muted">{{ in_array($k, ['uan', 'ip_number', 'pan'], true) ? __('Missing') : '—' }}</span>
                                        @else
                                            {{ $row[$k] }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                        {{-- Totals as a last row, so on a phone it stacks like the rest. --}}
                        <tr wire:key="ret-{{ $report }}-total" class="bg-surface-alt font-medium">
                            @foreach ($keys as $i => $k)
                                @if ($i === 0)
                                    <td class="px-6 py-3" data-cell="identity">{{ __('Total · :count staff', ['count' => count($table['rows'])]) }}</td>
                                @elseif (isset($table['totals'][$k]))
                                    <td class="t-num px-4 py-3 text-right whitespace-nowrap" data-label="{{ $headings[$i] }}">{{ $rupees($table['totals'][$k]) }}</td>
                                @else
                                    <td class="px-4 py-3"></td>
                                @endif
                            @endforeach
                        </tr>
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>

    {{-- Reverse a deposit --}}
    @if ($reversing !== null)
        <x-confirm
            :title="__('Reverse this :kind deposit?', ['kind' => $reversing->kind])"
            :body="__('This will reverse a :kind deposit of :amount for :month (challan :challan): its voucher is cancelled in accounts and the amount is due again. Use it for a deposit recorded by mistake, not for money the government refunds.', ['kind' => $reversing->kind, 'amount' => $rupees($reversing->amount), 'month' => $monthLabel, 'challan' => $reversing->challan_no ?? '—'])"
            :confirm="__('Reverse deposit')"
            action="reverse"
            cancel="keepPayment"
        >
            <div class="mt-4">
                <x-form.field name="reason" :label="__('Reason')" wire:model="reason" required />
            </div>
        </x-confirm>
    @endif

    {{-- Record a deposit --}}
    @if ($payingKind !== null)
        <x-drawer wire:key="statutory-pay-drawer" close="closePay" :label="__('Record deposit')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Record deposit') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __(':kind for :month · balance :balance', ['kind' => $names[$payingKind], 'month' => $monthLabel, 'balance' => $rupees(bccomp($payBalance, '0', 2) > 0 ? $payBalance : '0')]) }}</h2>
            </x-slot:header>

            <form wire:submit="pay" id="statutory-pay-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('Deposit')" :columns="1">
                    <x-form.money name="payment.amount" :label="__('Amount deposited')" wire:model.blur="payment.amount" required />
                    @if ($companyOptions !== [])
                        {{-- The month is split between accounts companies: the deposit is cut in the same proportion, each part from that school's own cash or bank. --}}
                        @foreach ($companyOptions as $co)
                            <x-form.select wire:key="stat-co-{{ $co['company_id'] }}" name="companyLedgers.{{ $co['company_id'] }}" :label="__(':school · paid from', ['school' => $co['name']])" :options="$co['ledgers']" :keyed="true" :helper="__(':school still owes :amount; its part of the deposit goes out of this account.', ['school' => $co['name'], 'amount' => $rupees(bccomp($co['balance'] ?? '0', '0', 2) > 0 ? $co['balance'] : '0')])" wire:model="companyLedgers.{{ $co['company_id'] }}" required />
                        @endforeach
                    @else
                        <x-form.select name="payment.ledger_id" :label="__('Paid from')" :options="$ledgers" :keyed="true" :helper="__('The bank account or cash the deposit went out of.')" wire:model="payment.ledger_id" required />
                    @endif
                    <x-form.date name="payment.paid_on" range="past" :value="$payment['paid_on'] ?? null" :label="__('Date deposited')" wire:model="payment.paid_on" required />
                    <x-form.field name="payment.challan_no" :label="__('Challan no.')" :helper="__('The challan, CIN or TRRN the portal gave.')" wire:model="payment.challan_no" />
                </x-fieldset>

                @if ($overDue || $errors->has('payment.amount') || $payment['allow_excess'])
                    <div class="flex flex-col gap-4 border-l-[3px] border-l-warning bg-warning-fill px-4 py-4">
                        <x-form.checkbox name="payment.allow_excess" :label="__('More than due: record it anyway')" :helper="__('For a deposit ahead of the salary being paid, or interest and damages. Say why in the note.')" wire:model.live="payment.allow_excess" />
                    </div>
                @endif

                <x-form.textarea name="payment.note" :label="__('Note')" :required="(bool) $payment['allow_excess']" wire:model="payment.note" />

                <div class="flex flex-col gap-2 border border-line bg-surface-alt px-5 py-4">
                    <p class="t-overline text-ink-muted">{{ __('What this records') }}</p>
                    <p class="text-body text-ink-soft">{{ __('One payment voucher in accounts: :kind payable is cleared by the amount, and the bank or cash account it was paid from goes down by the same.', ['kind' => $payingKind]) }}</p>
                </div>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="statutory-pay-form" wire:loading.attr="disabled" wire:target="pay">
                    <span wire:loading.remove wire:target="pay">{{ __('Record deposit') }}</span>
                    <span wire:loading wire:target="pay">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closePay">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
