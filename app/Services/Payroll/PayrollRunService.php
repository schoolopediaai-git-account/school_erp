<?php

namespace App\Services\Payroll;

use App\Events\PayrollPaid;
use App\Events\PayrollReversed;
use App\Exceptions\DomainRefusal;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Holiday;
use App\Models\Payroll\PayrollCompanyPayment;
use App\Models\Payroll\PayrollDeduction;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\PayrollSetting;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Payroll\StaffSalaryStructureLine;
use App\Models\Staff;
use App\Services\Accounts\PostingService;
use App\Services\DocumentNumberService;
use App\Support\Context\AccountsContext;
use App\Support\Payroll\Rupees;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * One month's salary sheet, from building it to paying it (payroll design
 * §3, §5, §7, §16.2; M16-04, M16-06).
 *
 *   generate  -> a draft: one line per staff member on the roll, worked out
 *                by SalaryCalculator. Building it again replaces the lines of
 *                the draft and keeps every amount typed on it (TDS, a bonus).
 *   setManual -> type one of those amounts on a draft line.
 *   approve   -> locks the sheet (ADR-009) and numbers the payslips.
 *   pay       -> records where the money came from and when; PayrollPaid
 *                posts the voucher (after commit).
 *   reverse   -> the only way back from approved or paid; PayrollReversed
 *                cancels the voucher. The month can then be built afresh.
 *
 * Phase 2A (§17):
 *   advances  -> generate cuts each person's instalment (ADVANCE) - no more
 *                than the net allows; approve writes the recoveries, reverse
 *                mirrors them (StaffAdvanceService).
 *   hold      -> on a draft or approved sheet a line can be held whole, or
 *                paid in part (pay_now); pay() leaves the rest in salary
 *                payable. release() pays it later: PV Dr salary_payable /
 *                Cr cash or bank, source key `payroll_line:<id>:released`.
 *   hours     -> an hourly structure is paid rate x the hours typed on the
 *                draft (setHours); its days are shown, never cut.
 *
 * Days (§5.1, §5.6, §15 Q1), per the settings in force on the last day of
 * the month:
 *   calendar  days in month = the calendar month; eligible = the calendar
 *             days the person was on the roll.
 *   fixed_30  days in month = 30; eligible = 30 less the calendar days they
 *             were not on the roll (never below 0).
 *   working   days in month = the month less Sundays and staff holidays;
 *             eligible = those working days they were on the roll.
 * The cut is only what the principal approved (`deduct` decisions, §5.4);
 * days still pending are shown and never cut. When attendance deduction is
 * off - in the settings or on the person's structure - nothing is cut, but
 * joining and leaving still clip the month.
 */
class PayrollRunService
{
    /** Payslip series (§9, ADR-010): one counter per financial year - "PS/2026-27/0001". */
    public const PAYSLIP_SERIES = 'PS';

    /** Staff statuses that are on the roll when no leaving date says otherwise. */
    private const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    public function __construct(
        private readonly SalaryCalculator $calculator,
        private readonly PayrollSettingsService $settings,
        private readonly DocumentNumberService $numbers,
        private readonly StaffAdvanceService $advances,
        private readonly PostingService $posting,
        private readonly PayrollCompanySplit $split,
        private readonly StaffCompanyService $staffCompanies,
        private readonly AccountsContext $companies,
    ) {}

    public static function releasedKey(int $lineId): string
    {
        return "payroll_line:{$lineId}:released";
    }

    /** The key of one company's voucher when a held salary split between companies is paid. */
    public static function companyReleasedKey(int $lineId, int $companyId): string
    {
        return "payroll_line:{$lineId}:co{$companyId}:released";
    }

    // ------------------------------------------------------------- build --

    /**
     * Build the month's sheet, or build its draft again.
     *
     * @throws DomainRefusal when the month already has an approved or paid sheet
     */
    public function generate(int $year, int $month): PayrollRun
    {
        Gate::authorize('payroll.prepare');

        [$start, $end] = $this->period($year, $month);

        try {
            return DB::transaction(function () use ($year, $month, $start, $end) {
                $run = $this->liveRun($year, $month, lock: true);

                if ($run !== null && ! $run->isDraft()) {
                    throw new DomainRefusal(__('The :month salary sheet is already :status. Reverse it first to build it again.', [
                        'month' => $run->label(), 'status' => __($run->status),
                    ]));
                }

                $typed = [];
                $carried = [];

                if ($run !== null) {
                    $typed = $this->typedAmounts($run);
                    $carried = $this->carriedState($run);
                    // The lines and their amounts cascade with them; the run is a draft.
                    $run->lines()->delete();
                } else {
                    $run = PayrollRun::create([
                        'year' => $year,
                        'month' => $month,
                        'period_start' => $start->toDateString(),
                        'period_end' => $end->toDateString(),
                        'status' => PayrollRun::STATUS_DRAFT,
                    ]);
                }

                $settings = $this->settings->on($end);
                $calendar = $this->calendar($start, $end, $settings);
                $decided = $this->deductionDays($start, $end);
                $manualIds = $this->typableComponentIds();
                $due = $this->advances->dueFor($year, $month);

                foreach ($this->staffOnRoll($start, $end) as $staff) {
                    $structure = $this->structureOn($staff, $end);

                    if ($structure === null) {
                        continue; // Listed by warnings(), never a line.
                    }

                    $days = $this->days($staff, $structure, $settings, $calendar, $start, $end, $decided);
                    $manual = array_intersect_key($typed[$staff->id] ?? [], $manualIds);

                    $this->writeLine($run, $staff, $structure, $settings, $days, $manual, $end, $due[$staff->id]['total'] ?? '0', $carried[$staff->id] ?? []);
                }

                $run->prepared_by = auth()->id();
                $this->retotal($run);

                return $run;
            });
        } catch (UniqueConstraintViolationException) {
            // Two people pressed Generate for the same month at once; the other one won.
            throw new DomainRefusal(__('Someone else has just built this month’s sheet. Open it from the list.'));
        }
    }

    /**
     * Type an amount for a manual component (TDS, a bonus, an arrear) on a
     * draft line, and work the line and the sheet out again. Zero removes a
     * component the structure does not carry.
     */
    public function setManual(PayrollLine $line, int $componentId, string $amount): PayrollLine
    {
        Gate::authorize('payroll.prepare');

        $amount = trim(str_replace([',', '₹', ' '], '', $amount));
        if ($amount === '') {
            $amount = '0';
        }

        if (! is_numeric($amount) || Rupees::cmp($amount, '0') < 0) {
            throw DomainRefusal::forField('amount', __('Type an amount in rupees, zero or more.'));
        }

        return DB::transaction(function () use ($line, $componentId, $amount) {
            $run = PayrollRun::query()->whereKey($line->run_id)->lockForUpdate()->firstOrFail();

            if (! $run->isDraft()) {
                throw new DomainRefusal(__('The :month salary sheet is :status; nothing on it can change. Reverse it to correct it.', [
                    'month' => $run->label(), 'status' => __($run->status),
                ]));
            }

            $component = SalaryComponent::query()->find($componentId);

            if ($component === null || ! $component->is_active || ! $component->isManual() || $component->system_code === SalaryComponent::ADVANCE) {
                throw DomainRefusal::forField('amount', __('Only an amount typed on the sheet (TDS, a bonus, an arrear) can be changed here.'));
            }

            /** @var PayrollLine $line */
            $line = PayrollLine::query()->whereKey($line->id)->firstOrFail();
            /** @var StaffSalaryStructure $structure */
            $structure = StaffSalaryStructure::query()->with('lines')->findOrFail($line->structure_id);

            $manual = $this->typedAmounts($run, $line->id)[$line->staff_id] ?? [];
            $manual = array_intersect_key($manual, $this->typableComponentIds());
            $manual[$componentId] = $amount;

            $onStructure = $structure->lines->contains('component_id', $componentId);
            if (Rupees::isZero($amount) && ! $onStructure) {
                unset($manual[$componentId]);
            }

            $result = $this->workOut($run, $line, $structure, $manual);

            $line->components()->delete();
            $this->fillLine($line, $result);
            $line->save();
            $this->writeComponents($line, $result);

            $this->retotal($run);

            return $line->fresh(['components']) ?? $line;
        });
    }

    // ----------------------------------------------------------- approve --

    /**
     * Lock the sheet and number its payslips. Refused while any day of the
     * month still awaits the principal, or the cuts decided since the sheet
     * was built differ from it - the sheet must be built again first.
     */
    public function approve(PayrollRun $run): PayrollRun
    {
        Gate::authorize('payroll.approve');

        return DB::transaction(function () use ($run) {
            $run = PayrollRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if (! $run->isDraft()) {
                throw new DomainRefusal(__('Only a draft sheet can be approved; the :month sheet is :status.', [
                    'month' => $run->label(), 'status' => __($run->status),
                ]));
            }

            $lines = $run->lines()->orderBy('staff_name')->orderBy('id')->get();

            if ($lines->isEmpty()) {
                throw new DomainRefusal(__('The :month sheet has nobody on it. Give staff a salary structure and build it again.', ['month' => $run->label()]));
            }

            $check = $this->freshness($run, $lines);

            if ($check['pending_days'] !== '0.0') {
                throw new DomainRefusal(__(':days day(s) of :month still await the principal’s decision under Payroll → Deduction approval. Decide them, build the sheet again, then approve.', [
                    'days' => $this->days1($check['pending_days']), 'month' => $run->label(),
                ]));
            }

            if ($check['stale'] !== []) {
                throw new DomainRefusal(__('Deductions were decided after this sheet was built (:names). Build the sheet again, then approve.', [
                    'names' => implode(', ', array_slice($check['stale'], 0, 3)).(count($check['stale']) > 3 ? '…' : ''),
                ]));
            }

            if ($check['salary_changed'] !== []) {
                throw new DomainRefusal(__('Salaries changed since this sheet was made (:names). Build it again, then approve.', [
                    'names' => implode(', ', array_slice($check['salary_changed'], 0, 3)).(count($check['salary_changed']) > 3 ? '…' : ''),
                ]));
            }

            if ($check['advance_changed'] !== []) {
                throw new DomainRefusal(__('Advances changed since this sheet was made (:names). Build it again, then approve.', [
                    'names' => implode(', ', array_slice($check['advance_changed'], 0, 3)).(count($check['advance_changed']) > 3 ? '…' : ''),
                ]));
            }

            $overPaid = $lines->first(fn (PayrollLine $l) => $l->held && $l->pay_now !== null && Rupees::cmp($l->pay_now, $l->net) >= 0);
            if ($overPaid !== null) {
                throw new DomainRefusal(__('The part payment of :name (:part) is not less than their net pay (:net) any more. Change or remove the hold, then approve.', [
                    'name' => $overPaid->staff_name, 'part' => Rupees::money($overPaid->pay_now), 'net' => Rupees::money($overPaid->net),
                ]));
            }

            $negative = $lines->first(fn (PayrollLine $l) => Rupees::cmp($l->net, '0') < 0);
            if ($negative !== null) {
                throw new DomainRefusal(__('The deductions of :name are more than the salary (net :net). Correct the typed amounts before approving.', [
                    'name' => $negative->staff_name, 'net' => Rupees::money($negative->net),
                ]));
            }

            // Status first: from here the lines accept only their payslip number (§16.4).
            $run->fill([
                'status' => PayrollRun::STATUS_APPROVED,
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ])->save();

            $series = self::payslipSeries($run->year, $run->month);

            foreach ($lines as $line) {
                $line->payslip_no = sprintf('%s/%04d', $series, $this->numbers->next($series));
                $line->save();
            }

            // The instalments cut on the sheet now count against the advances.
            $this->advances->recordRecoveries($run);

            return $run;
        });
    }

    // --------------------------------------------------------------- pay --

    /**
     * Record the payment; the voucher is posted after commit (PayrollPaid).
     *
     * Multi-company (plan §5.5): the sheet is cut by each person's split as
     * it stands today, and that split is frozen on the sheet. Booked in one
     * company, $throughLedgerId must be one of that company's cash or bank
     * ledgers; split between companies, each company pays its part from
     * $ledgersByCompany[company id] (falling back to $throughLedgerId when it
     * is that company's), refused per company as field `ledgers.<id>`.
     *
     * @param  array<int, int|string>  $ledgersByCompany
     */
    public function pay(PayrollRun $run, int $throughLedgerId, CarbonInterface|string $paidOn, array $ledgersByCompany = []): PayrollRun
    {
        Gate::authorize('payroll.pay');

        $paidOn = CarbonImmutable::parse($paidOn)->startOfDay();

        return DB::transaction(function () use ($run, $throughLedgerId, $paidOn, $ledgersByCompany) {
            $run = PayrollRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($run->status !== PayrollRun::STATUS_APPROVED) {
                throw new DomainRefusal(__('Only an approved sheet can be paid; the :month sheet is :status.', [
                    'month' => $run->label(), 'status' => __($run->status),
                ]));
            }

            $parts = $this->split->parts($run, $this->split->liveShares($run));
            $default = $this->companies->defaultCompanyId();
            $only = count($parts) <= 1 ? (int) (array_key_first($parts) ?? $default) : null;

            /** @var array<int, Ledger> $paidFrom company id => ledger */
            $paidFrom = [];

            if ($only !== null) {
                $paidFrom[$only] = $this->staffCompanies->cashBankLedger($only, $throughLedgerId)
                    ?? throw DomainRefusal::forField('ledger_id', __('Choose the cash or bank account the salary was paid from.'));
            } else {
                foreach (array_keys($parts) as $company) {
                    $paidFrom[$company] = $this->staffCompanies->cashBankLedger($company, $ledgersByCompany[$company] ?? $throughLedgerId)
                        ?? throw DomainRefusal::forField("ledgers.{$company}", __('Choose the cash or bank account :company paid its part from.', ['company' => $this->staffCompanies->companyName($company)]));
                }
            }

            $ledger = reset($paidFrom);

            if ($paidOn->lt($run->period_start)) {
                throw DomainRefusal::forField('paid_on', __('The :month salary cannot be paid before :date.', [
                    'month' => $run->label(), 'date' => $run->period_start->format('d/m/Y'),
                ]));
            }

            if ($paidOn->gt(now()->startOfDay())) {
                throw DomainRefusal::forField('paid_on', __('Record the payment on the day it is made, not ahead of it.'));
            }

            $run->fill([
                'status' => PayrollRun::STATUS_PAID,
                'paid_by' => auth()->id(),
                'paid_at' => now(),
                'paid_on' => $paidOn->toDateString(),
                'paid_through_ledger_id' => $ledger->id,
            ])->save();

            // A sheet wholly in the default company stays as it always was:
            // no frozen split, one voucher, the old key.
            if ($only === null || $only !== $default) {
                $this->split->freeze($run);
            }

            if ($only === null) {
                foreach ($parts as $company => $part) {
                    PayrollCompanyPayment::query()->create([
                        'source_type' => PayrollCompanyPayment::RUN,
                        'source_id' => $run->id,
                        'company_id' => $company,
                        'through_ledger_id' => $paidFrom[$company]->id,
                        'amount' => Rupees::money(Rupees::sub($part['total_net'], $part['held_net'])),
                    ]);
                }
            }

            event(PayrollPaid::fromRun($run));

            return $run;
        });
    }

    // ----------------------------------------------------------- reverse --

    /** Undo an approved or paid sheet. The month can then be built again. */
    public function reverse(PayrollRun $run, string $reason): PayrollRun
    {
        Gate::authorize('payroll.approve');

        $reason = trim($reason);
        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why the sheet is being reversed.'));
        }

        return DB::transaction(function () use ($run, $reason) {
            $run = PayrollRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if (! in_array($run->status, [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID], true)) {
                throw new DomainRefusal($run->isDraft()
                    ? __('A draft is not reversed; build it again or change it.')
                    : __('The :month sheet is already reversed.', ['month' => $run->label()]));
            }

            $wasPaid = $run->status === PayrollRun::STATUS_PAID;

            $run->fill([
                'status' => PayrollRun::STATUS_REVERSED,
                'reversed_by' => auth()->id(),
                'reversed_at' => now(),
                'reversal_reason' => mb_substr($reason, 0, 255),
            ])->save();

            // The instalments it recovered are owed again.
            $this->advances->reverseRecoveries($run);

            if ($wasPaid) {
                event(PayrollReversed::fromRun($run));
            }

            return $run;
        });
    }

    // ------------------------------------------------------ hold, hours --

    /**
     * Type the hours worked on a draft line of somebody paid by the hour,
     * and work the line and the sheet out again.
     */
    public function setHours(PayrollLine $line, string $hours): PayrollLine
    {
        Gate::authorize('payroll.prepare');

        $hours = trim(str_replace(',', '', $hours));
        if ($hours === '') {
            $hours = '0';
        }

        if (! preg_match('/^\d{1,3}(\.\d{1,2})?$/', $hours) || Rupees::cmp($hours, '744') > 0) {
            throw DomainRefusal::forField('hours', __('Type the hours worked, from 0 to 744, like 42.5.'));
        }

        return DB::transaction(function () use ($line, $hours) {
            $run = PayrollRun::query()->whereKey($line->run_id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($run);

            /** @var PayrollLine $line */
            $line = PayrollLine::query()->whereKey($line->id)->firstOrFail();
            /** @var StaffSalaryStructure $structure */
            $structure = StaffSalaryStructure::query()->with('lines')->findOrFail($line->structure_id);

            if (! $structure->isHourly()) {
                throw DomainRefusal::forField('hours', __(':name is paid by the month, not by the hour.', ['name' => $line->staff_name]));
            }

            $line->hours = Rupees::money($hours);
            $manual = array_intersect_key($this->typedAmounts($run, $line->id)[$line->staff_id] ?? [], $this->typableComponentIds());
            $result = $this->workOut($run, $line, $structure, $manual);

            $line->components()->delete();
            $this->fillLine($line, $result);
            $line->save();
            $this->writeComponents($line, $result);

            $this->retotal($run);

            return $line->fresh(['components']) ?? $line;
        });
    }

    /**
     * Hold a line of a draft or approved sheet: none of its net goes out with
     * the sheet, or - with $payNow - only that part. What is held stays in
     * salary payable until release().
     */
    public function hold(PayrollLine $line, string $reason, ?string $payNow = null): PayrollLine
    {
        Gate::authorize('payroll.pay');

        $reason = trim($reason);
        if ($reason === '') {
            throw DomainRefusal::forField('hold_reason', __('Say why the salary is held.'));
        }

        $payNow = $payNow === null ? '' : trim(str_replace([',', '₹', ' '], '', $payNow));

        if ($payNow !== '' && ! preg_match('/^\d+(\.\d{1,2})?$/', $payNow)) {
            throw DomainRefusal::forField('pay_now', __('Type the part paid now in rupees, like 10000.'));
        }

        return DB::transaction(function () use ($line, $reason, $payNow) {
            $run = PayrollRun::query()->whereKey($line->run_id)->lockForUpdate()->firstOrFail();
            $this->assertHoldable($run);

            /** @var PayrollLine $line */
            $line = PayrollLine::query()->whereKey($line->id)->firstOrFail();

            if (Rupees::cmp($line->net, '0') <= 0) {
                throw new DomainRefusal(__(':name has no net pay this month; there is nothing to hold.', ['name' => $line->staff_name]));
            }

            $part = $payNow === '' || Rupees::isZero($payNow) ? null : Rupees::money($payNow);

            if ($part !== null && Rupees::cmp($part, $line->net) >= 0) {
                throw DomainRefusal::forField('pay_now', __('The part paid now must be less than the net pay of :net. To pay it all, do not hold the salary.', ['net' => Rupees::money($line->net)]));
            }

            $line->fill([
                'held' => true,
                'pay_now' => $part,
                'hold_reason' => mb_substr($reason, 0, 255),
                'held_by' => auth()->id(),
                'held_at' => now(),
            ])->save();

            return $line;
        });
    }

    /** Take a hold off before the sheet is paid: the whole net goes with the sheet again. */
    public function unhold(PayrollLine $line): PayrollLine
    {
        Gate::authorize('payroll.pay');

        return DB::transaction(function () use ($line) {
            $run = PayrollRun::query()->whereKey($line->run_id)->lockForUpdate()->firstOrFail();
            $this->assertHoldable($run);

            /** @var PayrollLine $line */
            $line = PayrollLine::query()->whereKey($line->id)->firstOrFail();

            $line->fill(['held' => false, 'pay_now' => null, 'hold_reason' => null, 'held_by' => null, 'held_at' => null])->save();

            return $line;
        });
    }

    /**
     * Pay what was held on a paid sheet - the whole hold, or the rest of a
     * part payment: PV Dr salary_payable / Cr the cash or bank, posted now.
     * If accounts refuse it (a locked month), nothing is recorded.
     */
    /**
     * Multi-company: a held salary split between companies is paid by each
     * company from its own cash or bank ($ledgersByCompany, as in pay()) -
     * one voucher per company, keyed companyReleasedKey().
     *
     * @param  array<int, int|string>  $ledgersByCompany
     */
    public function release(PayrollLine $line, int $throughLedgerId, CarbonInterface|string $paidOn, array $ledgersByCompany = []): PayrollLine
    {
        Gate::authorize('payroll.pay');

        $paidOn = CarbonImmutable::parse($paidOn)->startOfDay();

        return DB::transaction(function () use ($line, $throughLedgerId, $paidOn, $ledgersByCompany) {
            $run = PayrollRun::query()->whereKey($line->run_id)->lockForUpdate()->firstOrFail();

            if ($run->status !== PayrollRun::STATUS_PAID) {
                throw new DomainRefusal(__('What is held is paid after the sheet itself is paid; the :month sheet is :status.', [
                    'month' => $run->label(), 'status' => __($run->status),
                ]));
            }

            /** @var PayrollLine $line */
            $line = PayrollLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();

            if (! $line->held || $line->released_at !== null) {
                throw new DomainRefusal($line->released_at !== null
                    ? __('The held salary of :name was already paid on :date.', ['name' => $line->staff_name, 'date' => $line->release_paid_on?->format('d/m/Y')])
                    : __('The salary of :name is not held.', ['name' => $line->staff_name]));
            }

            if ($run->voucher_id === null) {
                throw new DomainRefusal(__('The :month salary voucher is not in accounts yet, so the held amount is not in salary payable. Post it first (payroll:post-accounts).', ['month' => $run->label()]));
            }

            $owed = $line->owed();

            if (Rupees::cmp($owed, '0') <= 0) {
                throw new DomainRefusal(__('Nothing is held for :name.', ['name' => $line->staff_name]));
            }

            $held = $this->heldByCompany($run, $line);
            $split = count($held) > 1;

            /** @var array<int, Ledger> $paidFrom company id => ledger */
            $paidFrom = [];
            foreach (array_keys($held) as $company) {
                $paidFrom[$company] = $this->staffCompanies->cashBankLedger($company, $split ? ($ledgersByCompany[$company] ?? $throughLedgerId) : $throughLedgerId)
                    ?? throw ($split
                        ? DomainRefusal::forField("ledgers.{$company}", __('Choose the cash or bank account :company paid its part from.', ['company' => $this->staffCompanies->companyName($company)]))
                        : DomainRefusal::forField('ledger_id', __('Choose the cash or bank account the salary was paid from.')));
            }

            if ($run->paid_on !== null && $paidOn->lt($run->paid_on)) {
                throw DomainRefusal::forField('paid_on', __('The held salary cannot be paid before the sheet was paid (:date).', ['date' => $run->paid_on->format('d/m/Y')]));
            }

            if ($paidOn->gt(now()->startOfDay())) {
                throw DomainRefusal::forField('paid_on', __('Record the payment on the day it is made, not ahead of it.'));
            }

            $first = null;
            $ledger = reset($paidFrom);

            foreach ($held as $company => $amount) {
                $from = $paidFrom[$company];
                $voucher = $this->companies->forCompany($company, fn () => $this->posting->post([
                    'type' => Voucher::PAYMENT,
                    'voucher_date' => $paidOn->toDateString(),
                    'narration' => mb_substr(__('Held salary of :name for :month paid', ['name' => $line->staff_name, 'month' => $run->label()]), 0, 500),
                    'source_key' => $split ? self::companyReleasedKey($line->id, $company) : self::releasedKey($line->id),
                    'source_type' => 'payroll_line',
                    'source_id' => $line->id,
                ], [
                    ['ledger' => 'salary_payable', 'debit' => $amount, 'narration' => mb_substr(__('Held salary - :name', ['name' => $line->staff_name]), 0, 200)],
                    ['ledger_id' => $from->id, 'credit' => $amount, 'narration' => __('Held salary paid')],
                ]));
                $first ??= $voucher;

                if ($split) {
                    PayrollCompanyPayment::query()->create([
                        'source_type' => PayrollCompanyPayment::RELEASE,
                        'source_id' => $line->id,
                        'company_id' => $company,
                        'through_ledger_id' => $from->id,
                        'amount' => $amount,
                        'voucher_id' => $voucher->id,
                    ]);
                }
            }

            /** @var Voucher $voucher */
            $voucher = $first;

            $line->fill([
                'released_at' => now(),
                'released_by' => auth()->id(),
                'release_paid_on' => $paidOn->toDateString(),
                'release_through_ledger_id' => $ledger->id,
                'release_voucher_id' => $voucher->id,
            ])->save();

            return $line;
        });
    }

    /**
     * What is held of a line, per company: from the sheet's frozen split, or
     * all of it in the default company (a sheet paid before multi-company,
     * or one wholly in the default company).
     *
     * @return array<int, string> company id => amount, only companies with something held
     */
    public function heldByCompany(PayrollRun $run, PayrollLine $line): array
    {
        if (! $this->split->isFrozen($run)) {
            return [$this->companies->defaultCompanyId() => $line->owed()];
        }

        $out = [];
        foreach ($this->split->parts($run) as $company => $part) {
            $amount = $part['lines'][(int) $line->id]['held'] ?? '0.00';
            if (Rupees::cmp($amount, '0') > 0) {
                $out[$company] = $amount;
            }
        }

        return $out === [] ? [$this->companies->defaultCompanyId() => $line->owed()] : $out;
    }

    /**
     * The companies paying an approved sheet and what each pays now (net less
     * what is held), for the pay drawer - one row in a school with one
     * company. Empty when the split cannot be made (the refusal comes on Pay).
     *
     * @return list<array{company_id: int, name: string, amount: string}>
     */
    public function payingCompanies(PayrollRun $run): array
    {
        try {
            $parts = $this->split->parts($run, $run->status === PayrollRun::STATUS_PAID ? null : $this->split->liveShares($run));
        } catch (DomainRefusal) {
            return [];
        }

        $out = [];
        foreach ($parts as $company => $part) {
            $out[] = [
                'company_id' => (int) $company,
                'name' => $this->staffCompanies->companyName((int) $company),
                'amount' => Rupees::money(Rupees::sub($part['total_net'], $part['held_net'])),
            ];
        }

        return $out;
    }

    /**
     * The companies a held salary is paid from, and how much each.
     *
     * @return list<array{company_id: int, name: string, amount: string}>
     */
    public function releaseCompanies(PayrollLine $line): array
    {
        $run = PayrollRun::query()->findOrFail($line->run_id);
        $out = [];

        foreach ($this->heldByCompany($run, $line) as $company => $amount) {
            $out[] = ['company_id' => $company, 'name' => $this->staffCompanies->companyName($company), 'amount' => $amount];
        }

        return $out;
    }

    /**
     * Where a paid sheet's money came from, per company - the payment rows
     * of a split sheet, else its one ledger.
     *
     * @return list<array{company_id: int|null, name: string|null, ledger_id: int}>
     */
    public function paidFrom(PayrollRun $run): array
    {
        $rows = PayrollCompanyPayment::query()->where('source_type', PayrollCompanyPayment::RUN)->where('source_id', $run->id)->orderBy('id')->get();

        if ($rows->isEmpty()) {
            return $run->paid_through_ledger_id !== null ? [['company_id' => null, 'name' => null, 'ledger_id' => (int) $run->paid_through_ledger_id]] : [];
        }

        return $rows->map(fn (PayrollCompanyPayment $r) => [
            'company_id' => (int) $r->company_id,
            'name' => $this->staffCompanies->companyName((int) $r->company_id),
            'ledger_id' => (int) $r->through_ledger_id,
        ])->values()->all();
    }

    // ------------------------------------------------------------- reads --

    /** The month's sheet that is not reversed, if any. */
    public function liveRun(int $year, int $month, bool $lock = false): ?PayrollRun
    {
        return PayrollRun::query()
            ->where('year', $year)
            ->where('month', $month)
            ->where('status', '!=', PayrollRun::STATUS_REVERSED)
            ->when($lock, fn (Builder $q) => $q->lockForUpdate())
            ->first();
    }

    /**
     * What the person preparing the month should know before (or after)
     * building it: staff on the roll with no salary structure (they get no
     * line), days still awaiting the principal, and - for a draft - lines
     * whose cuts have been decided differently, or whose salary changed,
     * since it was built.
     *
     * @return array{without_structure: list<string>, pending_days: string, pending_staff: int, stale: list<string>, salary_changed: list<string>, advance_changed: list<string>}
     */
    public function warnings(int $year, int $month, ?PayrollRun $run = null): array
    {
        [$start, $end] = $this->period($year, $month);

        $structured = StaffSalaryStructure::query()
            ->whereDate('effective_from', '<=', $end->toDateString())
            ->distinct()
            ->pluck('staff_id')
            ->flip();

        $without = [];
        foreach ($this->staffOnRoll($start, $end) as $staff) {
            if (! $structured->has($staff->id)) {
                $without[] = $staff->fullName();
            }
        }

        $pending = PayrollDeduction::query()->live()
            ->where('status', PayrollDeduction::STATUS_PENDING)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('COUNT(DISTINCT staff_id) as people, COALESCE(SUM(days), 0) as days')
            ->first();

        $stale = [];
        $changed = [];
        $advanceChanged = [];
        if ($run !== null && $run->isDraft()) {
            $check = $this->freshness($run, $run->lines()->get());
            $stale = $check['stale'];
            $changed = $check['salary_changed'];
            $advanceChanged = $check['advance_changed'];
        }

        return [
            'without_structure' => $without,
            'pending_days' => number_format((float) ($pending->days ?? 0), 1, '.', ''),
            'pending_staff' => (int) ($pending->people ?? 0),
            'stale' => $stale,
            'salary_changed' => $changed,
            'advance_changed' => $advanceChanged,
        ];
    }

    /** "PS/2026-27": the payslip series of the financial year (April-March) the month falls in. */
    public static function payslipSeries(int $year, int $month): string
    {
        $from = $month >= 4 ? $year : $year - 1;

        return sprintf('%s/%d-%02d', self::PAYSLIP_SERIES, $from, ($from + 1) % 100);
    }

    // ----------------------------------------------------------- helpers --

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function period(int $year, int $month): array
    {
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            throw DomainRefusal::forField('month', __('Choose a month to build the sheet for.'));
        }

        $start = CarbonImmutable::create($year, $month, 1)->startOfDay();

        return [$start, $start->endOfMonth()->startOfDay()];
    }

    /**
     * Everybody on the roll for some day of the month: joined by its end,
     * not left before its start, and still active unless a leaving date says
     * they were here (§5.6).
     *
     * @return Collection<int, Staff>
     */
    private function staffOnRoll(CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        return Staff::query()
            ->whereDate('joined_on', '<=', $end->toDateString())
            ->where(function (Builder $q) use ($start) {
                $q->where(fn (Builder $w) => $w->whereNull('left_on')->whereIn('status', self::ON_ROLL))
                    ->orWhereDate('left_on', '>=', $start->toDateString());
            })
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get();
    }

    /** The structure version in force on $on: the latest effective on or before it. */
    private function structureOn(Staff $staff, CarbonInterface $on): ?StaffSalaryStructure
    {
        return StaffSalaryStructure::query()
            ->where('staff_id', $staff->id)
            ->whereDate('effective_from', '<=', $on->toDateString())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->with('lines')
            ->first();
    }

    /**
     * The month's day count by the settings' basis, and the days that are
     * not working days (Sundays and staff holidays) for the working basis.
     *
     * @return array{basis: string, days: string, off: array<string, true>}
     */
    private function calendar(CarbonImmutable $start, CarbonImmutable $end, PayrollSetting $settings): array
    {
        $basis = (string) $settings->day_basis;
        $off = [];

        if ($basis === PayrollSetting::DAY_BASIS_WORKING) {
            $holidays = Holiday::query()
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->whereIn('applies_to', [Holiday::APPLIES_STAFF, Holiday::APPLIES_BOTH])
                ->pluck('date');

            foreach ($holidays as $date) {
                $off[CarbonImmutable::parse($date)->toDateString()] = true;
            }

            for ($d = $start; $d->lte($end); $d = $d->addDay()) {
                if ($d->isSunday()) {
                    $off[$d->toDateString()] = true;
                }
            }
        }

        $days = match ($basis) {
            PayrollSetting::DAY_BASIS_FIXED_30 => 30,
            PayrollSetting::DAY_BASIS_WORKING => $start->daysInMonth - count($off),
            default => $start->daysInMonth,
        };

        if ($days <= 0) {
            throw new DomainRefusal(__('This month has no working days for staff. Check the holiday list, or count days another way in the payroll settings.'));
        }

        return ['basis' => $basis, 'days' => $days.'.0', 'off' => $off];
    }

    /**
     * The decided and the pending days of the month by staff member.
     *
     * @return array<int, array{deduct: string, pending: string}>
     */
    private function deductionDays(CarbonImmutable $start, CarbonImmutable $end, ?array $staffIds = null): array
    {
        $rows = PayrollDeduction::query()->live()
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->whereIn('status', [PayrollDeduction::STATUS_DEDUCT, PayrollDeduction::STATUS_PENDING])
            ->when($staffIds !== null, fn (Builder $q) => $q->whereIn('staff_id', $staffIds))
            ->groupBy('staff_id', 'status')
            ->selectRaw('staff_id, status, SUM(days) as total')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row->getAttribute('staff_id');
            $out[$id] ??= ['deduct' => '0.0', 'pending' => '0.0'];
            $key = $row->getAttribute('status') === PayrollDeduction::STATUS_DEDUCT ? 'deduct' : 'pending';
            $out[$id][$key] = bcadd($out[$id][$key], (string) $row->getAttribute('total'), 1);
        }

        return $out;
    }

    /**
     * One person's days for the month.
     *
     * @param  array{basis: string, days: string, off: array<string, true>}  $calendar
     * @param  array<int, array{deduct: string, pending: string}>  $decided
     * @return array{days_in_month: string, eligible: string, lop: string, pending: string, payable: string}
     */
    private function days(Staff $staff, StaffSalaryStructure $structure, PayrollSetting $settings, array $calendar, CarbonImmutable $start, CarbonImmutable $end, array $decided): array
    {
        $from = $staff->joined_on !== null && $staff->joined_on->gt($start) ? CarbonImmutable::parse($staff->joined_on)->startOfDay() : $start;
        $to = $staff->left_on !== null && $staff->left_on->lt($end) ? CarbonImmutable::parse($staff->left_on)->startOfDay() : $end;

        $onRoll = $from->lte($to) ? (int) $from->diffInDays($to) + 1 : 0;

        $eligible = match ($calendar['basis']) {
            PayrollSetting::DAY_BASIS_FIXED_30 => max(0, 30 - ($start->daysInMonth - $onRoll)),
            PayrollSetting::DAY_BASIS_WORKING => $this->workingDaysBetween($from, $to, $calendar['off']),
            default => $onRoll,
        };
        $eligible = $eligible.'.0';

        // Hourly pay is for the hours typed; days are shown, never cut.
        $cuts = (bool) $settings->attendance_deduction && $structure->attendance_deduction && ! $structure->isHourly();

        $lop = $cuts ? ($decided[$staff->id]['deduct'] ?? '0.0') : '0.0';
        $pending = $cuts ? ($decided[$staff->id]['pending'] ?? '0.0') : '0.0';

        if (bccomp($lop, $eligible, 1) > 0) {
            $lop = $eligible;
        }

        return [
            'days_in_month' => $calendar['days'],
            'eligible' => $eligible,
            'lop' => $lop,
            'pending' => $pending,
            'payable' => bcsub($eligible, $lop, 1),
        ];
    }

    /** @param  array<string, true>  $off */
    private function workingDaysBetween(CarbonImmutable $from, CarbonImmutable $to, array $off): int
    {
        $n = 0;
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            if (! isset($off[$d->toDateString()])) {
                $n++;
            }
        }

        return $n;
    }

    private function ratio(string $payable, string $daysInMonth): string
    {
        if (bccomp($daysInMonth, '0', 1) <= 0) {
            return '0';
        }

        $ratio = bcdiv($payable, $daysInMonth, 6);

        return bccomp($ratio, '1', 6) > 0 ? '1' : $ratio;
    }

    /**
     * @param  array{days_in_month: string, eligible: string, lop: string, pending: string, payable: string}  $days
     * @param  array<int, string>  $manual
     * @param  array<string, mixed>  $carried  hours and hold of the line this one replaces (carriedState)
     */
    private function writeLine(PayrollRun $run, Staff $staff, StaffSalaryStructure $structure, PayrollSetting $settings, array $days, array $manual, CarbonImmutable $end, string $advanceDue, array $carried): PayrollLine
    {
        $hours = $structure->isHourly() ? ($carried['hours'] ?? null) : null;
        $result = $this->work($structure, $settings, $this->ratio($days['payable'], $days['days_in_month']), $manual, $end, $hours, $advanceDue);

        $line = new PayrollLine([
            'run_id' => $run->id,
            'staff_id' => $staff->id,
            'structure_id' => $structure->id,
            'is_teaching' => (bool) $staff->is_teaching,
            'staff_name' => mb_substr($staff->fullName(), 0, 160),
            'employee_code' => $staff->employee_code,
            'designation' => ($d = $staff->lookupLabel('designation_code')) !== null ? mb_substr($d, 0, 80) : null,
            'department' => ($d = $staff->lookupLabel('department_code')) !== null ? mb_substr($d, 0, 80) : null,
            'pf_uan' => $staff->pf_uan,
            'esi_number' => $staff->esi_number,
            // The bank's id, not its name: the line shows whatever the list
            // calls that bank now (owner, 2026-10-11).
            'bank_id' => $staff->getAttributes()['bank_id'] ?? null,
            'bank_account_no' => $staff->bank_account_no,
            'bank_ifsc' => $staff->bank_ifsc,
            'days_in_month' => $days['days_in_month'],
            'eligible_days' => $days['eligible'],
            'lop_days' => $days['lop'],
            'pending_days' => $days['pending'],
            'payable_days' => $days['payable'],
            'hours' => $structure->isHourly() ? Rupees::money($hours ?? '0') : null,
        ]);

        // A hold made on the draft survives building it again.
        if (! empty($carried['held'])) {
            $line->fill(array_intersect_key($carried, array_flip(PayrollLine::HOLD_COLUMNS)));
        }

        $this->fillLine($line, $result);
        $line->save();
        $this->writeComponents($line, $result);

        return $line;
    }

    /** @param  array<string, mixed>  $result  SalaryCalculator::compute() */
    private function fillLine(PayrollLine $line, array $result): void
    {
        $line->fill([
            'gross_full' => $result['gross_full'],
            'gross_earned' => $result['gross_earned'],
            'total_deductions' => $result['deductions'],
            'net' => $result['net'],
            'employer_pf' => $result['employer_pf'],
            'employer_esi' => $result['employer_esi'],
        ]);
    }

    /** @param  array<string, mixed>  $result  SalaryCalculator::compute() */
    private function writeComponents(PayrollLine $line, array $result): void
    {
        foreach ($result['lines'] as $c) {
            PayrollLineComponent::create([
                'line_id' => $line->id,
                'component_id' => $c['component_id'],
                'name' => mb_substr($c['name'], 0, 80),
                'short_name' => $c['short_name'],
                'kind' => $c['kind'],
                'system_code' => $c['system_code'],
                'full_amount' => $c['full'],
                'amount' => $c['amount'],
                'is_manual' => $c['is_manual'],
                'sort_order' => $c['sort_order'],
            ]);
        }
    }

    /** The run's totals: sums of its lines, which are sums of rounded components. */
    private function retotal(PayrollRun $run): void
    {
        $t = PayrollLine::query()->where('run_id', $run->id)
            ->selectRaw('COALESCE(SUM(gross_earned),0) g, COALESCE(SUM(total_deductions),0) d, COALESCE(SUM(net),0) n, COALESCE(SUM(employer_pf),0) pf, COALESCE(SUM(employer_esi),0) esi')
            ->first();

        $run->fill([
            'total_gross' => Rupees::money($t?->getAttribute('g') ?? 0),
            'total_deductions' => Rupees::money($t?->getAttribute('d') ?? 0),
            'total_net' => Rupees::money($t?->getAttribute('n') ?? 0),
            'total_employer_pf' => Rupees::money($t?->getAttribute('pf') ?? 0),
            'total_employer_esi' => Rupees::money($t?->getAttribute('esi') ?? 0),
        ])->save();
    }

    /**
     * Amounts typed on the sheet, by staff member and component, to carry
     * across a rebuild. The advance recovery is the advances module's, not
     * typed (Phase 2).
     *
     * @return array<int, array<int, string>>
     */
    private function typedAmounts(PayrollRun $run, ?int $lineId = null): array
    {
        $rows = PayrollLineComponent::query()
            ->join('payroll_lines', 'payroll_lines.id', '=', 'payroll_line_components.line_id')
            ->where('payroll_lines.run_id', $run->id)
            ->when($lineId !== null, fn (Builder $q) => $q->where('payroll_lines.id', $lineId))
            ->where('payroll_line_components.is_manual', true)
            ->where(fn (Builder $q) => $q->whereNull('payroll_line_components.system_code')->orWhere('payroll_line_components.system_code', '!=', SalaryComponent::ADVANCE))
            ->get(['payroll_lines.staff_id as staff_id', 'payroll_line_components.component_id as component_id', 'payroll_line_components.amount as amount']);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->getAttribute('staff_id')][(int) $row->getAttribute('component_id')] = (string) $row->getAttribute('amount');
        }

        return $out;
    }

    /** @return array<int, true> active components typed on the sheet, ADVANCE aside */
    private function typableComponentIds(): array
    {
        return SalaryComponent::query()->active()->get()
            ->filter(fn (SalaryComponent $c) => $c->isManual() && $c->system_code !== SalaryComponent::ADVANCE)
            ->mapWithKeys(fn (SalaryComponent $c) => [(int) $c->id => true])
            ->all();
    }

    /** @return Collection<int, SalaryComponent> the components an accountant may type on a draft line */
    public function typableComponents(): Collection
    {
        return SalaryComponent::query()->active()->ordered()->get()
            ->filter(fn (SalaryComponent $c) => $c->isManual() && $c->system_code !== SalaryComponent::ADVANCE)
            ->values();
    }

    /**
     * Whether the sheet still matches the decisions: the days still pending
     * across its people, and the lines whose approved cut has changed since.
     *
     * @param  Collection<int, PayrollLine>  $lines
     * @return array{pending_days: string, stale: list<string>, salary_changed: list<string>, advance_changed: list<string>}
     */
    private function freshness(PayrollRun $run, Collection $lines): array
    {
        [$start, $end] = $this->period($run->year, $run->month);
        $settings = $this->settings->on($end);
        $decided = $this->deductionDays($start, $end, $lines->pluck('staff_id')->all());
        $cutting = StaffSalaryStructure::query()->whereIn('id', $lines->pluck('structure_id')->unique()->all())->get(['id', 'attendance_deduction', 'pay_basis'])
            ->mapWithKeys(fn (StaffSalaryStructure $s) => [$s->id => $s->attendance_deduction && ! $s->isHourly()]);
        $due = $this->advances->dueFor($run->year, $run->month, $lines->pluck('staff_id')->all());
        $advanceId = $this->advanceComponentId();
        $cutNow = PayrollLineComponent::query()->whereIn('line_id', $lines->pluck('id')->all())
            ->where('system_code', SalaryComponent::ADVANCE)->pluck('amount', 'line_id');
        $advanceChanged = [];

        $pending = '0.0';
        $stale = [];
        $changed = [];

        // A salary saved again on the same date keeps its id (SalarySetupService
        // replaces the version in place), so the id alone does not show it:
        // compare when the version and its lines were last written with when
        // the line was worked out. A newer version from a later date is a
        // different structure in force on the month's last day.
        $structureIds = $lines->pluck('structure_id')->unique()->values()->all();
        $written = StaffSalaryStructure::query()->whereIn('id', $structureIds)->pluck('updated_at', 'id');
        $lineWritten = StaffSalaryStructureLine::query()->whereIn('structure_id', $structureIds)
            ->groupBy('structure_id')
            ->selectRaw('structure_id, MAX(GREATEST(COALESCE(updated_at, created_at), created_at)) as stamp')
            ->pluck('stamp', 'structure_id');
        $inForce = StaffSalaryStructure::query()
            ->whereIn('staff_id', $lines->pluck('staff_id')->all())
            ->whereDate('effective_from', '<=', $end->toDateString())
            ->orderBy('effective_from')->orderBy('id')
            ->get(['id', 'staff_id'])
            ->pluck('id', 'staff_id'); // the last per staff wins: the latest version

        foreach ($lines as $line) {
            $made = $line->created_at;
            $structureAt = $written[$line->structure_id] ?? null;
            $linesAt = isset($lineWritten[$line->structure_id]) ? Carbon::parse($lineWritten[$line->structure_id]) : null;

            if ((int) ($inForce[$line->staff_id] ?? 0) !== (int) $line->structure_id
                || ($made !== null && $structureAt !== null && $structureAt->gt($made))
                || ($made !== null && $linesAt !== null && $linesAt->gt($made))) {
                $changed[] = $line->staff_name;
            }

            $cuts = (bool) $settings->attendance_deduction && (bool) ($cutting[$line->structure_id] ?? true);
            $nowPending = $cuts ? ($decided[$line->staff_id]['pending'] ?? '0.0') : '0.0';
            $nowLop = $cuts ? ($decided[$line->staff_id]['deduct'] ?? '0.0') : '0.0';

            if (bccomp($nowLop, (string) $line->eligible_days, 1) > 0) {
                $nowLop = (string) $line->eligible_days;
            }

            $pending = bcadd($pending, $nowPending, 1);

            // The instalment the sheet would cut today: what the advances ask, no more than the net allows.
            $cut = Rupees::money($cutNow[$line->id] ?? '0');
            $expected = $advanceId === null ? '0.00' : Rupees::min(Rupees::round($due[$line->staff_id]['total'] ?? '0'), Rupees::max('0', Rupees::add($line->net, $cut)));
            if (Rupees::cmp($expected, $cut) !== 0) {
                $advanceChanged[] = $line->staff_name;
            }

            if (bccomp($nowLop, (string) $line->lop_days, 1) !== 0 || bccomp($nowPending, (string) $line->pending_days, 1) !== 0) {
                $stale[] = $line->staff_name;
            }
        }

        return ['pending_days' => $pending, 'stale' => $stale, 'salary_changed' => $changed, 'advance_changed' => $advanceChanged];
    }

    /**
     * SalaryCalculator::compute(), and the month's advance instalment: no
     * more than the net allows, so a recovery never pushes pay below zero.
     *
     * @param  array<int, string>  $manual  typed amounts; any ADVANCE in it is ignored
     * @return array<string, mixed>
     */
    private function work(StaffSalaryStructure $structure, PayrollSetting $settings, string $ratio, array $manual, CarbonInterface $on, ?string $hours, string $advanceDue): array
    {
        $advanceId = $this->advanceComponentId();

        if ($advanceId !== null) {
            unset($manual[$advanceId]);
        }

        $result = $this->calculator->compute($structure, $settings, $ratio, $manual, $on, $hours);

        if ($advanceId === null || Rupees::cmp($advanceDue, '0') <= 0) {
            return $result;
        }

        $cut = Rupees::min(Rupees::round($advanceDue), Rupees::max('0', $result['net']));

        if (Rupees::cmp($cut, '0') <= 0) {
            return $result;
        }

        $manual[$advanceId] = $cut;

        return $this->calculator->compute($structure, $settings, $ratio, $manual, $on, $hours);
    }

    /**
     * A draft line worked out again from its days, hours, typed amounts and
     * the month's advance instalment.
     *
     * @param  array<int, string>  $manual
     * @return array<string, mixed>
     */
    private function workOut(PayrollRun $run, PayrollLine $line, StaffSalaryStructure $structure, array $manual): array
    {
        $due = $this->advances->dueFor($run->year, $run->month, [$line->staff_id])[$line->staff_id]['total'] ?? '0';

        return $this->work(
            $structure,
            $this->settings->on($run->period_end),
            $this->ratio((string) $line->payable_days, (string) $line->days_in_month),
            $manual,
            $run->period_end,
            $line->hours !== null ? (string) $line->hours : null,
            $due,
        );
    }

    /**
     * What a draft's lines carry across a rebuild besides typed amounts: the
     * hours and the hold, by staff member.
     *
     * @return array<int, array<string, mixed>>
     */
    private function carriedState(PayrollRun $run): array
    {
        $out = [];

        foreach ($run->lines()->get(['staff_id', 'hours', 'held', 'pay_now', 'hold_reason', 'held_by', 'held_at']) as $line) {
            $out[$line->staff_id] = [
                'hours' => $line->hours !== null ? (string) $line->hours : null,
                'held' => $line->held,
                'pay_now' => $line->pay_now,
                'hold_reason' => $line->hold_reason,
                'held_by' => $line->held_by,
                'held_at' => $line->held_at,
            ];
        }

        return $out;
    }

    /** The switched-on ADVANCE component, if the school has one. */
    private function advanceComponentId(): ?int
    {
        $id = SalaryComponent::query()->active()->where('system_code', SalaryComponent::ADVANCE)->value('id');

        return $id === null ? null : (int) $id;
    }

    private function assertDraft(PayrollRun $run): void
    {
        if (! $run->isDraft()) {
            throw new DomainRefusal(__('The :month salary sheet is :status; nothing on it can change. Reverse it to correct it.', [
                'month' => $run->label(), 'status' => __($run->status),
            ]));
        }
    }

    private function assertHoldable(PayrollRun $run): void
    {
        if (! in_array($run->status, [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_APPROVED], true)) {
            throw new DomainRefusal(__('A salary is held before the sheet is paid; the :month sheet is :status.', [
                'month' => $run->label(), 'status' => __($run->status),
            ]));
        }
    }

    private function days1(string $days): string
    {
        return rtrim(rtrim($days, '0'), '.') ?: '0';
    }
}
