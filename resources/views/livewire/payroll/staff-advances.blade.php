{{--
 | Payroll -> Staff advances (M16-11; payroll design §8). The totals, every
 | advance with what is left, the outstanding-advances report with its Excel,
 | and two side panels: giving an advance, and one advance's schedule.
--}}
@php
    use App\Models\Payroll\StaffAdvance;
    use App\Services\Payroll\StaffAdvanceService;
    use App\Support\Fees\Money;

    $rupees = fn ($v) => Money::rupees((float) $v);

    // Status colour always travels with its word.
    $badge = [
        StaffAdvance::STATUS_OPEN => 'bg-warning-fill text-warning',
        StaffAdvance::STATUS_CLOSED => 'bg-success-fill text-success',
        StaffAdvance::STATUS_CANCELLED => 'bg-surface-sunk text-ink-muted',
    ];
    $statusLabel = [
        StaffAdvance::STATUS_OPEN => __('Being recovered'),
        StaffAdvance::STATUS_CLOSED => __('Recovered'),
        StaffAdvance::STATUS_CANCELLED => __('Cancelled'),
    ];
    $filters = [
        'open' => __('Being recovered'),
        'closed' => __('Recovered'),
        'cancelled' => __('Cancelled'),
        'all' => __('All'),
    ];
    $stateLabel = [
        'recovered' => __('Cut from salary'),
        'repaid' => __('Repaid'),
        'reversed' => __('Sheet reversed'),
        'skipped' => __('Skipped'),
        'planned' => __('Planned'),
    ];
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Staff advances')"
        :subtitle="__('Salary advances and loans: what was given, the monthly instalment the salary sheet cuts, and what is still to come back.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if ($can['pay'])
                <x-button wire:click="startGive" wire:loading.attr="disabled" wire:target="startGive" data-guide="advance-give">{{ __('Give an advance') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="payroll-advances" :steps="$guide" />

    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 2xl:grid-cols-3" data-guide="advance-totals">
        <x-stat accent="amber" :label="__('Outstanding')" :value="$rupees($outstandingTotal)" :meta="trans_choice(':count advance being recovered|:count advances being recovered', count($outstanding), ['count' => count($outstanding)])" :index="0" :note="__('Advance money staff still have to pay back.')" />
        <x-stat accent="copper" :label="__('Next month’s instalments')" :value="$rupees($monthlyTotal)" :meta="__('Cut from salaries unless a month is skipped')" :index="1" :note="__('Advance amount to be cut from next month’s salaries.')" />
    </div>

    {{-- Every advance --}}
    <x-card :title="__('Advances')" tone="raised" accent="copper" :lift="false">
        <div class="mb-5 flex w-full flex-col gap-5 border-b border-line-soft pb-5 sm:flex-row sm:items-end" data-guide="advance-filters">
            <div class="w-full sm:max-w-sm">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('Name or employee code')" wire:model.live.debounce.350ms="search" />
            </div>
            <div class="w-full sm:max-w-xs">
                <x-form.select name="status" :label="__('Show')" :options="$filters" :keyed="true" wire:model.live="status" />
            </div>
        </div>

        <div wire:loading.class="opacity-60" wire:target="search,status,gotoPage,nextPage,previousPage">
            @if ($list->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    @if (trim($search) !== '')
                        <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                        <p class="text-body text-ink-soft">{{ __('No advance matches “:q”.', ['q' => trim($search)]) }}</p>
                        <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
                    @else
                        <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">
                            {{ $status === 'open' ? __('No advance is being recovered. When one is given, the salary sheet cuts its instalment every month until it is paid back.') : __('No advance in this list.') }}
                        </p>
                        @if ($can['pay'] && $status === 'open')
                            <x-button size="sm" wire:click="startGive">{{ __('Give an advance') }}</x-button>
                        @endif
                    @endif
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Staff') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Given on') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Instalment') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Balance') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($list as $advance)
                                <tr wire:key="advance-{{ $advance->id }}" @class(['u-row border-b border-line-soft', 'bg-surface-tint' => $open?->id === $advance->id])>
                                    <td class="min-w-44 px-6 py-4 align-top" data-cell="identity">
                                        <span class="font-medium text-ink">{{ $advance->staff?->fullName() ?? '—' }}</span>
                                        @if ($advance->staff?->employee_code)
                                            <span class="t-overline block text-ink-muted">{{ $advance->staff->employee_code }}</span>
                                        @endif
                                        @if ($advance->note)
                                            <span class="block text-sm text-ink-soft">{{ $advance->note }}</span>
                                        @endif
                                    </td>
                                    <td class="t-num px-4 py-4 align-top whitespace-nowrap text-ink" data-label="{{ __('Given on') }}">{{ $advance->given_on->format('d/m/Y') }}</td>
                                    <td class="t-num px-4 py-4 text-right align-top text-ink" data-label="{{ __('Amount') }}">{{ $rupees($advance->amount) }}</td>
                                    <td class="t-num px-4 py-4 text-right align-top text-ink-soft" data-label="{{ __('Instalment') }}">
                                        {{ $rupees($advance->instalment_amount) }}
                                        <span class="t-overline block text-ink-muted">{{ __('from :month', ['month' => StaffAdvanceService::monthLabel($advance->starts_year, $advance->starts_month)]) }}</span>
                                    </td>
                                    <td class="t-num px-4 py-4 text-right align-top font-medium text-ink" data-label="{{ __('Balance') }}">{{ $advance->status === StaffAdvance::STATUS_CANCELLED ? '—' : $rupees($balances[$advance->id] ?? 0) }}</td>
                                    <td class="px-4 py-4 align-top" data-label="{{ __('Status') }}">
                                        <span class="t-overline px-2 py-1 {{ $badge[$advance->status] ?? '' }}">{{ $statusLabel[$advance->status] ?? $advance->status }}</span>
                                    </td>
                                    <td class="py-4 pr-6 pl-2 text-right align-top whitespace-nowrap" data-cell="actions">
                                        <x-button size="sm" variant="ghost" wire:click="open({{ $advance->id }})" :active="$open?->id === $advance->id" :data-guide="$loop->first ? 'advance-schedule' : null">{{ __('Schedule') }}</x-button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($list->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $list->links() }}</div>
                @endif
            @endif
        </div>
    </x-card>

    {{-- Outstanding advances report --}}
    <x-card :title="__('Outstanding advances')" tone="raised" accent="copper" :lift="false" data-guide="advance-report">
        <div class="flex flex-col gap-5">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-body text-ink-soft">{{ __('What each staff member still owes, as on today. The total is the balance of the Staff advances account in accounts.') }}</p>
                <x-button variant="ghost" size="sm" class="shrink-0" wire:click="download" wire:loading.attr="disabled" wire:target="download" data-guide="advance-download">
                    <span wire:loading.remove wire:target="download">{{ __('Download Excel') }}</span>
                    <span wire:loading wire:target="download">{{ __('Preparing…') }}</span>
                </x-button>
            </div>

            @if ($outstanding === [])
                <p class="border border-line bg-surface-alt px-6 py-6 text-body text-ink-soft">{{ __('Nobody owes an advance.') }}</p>
            @else
                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Staff') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Given on') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Recovered') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Balance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($outstanding as $row)
                                <tr wire:key="outstanding-{{ $row['advance']->id }}" class="border-b border-line-soft">
                                    <td class="px-6 py-3 align-top" data-cell="identity">
                                        <span class="text-ink">{{ $row['staff_name'] }}</span>
                                        @if ($row['employee_code'])<span class="t-overline block text-ink-muted">{{ $row['employee_code'] }}</span>@endif
                                    </td>
                                    <td class="t-num px-4 py-3 align-top text-ink-soft" data-label="{{ __('Given on') }}">{{ $row['advance']->given_on->format('d/m/Y') }}</td>
                                    <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Amount') }}">{{ $rupees($row['advance']->amount) }}</td>
                                    <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Recovered') }}">{{ $rupees($row['recovered']) }}</td>
                                    <td class="t-num px-6 py-3 text-right align-top font-medium text-ink" data-label="{{ __('Balance') }}">{{ $rupees($row['balance']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="bg-surface-sunk">
                                <td class="t-overline px-6 py-3 text-ink" data-cell="identity">{{ __('Total') }}</td>
                                <td class="hidden md:table-cell" colspan="3"></td>
                                <td class="t-num px-6 py-3 text-right font-medium text-ink" data-label="{{ __('Balance') }}">{{ $rupees($outstandingTotal) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </div>
    </x-card>

    {{-- Give an advance --}}
    @if ($giving)
        <x-drawer wire:key="advance-give-drawer" close="closeGive" :label="__('Give an advance')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Staff advances') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Give an advance') }}</h2>
            </x-slot:header>

            <form wire:submit="give" id="advance-give-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('The advance')">
                    @if ($multiCompany)
                        {{-- The advance is given in the person's school (accounts company), so Paid from follows the pick. --}}
                        <x-form.select name="form.staff_id" :label="__('Staff member')" :options="$staffOptions" :keyed="true" :placeholder="__('Choose')" wire:model.live="form.staff_id" required />
                    @else
                        <x-form.select name="form.staff_id" :label="__('Staff member')" :options="$staffOptions" :keyed="true" :placeholder="__('Choose')" wire:model="form.staff_id" required />
                    @endif
                    <x-form.date name="form.given_on" range="past" :value="$form['given_on'] ?? null" :label="__('Date given')" wire:model="form.given_on" required />
                    <x-form.money name="form.amount" :label="__('Amount')" wire:model="form.amount" required />
                    <x-form.select name="form.through_ledger_id" :label="__('Paid from')" :options="$ledgers" :keyed="true" :helper="$ledgerCompany !== null ? __('The cash or bank account of :school the money went out of.', ['school' => $ledgerCompany]) : __('The cash or bank account the money went out of.')" wire:model="form.through_ledger_id" required />
                </x-fieldset>

                <x-fieldset :title="__('Recovery')" :note="__('The salary sheet cuts the instalment every month from the month chosen, never more than the month’s net pay, until the advance is paid back.')">
                    <x-form.money name="form.instalment_amount" :label="__('Monthly instalment')" :helper="__('Or leave it empty and give the number of instalments.')" wire:model="form.instalment_amount" />
                    <x-form.field name="form.instalments" type="number" :label="__('Number of instalments')" wire:model="form.instalments" />
                    <x-form.select name="form.starts" :label="__('Recovery starts')" :options="$months" :keyed="true" wire:model="form.starts" required />
                    <x-form.field name="form.note" :label="__('Note')" :placeholder="__('Medical, festival, a loan…')" wire:model="form.note" />
                </x-fieldset>

                <div class="flex flex-col gap-2 border border-line bg-surface-alt px-5 py-4">
                    <p class="t-overline text-ink-muted">{{ __('What this records') }}</p>
                    <p class="text-body text-ink-soft">{{ __('One payment voucher in accounts: Staff advances (what the staff member owes the school) against the cash or bank account it was paid from.') }}</p>
                </div>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="advance-give-form" wire:loading.attr="disabled" wire:target="give">
                    <span wire:loading.remove wire:target="give">{{ __('Give advance') }}</span>
                    <span wire:loading wire:target="give">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closeGive">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- One advance's schedule --}}
    @if ($open !== null)
        @php $isOpen = $open->status === StaffAdvance::STATUS_OPEN; @endphp
        <x-drawer wire:key="advance-schedule-drawer" close="closeSchedule" :label="__('Advance schedule')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Advance · :status', ['status' => $statusLabel[$open->status] ?? $open->status]) }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __(':name · :amount given :date', ['name' => $open->staff?->fullName() ?? '—', 'amount' => $rupees($open->amount), 'date' => $open->given_on->format('d/m/Y')]) }}</h2>
            </x-slot:header>

            <div class="flex flex-col gap-10">
                <dl class="grid grid-cols-1 gap-5 sm:grid-cols-3">
                    <div class="flex flex-col gap-1">
                        <dt class="t-overline text-ink-muted">{{ __('Balance') }}</dt>
                        <dd class="t-num text-xl text-ink">{{ $open->status === StaffAdvance::STATUS_CANCELLED ? '—' : $rupees($openBalance) }}</dd>
                    </div>
                    <div class="flex flex-col gap-1">
                        <dt class="t-overline text-ink-muted">{{ __('Monthly instalment') }}</dt>
                        <dd class="t-num text-xl text-ink">{{ $rupees($open->instalment_amount) }}</dd>
                    </div>
                    <div class="flex flex-col gap-1">
                        <dt class="t-overline text-ink-muted">{{ __('Paid from') }}</dt>
                        <dd class="text-body text-ink">
                            {{ $open->throughLedger?->name ?? '—' }}
                            @if ($open->voucher_id !== null && $can['accounts'])
                                <a href="{{ route('accounts.voucher.print', $open->voucher_id) }}" target="_blank" class="t-label block text-copper-text underline underline-offset-4">{{ __('Voucher') }}</a>
                            @endif
                        </dd>
                    </div>
                </dl>

                @if ($open->status === StaffAdvance::STATUS_CANCELLED)
                    <p class="border-l-[3px] border-l-line-strong bg-surface-alt px-4 py-3 text-body text-ink-soft">{{ __('Cancelled :date: :reason', ['date' => $open->cancelled_at?->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y'), 'reason' => $open->cancel_reason]) }}</p>
                @endif

                <section class="flex flex-col gap-4">
                    <h3 class="t-title border-b border-line pb-3 text-lg">{{ __('Month by month') }}</h3>
                    @if ($schedule === [])
                        <p class="text-body text-ink-muted">{{ __('Nothing to show.') }}</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[28rem] border-collapse text-body">
                                <thead>
                                    <tr class="bg-surface-sunk text-left">
                                        <th class="t-overline px-4 py-2 font-medium text-ink-muted">{{ __('Month') }}</th>
                                        <th class="t-overline px-4 py-2 font-medium text-ink-muted">{{ __('What') }}</th>
                                        <th class="t-overline px-4 py-2 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                                        <th class="t-overline px-4 py-2 text-right font-medium text-ink-muted">{{ __('Balance after') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($schedule as $i => $row)
                                        <tr wire:key="schedule-{{ $i }}" class="border-b border-line-soft">
                                            <td class="px-4 py-2 whitespace-nowrap text-ink">{{ $row['label'] }}</td>
                                            <td @class(['px-4 py-2', 'text-ink-muted' => in_array($row['state'], ['planned', 'skipped'], true), 'text-ink' => ! in_array($row['state'], ['planned', 'skipped'], true)])>
                                                {{ $stateLabel[$row['state']] ?? $row['state'] }}
                                                @if ($row['state'] === 'skipped' && $isOpen && $can['prepare'])
                                                    <button type="button" class="t-label ml-2 text-copper-text underline underline-offset-4" wire:click="unskip({{ $row['year'] }}, {{ $row['month'] }})">{{ __('Cut it after all') }}</button>
                                                @endif
                                            </td>
                                            <td class="t-num px-4 py-2 text-right text-ink">{{ $row['state'] === 'skipped' ? '—' : $rupees($row['amount']) }}</td>
                                            <td class="t-num px-4 py-2 text-right text-ink-soft">{{ $rupees($row['balance']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>

                @if ($isOpen && $can['prepare'])
                    <section class="flex flex-col gap-6">
                        <h3 class="t-title border-b border-line pb-3 text-lg">{{ __('Change the schedule') }}</h3>
                        <form wire:submit="skip" class="flex flex-col gap-4 sm:flex-row sm:items-end">
                            <div class="w-full sm:max-w-xs">
                                <x-form.select name="skipMonth" :label="__('Skip a month')" :options="$months" :keyed="true" :placeholder="__('Choose')" wire:model="skipMonth" />
                            </div>
                            <x-button type="submit" size="sm" variant="ghost" class="shrink-0" wire:loading.attr="disabled" wire:target="skip">{{ __('Skip') }}</x-button>
                        </form>
                        <form wire:submit="changeInstalment" class="flex flex-col gap-4 sm:flex-row sm:items-end">
                            <div class="w-full sm:max-w-xs">
                                <x-form.money name="newInstalment" :label="__('Monthly instalment')" wire:model="newInstalment" />
                            </div>
                            <x-button type="submit" size="sm" variant="ghost" class="shrink-0" wire:loading.attr="disabled" wire:target="changeInstalment">{{ __('Change instalment') }}</x-button>
                        </form>
                        <p class="text-sm text-ink-muted">{{ __('A change counts from the next sheet built. A month whose sheet is approved cannot change.') }}</p>
                    </section>
                @endif

                @if ($isOpen && $can['pay'])
                    <section class="flex flex-col gap-6">
                        <h3 class="t-title border-b border-line pb-3 text-lg">{{ __('Repaid in cash') }}</h3>
                        <form wire:submit="askClose" class="grid grid-cols-1 gap-x-8 gap-y-6 sm:grid-cols-2">
                            <x-form.select name="repay.through_ledger_id" :label="__('Received into')" :options="$ledgers" :keyed="true" :helper="$ledgerCompany !== null ? __('An account of :school, where the advance was given.', ['school' => $ledgerCompany]) : null" wire:model="repay.through_ledger_id" required />
                            <x-form.date name="repay.paid_on" range="past" :value="$repay['paid_on'] ?? null" :label="__('Date received')" wire:model="repay.paid_on" required />
                            <x-form.field name="repay.note" :label="__('Note')" wire:model="repay.note" />
                            <div class="flex items-end">
                                <x-button type="submit" size="sm" variant="ghost">{{ __('Close with :amount repaid', ['amount' => $rupees($openBalance)]) }}</x-button>
                            </div>
                        </form>
                    </section>
                @endif
            </div>

            <x-slot:footer>
                @if ($isOpen && $can['pay'] && bccomp((string) $openBalance, (string) $open->amount, 2) === 0)
                    <x-button variant="ghost-danger" wire:click="askCancel">{{ __('Cancel advance') }}</x-button>
                @endif
                <x-button variant="ghost" wire:click="closeSchedule">{{ __('Close') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($closing && $open !== null)
        <x-confirm
            :title="__('Close this advance?')"
            :body="__('This will record :amount received from :name and close the advance. A receipt voucher is posted in accounts; nothing more will be cut from salary.', ['amount' => $rupees($openBalance), 'name' => $open->staff?->fullName() ?? '—'])"
            :confirm="__('Record repayment')"
            variant="primary"
            action="closeEarly"
            cancel="keepOpen"
        />
    @endif

    @if ($cancelling && $open !== null)
        <x-confirm
            :title="__('Cancel this advance?')"
            :body="__('This will cancel an advance of :amount to :name and reverse its voucher in accounts. Use it only for an advance recorded by mistake.', ['amount' => $rupees($open->amount), 'name' => $open->staff?->fullName() ?? '—'])"
            :confirm="__('Cancel advance')"
            action="cancel"
            cancel="keepAdvance"
        >
            <div class="mt-4">
                <x-form.field name="cancelReason" :label="__('Reason')" wire:model="cancelReason" required />
            </div>
        </x-confirm>
    @endif
</div>
