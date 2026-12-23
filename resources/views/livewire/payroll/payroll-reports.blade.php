{{--
 | Payroll -> Payroll reports (payroll design §10, M16-14). Tabs for the
 | salary register, the staff-wise annual and the bank transfer list; each
 | previewed a page at a time (a card a row on a phone) with its download.
 | The month's NEFT file is offered to whoever pays salaries, once every
 | transfer on it has an account number and a valid IFSC.
--}}
@php
    use App\Models\Payroll\PayrollRun;
    use App\Services\Payroll\PayslipService;
    use App\Support\Fees\Money;

    $rupees = fn ($v) => Money::rupees((float) $v);
    // A figure in a tile: whole rupees, so a lakh fits a tile on a phone.
    $whole = fn ($v) => Money::rupees((float) $v, false);

    $badge = [
        PayrollRun::STATUS_APPROVED => 'bg-surface-tint text-copper-text',
        PayrollRun::STATUS_PAID => 'bg-success-fill text-success',
    ];
    $statusLabel = [
        PayrollRun::STATUS_APPROVED => __('Approved'),
        PayrollRun::STATUS_PAID => __('Paid'),
    ];

    $th = 't-overline px-4 py-3 font-medium text-ink-muted whitespace-nowrap';
    $nothing = $months === [] && $years === [];
    $exportQuery = $tab === 'annual'
        ? array_filter(['fy' => $fy, 'staff' => $staff], fn ($v) => $v !== '')
        : ['month' => $month];
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Payroll reports')"
        :subtitle="__('The salary register, each person’s year and the bank transfer list - read from approved and paid salary sheets only, exactly as they were approved.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="payroll-reports" :steps="$guide" />

    @if ($nothing)
        <x-card :title="__('Nothing to report yet')" tone="raised" accent="copper" :lift="false" data-guide="reports">
            <div class="flex flex-col items-start gap-4 px-6 pb-6">
                <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('Reports read approved and paid salary sheets. No sheet has been approved yet: build a month on Salary sheets and have it approved, and it appears here.') }}</p>
                <x-button variant="ghost" :href="route('payroll.index')" wire:navigate>{{ __('Open salary sheets') }}</x-button>
            </div>
        </x-card>
    @else
        <x-card tone="raised" accent="copper" :lift="false" data-guide="reports">
            <div class="flex min-w-0 flex-col gap-6 p-6">
                {{-- Which report --}}
                <div class="flex flex-wrap gap-x-6 gap-y-2 border-b border-line" role="tablist" aria-label="{{ __('Report') }}" data-guide="report-tabs">
                    @foreach ($reportNames as $key => $label)
                        <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="showTab('{{ $key }}')" @class([
                            't-label -mb-px border-b-2 pb-2 text-sm transition-colors',
                            'border-copper text-copper-text' => $tab === $key,
                            'border-transparent text-ink-muted hover:text-ink' => $tab !== $key,
                        ])>{{ __($label) }}</button>
                    @endforeach
                </div>

                {{-- Filters and downloads --}}
                <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:w-2/3" data-guide="report-filter">
                        @if ($tab === 'annual')
                            <x-form.select name="fy" :label="__('Financial year')" :options="$years" :helper="__('April to March')" :keyed="true" wire:model.live="fy" />
                            <x-form.select name="staff" :label="__('Staff')" :options="['' => __('Everyone')] + $staffOptions" :keyed="true" :placeholder="__('Everyone')" wire:model.live="staff" />
                        @else
                            <x-form.select name="month" :label="__('Month')" :options="$months" :keyed="true" wire:model.live="month" />
                        @endif
                    </div>

                    @if ($data !== null)
                        <div class="flex flex-wrap gap-3">
                            <x-button variant="ghost" data-guide="report-download" :href="route('payroll.export', ['report' => $tab, ...$exportQuery])">{{ __('Download Excel') }}</x-button>
                            @if ($tab === 'bank' && $canPay && $run !== null && $missingMessage === null && $data['rows'] !== [])
                                <x-button :href="route('payroll.bank-file', ['run' => $run, 'format' => 'xlsx'])" data-guide="report-neft">{{ __('NEFT file (Excel)') }}</x-button>
                                <x-button variant="ghost" :href="route('payroll.bank-file', ['run' => $run, 'format' => 'csv'])">{{ __('NEFT file (CSV)') }}</x-button>
                            @endif
                        </div>
                    @endif
                </div>

                <div wire:loading.flex wire:target="tab, month, fy, staff, showTab, pickStaff, gotoPage, nextPage, previousPage" class="t-label items-center gap-3 text-ink-muted">
                    {{ __('Loading the report…') }}
                </div>

                <div wire:loading.remove wire:target="tab, month, fy, staff, showTab, pickStaff" class="flex min-w-0 flex-col gap-6" data-guide="report-body">
                    {{-- ========================================================= register --}}
                    @if ($tab === 'register')
                        @if ($data === null)
                            <p class="border border-line bg-surface-alt px-6 py-8 text-lead text-ink-soft">{{ __('This month has no approved salary sheet. Pick another month.') }}</p>
                        @else
                            @php $t = $data['totals']; @endphp
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="t-overline w-fit px-2 py-1 {{ $badge[$run->status] ?? '' }}">{{ $statusLabel[$run->status] ?? $run->status }}</span>
                                <a href="{{ route('payroll.run', $run) }}" wire:navigate class="t-label text-copper-text underline underline-offset-4">{{ __('Open the :month sheet', ['month' => $run->label()]) }}</a>
                            </div>
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                                <x-stat :label="__('Staff')" :value="(string) $t['staff']" :note="__('Staff on this month’s approved salary sheet.')" />
                                <x-stat :label="__('Gross')" :value="$whole($t['gross'])" :index="1" :note="__('Total salary earned this month, before cuts.')" />
                                <x-stat :label="__('Deductions')" :value="$whole($t['deductions'])" :index="2" :note="__('PF, ESI, tax and other cuts this month.')" />
                                <x-stat :label="__('Net pay')" :value="$whole($t['net'])" :index="3" :note="__('Money staff take home: gross minus deductions.')" />
                            </div>

                            <div class="relative w-full max-w-full min-w-0 overflow-x-auto">
                                <table class="w-full border-collapse text-body" data-stack data-pin>
                                    <thead>
                                        <tr class="bg-surface-sunk text-left">
                                            <th class="{{ $th }} min-w-48 px-6">{{ __('Name') }}</th>
                                            <th class="{{ $th }} text-right">{{ __('Days') }}</th>
                                            @foreach ($data['earnings'] as $c)
                                                <th class="{{ $th }} text-right">{{ $c['label'] }}</th>
                                            @endforeach
                                            <th class="{{ $th }} text-right">{{ __('Gross') }}</th>
                                            @foreach ($data['deductions'] as $c)
                                                <th class="{{ $th }} text-right">{{ $c['label'] }}</th>
                                            @endforeach
                                            <th class="{{ $th }} text-right">{{ __('Deductions') }}</th>
                                            <th class="{{ $th }} px-6 text-right">{{ __('Net pay') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($rows as $row)
                                            <tr wire:key="reg-{{ $row['line_id'] }}" class="u-row border-b border-line-soft">
                                                <td class="px-6 py-3 align-top" data-cell="identity">
                                                    <span class="font-medium text-ink">{{ $row['name'] }}</span>
                                                    <span class="block text-sm text-ink-muted">{{ collect([$row['code'], $row['designation']])->filter()->implode(' · ') }}</span>
                                                </td>
                                                <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap" data-label="{{ __('Days') }}">{{ $row['payable_days'] }}/{{ $row['days_in_month'] }}</td>
                                                @foreach ($data['earnings'] as $c)
                                                    <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap" data-label="{{ $c['label'] }}">{{ isset($row['amounts'][$c['id']]) ? $rupees($row['amounts'][$c['id']]) : '—' }}</td>
                                                @endforeach
                                                <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap font-medium" data-label="{{ __('Gross') }}">{{ $rupees($row['gross']) }}</td>
                                                @foreach ($data['deductions'] as $c)
                                                    <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap text-ink-soft" data-label="{{ $c['label'] }}">{{ isset($row['amounts'][$c['id']]) ? $rupees($row['amounts'][$c['id']]) : '—' }}</td>
                                                @endforeach
                                                <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap" data-label="{{ __('Deductions') }}">{{ $rupees($row['deductions']) }}</td>
                                                <td class="t-num px-6 py-3 text-right align-top whitespace-nowrap font-medium" data-label="{{ __('Net pay') }}">{{ $rupees($row['net']) }}</td>
                                            </tr>
                                        @endforeach
                                        @if (! $rows->hasMorePages())
                                            <tr wire:key="reg-total" class="border-t-2 border-line bg-surface-alt font-medium">
                                                <td class="px-6 py-3" data-cell="identity">{{ __('Total (:n staff)', ['n' => $t['staff']]) }}</td>
                                                <td class="px-4 py-3"></td>
                                                @foreach ($data['earnings'] as $c)
                                                    <td class="t-num px-4 py-3 text-right whitespace-nowrap" data-label="{{ $c['label'] }}">{{ $rupees($t['amounts'][$c['id']] ?? '0') }}</td>
                                                @endforeach
                                                <td class="t-num px-4 py-3 text-right whitespace-nowrap" data-label="{{ __('Gross') }}">{{ $rupees($t['gross']) }}</td>
                                                @foreach ($data['deductions'] as $c)
                                                    <td class="t-num px-4 py-3 text-right whitespace-nowrap" data-label="{{ $c['label'] }}">{{ $rupees($t['amounts'][$c['id']] ?? '0') }}</td>
                                                @endforeach
                                                <td class="t-num px-4 py-3 text-right whitespace-nowrap" data-label="{{ __('Deductions') }}">{{ $rupees($t['deductions']) }}</td>
                                                <td class="t-num px-6 py-3 text-right whitespace-nowrap" data-label="{{ __('Net pay') }}">{{ $rupees($t['net']) }}</td>
                                            </tr>
                                        @endif
                                    </tbody>
                                </table>
                            </div>
                            @if ($rows->hasPages())
                                <div class="border-t border-line-soft pt-5">{{ $rows->links() }}</div>
                            @endif
                        @endif
                    @endif

                    {{-- ========================================================= annual --}}
                    @if ($tab === 'annual' && $data !== null)
                        @php $t = $data['totals']; @endphp
                        @if ($data['staff'] === [])
                            <p class="border border-line bg-surface-alt px-6 py-8 text-lead text-ink-soft">{{ __('No approved salary for this person in :fy. Pick another year or Everyone.', ['fy' => $data['label']]) }}</p>
                        @elseif ($staff === '')
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                                <x-stat :label="__('Staff')" :value="(string) $t['staff']" :note="__('Staff paid at least once in this financial year.')" />
                                <x-stat :label="__('Gross earned')" :value="$whole($t['gross'])" :index="1" :note="__('Total salary earned in the year, before cuts.')" />
                                <x-stat :label="__('Deductions')" :value="$whole($t['total_deductions'])" :index="2" :note="__('PF, ESI, tax and other cuts in the year.')" />
                                <x-stat :label="__('Net pay')" :value="$whole($t['net'])" :index="3" :note="__('Money staff took home in the year.')" />
                            </div>
                            <div class="relative w-full max-w-full min-w-0 overflow-x-auto">
                                <table class="w-full border-collapse text-body" data-stack data-pin>
                                    <thead>
                                        <tr class="bg-surface-sunk text-left">
                                            <th class="{{ $th }} min-w-48 px-6">{{ __('Name') }}</th>
                                            <th class="{{ $th }} text-right">{{ __('Months') }}</th>
                                            <th class="{{ $th }} text-right">{{ __('Gross earned') }}</th>
                                            @foreach ($data['deductions'] as $c)
                                                <th class="{{ $th }} text-right">{{ $c['label'] }}</th>
                                            @endforeach
                                            <th class="{{ $th }} text-right">{{ __('Deductions') }}</th>
                                            <th class="{{ $th }} text-right">{{ __('Net pay') }}</th>
                                            <th class="{{ $th }} px-6 text-right"><span class="sr-only">{{ __('Actions') }}</span></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($rows as $person)
                                            @php $p = $person['totals']; @endphp
                                            <tr wire:key="ann-{{ $person['staff_id'] }}" class="u-row border-b border-line-soft">
                                                <td class="px-6 py-3 align-top" data-cell="identity">
                                                    <span class="font-medium text-ink">{{ $person['name'] }}</span>
                                                    <span class="block text-sm text-ink-muted">{{ collect([$person['code'], $person['designation']])->filter()->implode(' · ') }}</span>
                                                </td>
                                                <td class="t-num px-4 py-3 text-right align-top" data-label="{{ __('Months') }}">{{ $p['months'] }}</td>
                                                <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap font-medium" data-label="{{ __('Gross earned') }}">{{ $rupees($p['gross']) }}</td>
                                                @foreach ($data['deductions'] as $c)
                                                    <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap text-ink-soft" data-label="{{ $c['label'] }}">{{ $rupees($p['deductions'][$c['id']] ?? '0') }}</td>
                                                @endforeach
                                                <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap" data-label="{{ __('Deductions') }}">{{ $rupees($p['total_deductions']) }}</td>
                                                <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap font-medium" data-label="{{ __('Net pay') }}">{{ $rupees($p['net']) }}</td>
                                                <td class="px-6 py-3 text-right align-top whitespace-nowrap" data-cell="actions">
                                                    <x-button size="sm" variant="ghost" wire:click="pickStaff({{ $person['staff_id'] }})" :data-guide="$loop->first ? 'report-month-by-month' : null">{{ __('Month by month') }}</x-button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if ($rows->hasPages())
                                <div class="border-t border-line-soft pt-5">{{ $rows->links() }}</div>
                            @endif
                        @else
                            @php $person = $data['staff'][0]; $p = $person['totals']; @endphp
                            <div class="flex flex-col gap-1">
                                <p class="t-title text-xl">{{ $person['name'] }}</p>
                                <p class="text-sm text-ink-muted">{{ collect([$person['code'], $person['designation'], $person['pf_uan'] ? __('UAN :uan', ['uan' => $person['pf_uan']]) : null])->filter()->implode(' · ') }} · {{ __('Financial year :fy', ['fy' => $data['label']]) }}</p>
                            </div>
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                                <x-stat :label="__('Months paid')" :value="(string) $p['months']" :note="__('Approved salary months for this person in the year.')" />
                                <x-stat :label="__('Gross earned')" :value="$whole($p['gross'])" :index="1" :note="__('Salary this person earned in the year, before cuts.')" />
                                <x-stat :label="__('Deductions')" :value="$whole($p['total_deductions'])" :index="2" :note="__('PF, ESI, tax and other cuts in the year.')" />
                                <x-stat :label="__('Net pay')" :value="$whole($p['net'])" :index="3" :note="__('Money this person took home in the year.')" />
                            </div>
                            <div class="relative w-full max-w-full min-w-0 overflow-x-auto">
                                <table class="w-full border-collapse text-body" data-stack data-pin>
                                    <thead>
                                        <tr class="bg-surface-sunk text-left">
                                            <th class="{{ $th }} px-6">{{ __('Month') }}</th>
                                            <th class="{{ $th }} text-right">{{ __('Days') }}</th>
                                            <th class="{{ $th }} text-right">{{ __('Gross earned') }}</th>
                                            @foreach ($data['deductions'] as $c)
                                                <th class="{{ $th }} text-right">{{ $c['label'] }}</th>
                                            @endforeach
                                            <th class="{{ $th }} text-right">{{ __('Deductions') }}</th>
                                            <th class="{{ $th }} px-6 text-right">{{ __('Net pay') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($person['months'] as $m)
                                            <tr wire:key="mon-{{ $m['run_id'] }}" class="u-row border-b border-line-soft">
                                                <td class="px-6 py-3 align-top font-medium text-ink" data-cell="identity">{{ $m['label'] }}</td>
                                                <td class="t-num px-4 py-3 text-right align-top" data-label="{{ __('Days') }}">{{ $m['days'] }}</td>
                                                <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap" data-label="{{ __('Gross earned') }}">{{ $rupees($m['gross']) }}</td>
                                                @foreach ($data['deductions'] as $c)
                                                    <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap text-ink-soft" data-label="{{ $c['label'] }}">{{ isset($m['deductions'][$c['id']]) ? $rupees($m['deductions'][$c['id']]) : '—' }}</td>
                                                @endforeach
                                                <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap" data-label="{{ __('Deductions') }}">{{ $rupees($m['total_deductions']) }}</td>
                                                <td class="t-num px-6 py-3 text-right align-top whitespace-nowrap font-medium" data-label="{{ __('Net pay') }}">{{ $rupees($m['net']) }}</td>
                                            </tr>
                                        @endforeach
                                        <tr wire:key="mon-total" class="border-t-2 border-line bg-surface-alt font-medium">
                                            <td class="px-6 py-3" data-cell="identity">{{ __('Total for the year') }}</td>
                                            <td class="px-4 py-3"></td>
                                            <td class="t-num px-4 py-3 text-right whitespace-nowrap" data-label="{{ __('Gross earned') }}">{{ $rupees($p['gross']) }}</td>
                                            @foreach ($data['deductions'] as $c)
                                                <td class="t-num px-4 py-3 text-right whitespace-nowrap" data-label="{{ $c['label'] }}">{{ $rupees($p['deductions'][$c['id']] ?? '0') }}</td>
                                            @endforeach
                                            <td class="t-num px-4 py-3 text-right whitespace-nowrap" data-label="{{ __('Deductions') }}">{{ $rupees($p['total_deductions']) }}</td>
                                            <td class="t-num px-6 py-3 text-right whitespace-nowrap" data-label="{{ __('Net pay') }}">{{ $rupees($p['net']) }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    @endif

                    {{-- ========================================================= bank --}}
                    @if ($tab === 'bank')
                        @if ($data === null)
                            <p class="border border-line bg-surface-alt px-6 py-8 text-lead text-ink-soft">{{ __('This month has no approved salary sheet. Pick another month.') }}</p>
                        @else
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                                <x-stat :label="__('Transfers')" :value="(string) count($data['rows'])" :note="__('Bank payments in this month’s list, one per person.')" />
                                <x-stat :label="__('Total to transfer')" :value="$whole($data['total'])" :index="1" :note="__('Sum of all payments in the list below.')" />
                                <x-stat :label="__('Narration')" :value="\App\Services\Payroll\PayrollReportService::narration($run)" :index="2" :note="__('Text the bank shows on each staff statement.')" class="sm:col-span-2 xl:col-span-1" />
                            </div>

                            @if ($missingMessage !== null)
                                <div class="flex flex-col gap-2 border-l-[3px] border-l-error bg-error-fill px-4 py-3" role="alert">
                                    <p class="t-overline text-error">{{ __('Bank details missing') }}</p>
                                    <p class="text-body text-ink">{{ $missingMessage }}</p>
                                </div>
                            @endif
                            @if ($data['held'] > 0)
                                <p class="border-l-[3px] border-l-line-strong bg-surface-alt px-4 py-3 text-body text-ink">{{ trans_choice(':count salary is on hold: it is left out, or only the part paid now is in this list.|:count salaries are on hold: each is left out, or only the part paid now is in this list.', $data['held'], ['count' => $data['held']]) }}</p>
                            @endif
                            @if (! $canPay)
                                <p class="text-sm text-ink-muted">{{ __('Account numbers are shown in part. Whoever pays salaries sees them in full and downloads the NEFT file.') }}</p>
                            @endif

                            @if ($data['rows'] === [])
                                <p class="border border-line bg-surface-alt px-6 py-8 text-lead text-ink-soft">{{ __('Nobody on this sheet is to be paid through the bank.') }}</p>
                            @else
                                <div class="relative w-full max-w-full min-w-0 overflow-x-auto">
                                    <table class="w-full border-collapse text-body" data-stack data-pin>
                                        <thead>
                                            <tr class="bg-surface-sunk text-left">
                                                <th class="{{ $th }} min-w-48 px-6">{{ __('Name') }}</th>
                                                <th class="{{ $th }}">{{ __('Bank') }}</th>
                                                <th class="{{ $th }}">{{ __('Account no.') }}</th>
                                                <th class="{{ $th }}">{{ __('IFSC') }}</th>
                                                <th class="{{ $th }} px-6 text-right">{{ __('Amount') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($rows as $row)
                                                <tr wire:key="bank-{{ $row['line_id'] }}" class="u-row border-b border-line-soft">
                                                    <td class="px-6 py-3 align-top" data-cell="identity">
                                                        <span class="font-medium text-ink">{{ $row['name'] }}</span>
                                                        @if ($row['code'])<span class="block text-sm text-ink-muted">{{ $row['code'] }}</span>@endif
                                                    </td>
                                                    <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Bank') }}">{{ $row['bank_name'] ?? '—' }}</td>
                                                    <td class="t-num px-4 py-3 align-top whitespace-nowrap" data-label="{{ __('Account no.') }}">
                                                        @if ($row['account_no'] === null)
                                                            <span class="t-overline text-error">{{ __('Missing') }}</span>
                                                        @else
                                                            {{ $canPay ? $row['account_no'] : PayslipService::maskAccount($row['account_no']) }}
                                                        @endif
                                                    </td>
                                                    <td class="t-num px-4 py-3 align-top whitespace-nowrap" data-label="{{ __('IFSC') }}">
                                                        @if ($row['ifsc'] === null)
                                                            <span class="t-overline text-error">{{ __('Missing') }}</span>
                                                        @elseif (preg_match(\App\Services\Payroll\PayrollReportService::IFSC_PATTERN, $row['ifsc']) !== 1)
                                                            {{ $row['ifsc'] }} <span class="t-overline text-error">{{ __('Not valid') }}</span>
                                                        @else
                                                            {{ $row['ifsc'] }}
                                                        @endif
                                                    </td>
                                                    <td class="t-num px-6 py-3 text-right align-top whitespace-nowrap font-medium" data-label="{{ __('Amount') }}">{{ $rupees($row['net']) }}@if ($row['part'])<span class="t-overline ml-2 bg-warning-fill px-2 py-1 text-warning">{{ __('Part, rest on hold') }}</span>@endif</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                @if ($rows->hasPages())
                                    <div class="border-t border-line-soft pt-5">{{ $rows->links() }}</div>
                                @endif
                            @endif
                        @endif
                    @endif

                </div>
            </div>
        </x-card>
    @endif
</div>
