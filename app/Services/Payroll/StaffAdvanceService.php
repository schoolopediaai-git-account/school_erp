<?php

namespace App\Services\Payroll;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\StaffAdvance;
use App\Models\Payroll\StaffAdvanceRecovery;
use App\Models\Payroll\StaffAdvanceSkip;
use App\Models\Staff;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\PostingService;
use App\Support\Context\AccountsContext;
use App\Support\Payroll\Rupees;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Salary advances and loans (payroll design §8, accounts design §5.2;
 * M16-11).
 *
 *   give           -> the advance, and its voucher at once:
 *                     PV Dr staff_advance / Cr the cash or bank it came from,
 *                     source key `staff_advance:<id>:given`.
 *   skip / unskip  -> a month whose instalment is not cut.
 *   changeInstalment
 *   closeEarly     -> the rest repaid in cash or to the bank:
 *                     RV Dr cash or bank / Cr staff_advance,
 *                     source key `staff_advance:<id>:repaid`; closes it.
 *   cancel         -> given by mistake, nothing recovered yet: its voucher
 *                     is cancelled (PostingService::cancel) and it is done.
 *
 * The monthly sheet cuts the instalment (PayrollRunService::generate asks
 * dueFor()); the recoveries are written when the sheet is **approved**
 * (recordRecoveries) and mirrored when it is reversed (reverseRecoveries).
 * The sheet's voucher credits staff_advance by the ADVANCE system code
 * (PayrollPoster), so the ledger and these rows move together.
 *
 * A month's instalment is min(instalment, balance) for each open advance
 * that has started and is not skipped that month; the sheet then cuts no
 * more than the net allows. A short month does not add to the next one -
 * the schedule simply runs longer. Amounts are whole rupees, as every
 * figure on a payslip is.
 *
 * Every voucher is posted inside the same transaction as the row it belongs
 * to: if accounts refuse it (a locked month, a closed year), nothing is
 * recorded and the refusal says why.
 */
class StaffAdvanceService
{
    /** How far ahead a schedule is drawn. */
    private const SCHEDULE_LIMIT = 120;

    public function __construct(
        private readonly PostingService $posting,
        private readonly ChartOfAccountsService $chart,
        private readonly StaffCompanyService $staffCompanies,
        private readonly AccountsContext $companies,
    ) {}

    public static function givenKey(int $advanceId): string
    {
        return "staff_advance:{$advanceId}:given";
    }

    public static function repaidKey(int $advanceId): string
    {
        return "staff_advance:{$advanceId}:repaid";
    }

    // -------------------------------------------------------------- give --

    /**
     * Give an advance.
     *
     * @param  array{given_on?: mixed, amount?: mixed, instalment_amount?: mixed, instalments?: mixed, starts?: mixed, through_ledger_id?: mixed, note?: mixed}  $data
     *                                                                                                                                                                  `starts` is "2026-11" - the first month cut. Give the instalment amount or the number of instalments.
     *
     * @throws DomainRefusal with the field at fault
     */
    public function give(Staff $staff, array $data): StaffAdvance
    {
        Gate::authorize('payroll.pay');

        $givenOn = $this->day($data['given_on'] ?? null, 'given_on');
        if ($givenOn->gt(now()->startOfDay())) {
            throw DomainRefusal::forField('given_on', __('Record the advance on the day it is given, not ahead of it.'));
        }

        $amount = $this->wholeRupees($data['amount'] ?? null, 'amount', __('Type the amount given, in whole rupees.'));
        $instalment = $data['instalment_amount'] ?? null;
        $count = $data['instalments'] ?? null;

        if (($instalment === null || trim((string) $instalment) === '') && $count !== null && trim((string) $count) !== '') {
            if (! ctype_digit(trim((string) $count)) || (int) $count < 1 || (int) $count > 120) {
                throw DomainRefusal::forField('instalments', __('Type the number of instalments, from 1 to 120.'));
            }
            // Whole rupees, rounded up, so the last instalment is the smaller one.
            $instalment = Rupees::ceil(Rupees::div($amount, (string) (int) $count));
        }

        $instalment = $this->wholeRupees($instalment, 'instalment_amount', __('Type the monthly instalment, in whole rupees.'));

        if (Rupees::cmp($instalment, $amount) > 0) {
            throw DomainRefusal::forField('instalment_amount', __('The instalment cannot be more than the advance.'));
        }

        [$startYear, $startMonth] = $this->month($data['starts'] ?? null, 'starts');
        $givenKey = (int) $givenOn->format('Ym');

        if ($startYear * 100 + $startMonth < $givenKey) {
            throw DomainRefusal::forField('starts', __('Recovery cannot start before the month the advance is given.'));
        }

        if (($locked = $this->lockedRun($startYear, $startMonth)) !== null) {
            throw DomainRefusal::forField('starts', __('The :month salary sheet is already :status, so it cannot recover this. Start from a later month.', [
                'month' => $locked->label(), 'status' => __($locked->status),
            ]));
        }

        if ($staff->left_on !== null && $staff->left_on->lt($givenOn)) {
            throw DomainRefusal::forField('staff_id', __(':name left on :date and cannot be given an advance after that.', [
                'name' => $staff->fullName(), 'date' => $staff->left_on->format('d/m/Y'),
            ]));
        }

        // Multi-company (plan §5.5): an advance is given in the person's
        // primary company - their one company, or their largest share - and
        // recovered there (PayrollCompanySplit puts the ADVANCE cut there too).
        $company = $this->staffCompanies->primaryCompanyId((int) $staff->id);
        $ledger = $this->cashOrBank($data['through_ledger_id'] ?? null, 'through_ledger_id', __('Choose the cash or bank account the advance was paid from.'), $company);
        $note = $this->note($data['note'] ?? null);

        return $this->companies->forCompany($company, fn () => DB::transaction(function () use ($staff, $givenOn, $amount, $instalment, $startYear, $startMonth, $ledger, $note) {
            $advance = StaffAdvance::create([
                'staff_id' => $staff->id,
                'given_on' => $givenOn->toDateString(),
                'amount' => $amount,
                'instalment_amount' => $instalment,
                'instalments' => (int) Rupees::ceil(Rupees::div($amount, $instalment)),
                'starts_year' => $startYear,
                'starts_month' => $startMonth,
                'through_ledger_id' => $ledger->id,
                'status' => StaffAdvance::STATUS_OPEN,
                'note' => $note,
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]);

            $voucher = $this->posting->post([
                'type' => Voucher::PAYMENT,
                'voucher_date' => $givenOn->toDateString(),
                'narration' => mb_substr(__('Salary advance to :name', ['name' => $staff->fullName()]).($note !== null ? " - {$note}" : ''), 0, 500),
                'source_key' => self::givenKey($advance->id),
                'source_type' => 'staff_advance',
                'source_id' => $advance->id,
            ], [
                ['ledger' => 'staff_advance', 'debit' => $amount, 'narration' => mb_substr(__('Advance to :name', ['name' => $staff->fullName()]), 0, 200)],
                ['ledger_id' => $ledger->id, 'credit' => $amount, 'narration' => __('Advance paid')],
            ]);

            $advance->voucher_id = $voucher->id;
            $advance->save();

            return $advance;
        }));
    }

    // ---------------------------------------------------------- schedule --

    /** Leave a month's instalment uncut. Only for a month whose sheet is not approved yet. */
    public function skip(StaffAdvance $advance, int $year, int $month, ?string $note = null): StaffAdvanceSkip
    {
        Gate::authorize('payroll.prepare');

        return DB::transaction(function () use ($advance, $year, $month, $note) {
            $advance = $this->lockedOpen($advance);
            $this->assertMonthOpen($year, $month);

            if ($year * 100 + $month < $advance->startsKey()) {
                throw DomainRefusal::forField('month', __('Recovery of this advance starts in :month; there is nothing to skip before it.', [
                    'month' => self::monthLabel($advance->starts_year, $advance->starts_month),
                ]));
            }

            return StaffAdvanceSkip::query()->firstOrCreate(
                ['advance_id' => $advance->id, 'year' => $year, 'month' => $month],
                ['note' => $this->note($note), 'created_by' => auth()->id()],
            );
        });
    }

    /** Take a skip back. */
    public function unskip(StaffAdvance $advance, int $year, int $month): void
    {
        Gate::authorize('payroll.prepare');

        DB::transaction(function () use ($advance, $year, $month) {
            $advance = $this->lockedOpen($advance);
            $this->assertMonthOpen($year, $month);

            StaffAdvanceSkip::query()->where('advance_id', $advance->id)->where('year', $year)->where('month', $month)->delete();
        });
    }

    /** A new monthly instalment from the next sheet built. */
    public function changeInstalment(StaffAdvance $advance, mixed $instalment): StaffAdvance
    {
        Gate::authorize('payroll.prepare');

        $instalment = $this->wholeRupees($instalment, 'instalment_amount', __('Type the monthly instalment, in whole rupees.'));

        return DB::transaction(function () use ($advance, $instalment) {
            $advance = $this->lockedOpen($advance);

            if (Rupees::cmp($instalment, $advance->amount) > 0) {
                throw DomainRefusal::forField('instalment_amount', __('The instalment cannot be more than the advance.'));
            }

            $advance->fill(['instalment_amount' => $instalment, 'updated_by' => auth()->id()])->save();

            return $advance;
        });
    }

    // ------------------------------------------------------------- close --

    /**
     * The whole balance repaid in cash or to the bank: a receipt voucher,
     * a `cash` recovery, and the advance is closed.
     */
    public function closeEarly(StaffAdvance $advance, mixed $throughLedgerId, CarbonInterface|string|null $paidOn, ?string $note = null): StaffAdvance
    {
        Gate::authorize('payroll.pay');

        $paidOn = $this->day($paidOn, 'paid_on');
        if ($paidOn->gt(now()->startOfDay())) {
            throw DomainRefusal::forField('paid_on', __('Record the repayment on the day it is received, not ahead of it.'));
        }

        // Repaid into the company the advance was given in.
        $company = $this->advanceCompanyId($advance);
        $ledger = $this->cashOrBank($throughLedgerId, 'through_ledger_id', __('Choose the cash or bank account the money came into.'), $company);
        $note = $this->note($note);

        return $this->companies->forCompany($company, fn () => DB::transaction(function () use ($advance, $ledger, $paidOn, $note) {
            $advance = $this->lockedOpen($advance);

            if ($paidOn->lt($advance->given_on)) {
                throw DomainRefusal::forField('paid_on', __('The repayment cannot be before the advance was given (:date).', ['date' => $advance->given_on->format('d/m/Y')]));
            }

            $balance = $this->balance($advance);

            if (Rupees::cmp($balance, '0') <= 0) {
                throw new DomainRefusal(__('Nothing is left to repay on this advance.'));
            }

            $name = Staff::withTrashed()->find($advance->staff_id)?->fullName() ?? '';

            $voucher = $this->posting->post([
                'type' => Voucher::RECEIPT,
                'voucher_date' => $paidOn->toDateString(),
                'narration' => mb_substr(__('Salary advance repaid by :name', ['name' => $name]).($note !== null ? " - {$note}" : ''), 0, 500),
                'source_key' => self::repaidKey($advance->id),
                'source_type' => 'staff_advance',
                'source_id' => $advance->id,
            ], [
                ['ledger_id' => $ledger->id, 'debit' => $balance, 'narration' => __('Advance repaid')],
                ['ledger' => 'staff_advance', 'credit' => $balance, 'narration' => mb_substr(__('Advance repaid by :name', ['name' => $name]), 0, 200)],
            ]);

            StaffAdvanceRecovery::create([
                'advance_id' => $advance->id,
                'kind' => StaffAdvanceRecovery::KIND_CASH,
                'year' => (int) $paidOn->format('Y'),
                'month' => (int) $paidOn->format('n'),
                'recovered_on' => $paidOn->toDateString(),
                'amount' => $balance,
                'through_ledger_id' => $ledger->id,
                'voucher_id' => $voucher->id,
                'note' => $note,
                'created_by' => auth()->id(),
            ]);

            $advance->fill([
                'status' => StaffAdvance::STATUS_CLOSED,
                'closed_at' => now(),
                'closed_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ])->save();

            return $advance;
        }));
    }

    /**
     * Undo an advance given by mistake: only while nothing of it has been
     * recovered and no draft sheet is cutting it. Its voucher is cancelled.
     */
    public function cancel(StaffAdvance $advance, string $reason): StaffAdvance
    {
        Gate::authorize('payroll.pay');

        $reason = trim($reason);
        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why the advance is being cancelled.'));
        }

        return DB::transaction(function () use ($advance, $reason) {
            $advance = $this->lockedOpen($advance);

            if (StaffAdvanceRecovery::query()->where('advance_id', $advance->id)->exists()) {
                throw new DomainRefusal(__('Part of this advance has already been recovered, so it cannot be cancelled. Close it early instead.'));
            }

            $voucher = $advance->voucher_id !== null
                // scope-exempt: the advance's voucher is in the company it was given in, whichever is current.
                ? Voucher::query()->withoutGlobalScope('company')->find($advance->voucher_id)
                : null;

            if ($voucher !== null) {
                $this->posting->cancel($voucher, mb_substr(__('Salary advance cancelled: :reason', ['reason' => $reason]), 0, 200));
            }

            $advance->fill([
                'status' => StaffAdvance::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => auth()->id(),
                'cancel_reason' => mb_substr($reason, 0, 255),
                'updated_by' => auth()->id(),
            ])->save();

            return $advance;
        });
    }

    // ------------------------------------------------------ the sheet's --

    /**
     * What each staff member's open advances ask of a month: per staff, the
     * total and the share of each advance (oldest first).
     *
     * @param  list<int>|null  $staffIds  null = everybody
     * @return array<int, array{total: string, advances: array<int, string>}>
     */
    public function dueFor(int $year, int $month, ?array $staffIds = null): array
    {
        $key = $year * 100 + $month;

        $advances = StaffAdvance::query()->open()
            ->when($staffIds !== null, fn ($q) => $q->whereIn('staff_id', $staffIds))
            ->whereRaw('starts_year * 100 + starts_month <= ?', [$key])
            ->whereDate('given_on', '<=', CarbonImmutable::create($year, $month, 1)->endOfMonth()->toDateString())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('staff_advance_skips')
                ->whereColumn('staff_advance_skips.advance_id', 'staff_advances.id')
                ->where('staff_advance_skips.year', $year)->where('staff_advance_skips.month', $month))
            ->orderBy('given_on')->orderBy('id')
            ->get();

        $balances = $this->balances($advances->pluck('id')->all());
        $out = [];

        foreach ($advances as $advance) {
            $due = Rupees::min($advance->instalment_amount, $balances[$advance->id] ?? $advance->amount);

            if (Rupees::cmp($due, '0') <= 0) {
                continue;
            }

            $out[$advance->staff_id] ??= ['total' => '0.00', 'advances' => []];
            $out[$advance->staff_id]['advances'][$advance->id] = Rupees::money($due);
            $out[$advance->staff_id]['total'] = Rupees::money(Rupees::add($out[$advance->staff_id]['total'], $due));
        }

        return $out;
    }

    /**
     * Write the recoveries of an approved sheet: each line's ADVANCE amount,
     * shared over the person's open advances - first up to each one's
     * instalment for the month, oldest first, then up to its balance. An
     * advance with nothing left is closed. Called inside approve().
     *
     * @throws DomainRefusal when a line cuts more than the person owes
     */
    public function recordRecoveries(PayrollRun $run): void
    {
        $cuts = PayrollLineComponent::query()
            ->join('payroll_lines', 'payroll_lines.id', '=', 'payroll_line_components.line_id')
            ->where('payroll_lines.run_id', $run->id)
            ->where('payroll_line_components.system_code', SalaryComponent::ADVANCE)
            ->where('payroll_line_components.amount', '>', 0)
            ->get(['payroll_lines.id as line_id', 'payroll_lines.staff_id as staff_id', 'payroll_lines.staff_name as staff_name', 'payroll_line_components.amount as amount']);

        if ($cuts->isEmpty()) {
            return;
        }

        $due = $this->dueFor($run->year, $run->month, $cuts->pluck('staff_id')->map(fn ($id) => (int) $id)->all());
        $open = StaffAdvance::query()->open()->whereIn('staff_id', $cuts->pluck('staff_id')->all())
            ->orderBy('given_on')->orderBy('id')->lockForUpdate()->get()->groupBy('staff_id');
        $balances = $this->balances($open->flatten()->pluck('id')->all());

        foreach ($cuts as $cut) {
            $staffId = (int) $cut->getAttribute('staff_id');
            $left = Rupees::money((string) $cut->getAttribute('amount'));
            /** @var Collection<int, StaffAdvance> $advances */
            $advances = $open->get($staffId, collect());
            $shares = [];

            // First the month's instalments, then whatever balance is left.
            foreach ([$due[$staffId]['advances'] ?? [], null] as $pass) {
                foreach ($advances as $advance) {
                    $room = Rupees::sub($balances[$advance->id] ?? $advance->amount, $shares[$advance->id] ?? '0');
                    $cap = $pass === null ? $room : Rupees::min($room, $pass[$advance->id] ?? '0');
                    $take = Rupees::min($left, Rupees::max('0', $cap));

                    if (Rupees::cmp($take, '0') > 0) {
                        $shares[$advance->id] = Rupees::money(Rupees::add($shares[$advance->id] ?? '0', $take));
                        $left = Rupees::sub($left, $take);
                    }
                }
            }

            if (Rupees::cmp($left, '0') > 0) {
                throw new DomainRefusal(__('The advance recovery of :name on this sheet is more than what they owe now. Build the sheet again, then approve.', [
                    'name' => (string) $cut->getAttribute('staff_name'),
                ]));
            }

            foreach ($shares as $advanceId => $share) {
                StaffAdvanceRecovery::create([
                    'advance_id' => $advanceId,
                    'kind' => StaffAdvanceRecovery::KIND_PAYROLL,
                    'payroll_line_id' => (int) $cut->getAttribute('line_id'),
                    'year' => $run->year,
                    'month' => $run->month,
                    'recovered_on' => $run->period_end->toDateString(),
                    'amount' => $share,
                    'created_by' => auth()->id(),
                ]);

                if (Rupees::cmp(Rupees::sub($balances[$advanceId], $share), '0') <= 0) {
                    $advances->firstWhere('id', $advanceId)?->fill([
                        'status' => StaffAdvance::STATUS_CLOSED, 'closed_at' => now(), 'closed_by' => auth()->id(),
                    ])->save();
                }
            }
        }
    }

    /**
     * Mirror every recovery an approved sheet wrote, now that it is reversed,
     * and open again an advance the sheet had closed. Called inside reverse().
     * Idempotent: a row already mirrored is left alone.
     */
    public function reverseRecoveries(PayrollRun $run): void
    {
        $rows = StaffAdvanceRecovery::query()
            ->where('kind', StaffAdvanceRecovery::KIND_PAYROLL)
            ->whereIn('payroll_line_id', PayrollLine::query()->where('run_id', $run->id)->select('id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('staff_advance_recoveries as m')->whereColumn('m.reversal_of_id', 'staff_advance_recoveries.id'))
            ->get();

        foreach ($rows as $row) {
            StaffAdvanceRecovery::create([
                'advance_id' => $row->advance_id,
                'kind' => StaffAdvanceRecovery::KIND_REVERSAL,
                'payroll_line_id' => $row->payroll_line_id,
                'year' => $row->year,
                'month' => $row->month,
                'recovered_on' => now()->toDateString(),
                'amount' => Rupees::money(Rupees::sub('0', $row->amount)),
                'reversal_of_id' => $row->id,
                'note' => mb_substr(__('Salary sheet :month reversed', ['month' => $run->label()]), 0, 255),
                'created_by' => auth()->id(),
            ]);
        }

        $touched = $rows->pluck('advance_id')->unique()->all();
        $balances = $this->balances($touched);

        foreach (StaffAdvance::query()->whereIn('id', $touched)->where('status', StaffAdvance::STATUS_CLOSED)->get() as $advance) {
            if (Rupees::cmp($balances[$advance->id] ?? '0', '0') > 0) {
                $advance->fill(['status' => StaffAdvance::STATUS_OPEN, 'closed_at' => null, 'closed_by' => null])->save();
            }
        }
    }

    // ------------------------------------------------------------- reads --

    /** What is still owed on an advance. */
    public function balance(StaffAdvance $advance): string
    {
        return $this->balances([$advance->id])[$advance->id] ?? Rupees::money($advance->amount);
    }

    /**
     * Balances of many advances in one query.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function balances(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $recovered = StaffAdvanceRecovery::query()->whereIn('advance_id', $ids)
            ->groupBy('advance_id')
            ->selectRaw('advance_id, SUM(amount) as total')
            ->pluck('total', 'advance_id');

        $out = [];
        foreach (StaffAdvance::query()->whereIn('id', $ids)->get(['id', 'amount']) as $advance) {
            $out[$advance->id] = Rupees::money(Rupees::sub($advance->amount, (string) ($recovered[$advance->id] ?? '0')));
        }

        return $out;
    }

    /**
     * The whole balance a staff member owes on open advances, for the payslip.
     */
    public function owedBy(int $staffId): string
    {
        $ids = StaffAdvance::query()->open()->where('staff_id', $staffId)->pluck('id')->all();

        return Rupees::money(array_reduce($this->balances($ids), fn (string $sum, string $b) => Rupees::add($sum, $b), '0'));
    }

    /**
     * What a staff member still owed on advances at the end of a month, by
     * the recoveries recorded up to that month - so a payslip reprinted later
     * reads as it did. Cancelled advances never count.
     */
    public function balanceAfter(int $staffId, int $year, int $month): string
    {
        $end = CarbonImmutable::create($year, $month, 1)->endOfMonth()->toDateString();
        $key = $year * 100 + $month;

        $ids = StaffAdvance::query()->where('staff_id', $staffId)
            ->where('status', '!=', StaffAdvance::STATUS_CANCELLED)
            ->whereDate('given_on', '<=', $end)
            ->pluck('amount', 'id');

        if ($ids->isEmpty()) {
            return '0.00';
        }

        $recovered = StaffAdvanceRecovery::query()->whereIn('advance_id', $ids->keys()->all())
            ->whereRaw('year * 100 + month <= ?', [$key])
            ->sum('amount');

        return Rupees::money(Rupees::sub(Rupees::add('0', ...$ids->values()->map(fn ($a) => (string) $a)->all()), (string) $recovered));
    }

    /**
     * An advance month by month: what was recovered (and reversed) so far,
     * then what is planned - skipped months shown as such - until nothing is
     * left.
     *
     * @return list<array{year: int, month: int, label: string, amount: string, state: string, balance: string}>
     *                                                                                                           state: recovered, repaid, reversed, skipped, planned
     */
    public function schedule(StaffAdvance $advance): array
    {
        $rows = [];
        $balance = Rupees::money($advance->amount);
        $lastKey = 0;

        $recoveries = StaffAdvanceRecovery::query()->where('advance_id', $advance->id)->orderBy('id')->get();

        foreach ($recoveries as $r) {
            $balance = Rupees::money(Rupees::sub($balance, $r->amount));
            $rows[] = [
                'year' => $r->year,
                'month' => $r->month,
                'label' => self::monthLabel($r->year, $r->month),
                'amount' => Rupees::money($r->amount),
                'state' => match ($r->kind) {
                    StaffAdvanceRecovery::KIND_CASH => 'repaid',
                    StaffAdvanceRecovery::KIND_REVERSAL => 'reversed',
                    default => 'recovered',
                },
                'balance' => $balance,
            ];
        }

        // Months with a recovery that still stands are behind us.
        $standing = $recoveries->where('kind', StaffAdvanceRecovery::KIND_PAYROLL)
            ->reject(fn (StaffAdvanceRecovery $r) => $recoveries->contains('reversal_of_id', $r->id));
        foreach ($standing as $r) {
            $lastKey = max($lastKey, $r->year * 100 + $r->month);
        }

        if (! $advance->isOpen() || Rupees::cmp($balance, '0') <= 0) {
            return $rows;
        }

        $skips = StaffAdvanceSkip::query()->where('advance_id', $advance->id)->get()->mapWithKeys(fn (StaffAdvanceSkip $s) => [$s->key() => true]);
        $month = CarbonImmutable::create($advance->starts_year, $advance->starts_month, 1);

        if ($lastKey >= $advance->startsKey()) {
            $month = CarbonImmutable::create(intdiv($lastKey, 100), $lastKey % 100, 1)->addMonth();
        }

        for ($i = 0; $i < self::SCHEDULE_LIMIT && Rupees::cmp($balance, '0') > 0; $i++, $month = $month->addMonth()) {
            $key = (int) $month->format('Ym');

            if ($skips->has($key)) {
                $rows[] = ['year' => (int) $month->format('Y'), 'month' => (int) $month->format('n'), 'label' => $month->format('F Y'), 'amount' => '0.00', 'state' => 'skipped', 'balance' => $balance];

                continue;
            }

            $cut = Rupees::min($advance->instalment_amount, $balance);
            $balance = Rupees::money(Rupees::sub($balance, $cut));
            $rows[] = ['year' => (int) $month->format('Y'), 'month' => (int) $month->format('n'), 'label' => $month->format('F Y'), 'amount' => Rupees::money($cut), 'state' => 'planned', 'balance' => $balance];
        }

        return $rows;
    }

    /**
     * Every open advance with what is left: the outstanding-advances report.
     *
     * @return list<array{advance: StaffAdvance, staff_name: string, employee_code: ?string, recovered: string, balance: string}>
     */
    public function outstanding(): array
    {
        $advances = StaffAdvance::query()->open()->with(['staff' => fn ($q) => $q->withTrashed()])->orderBy('given_on')->orderBy('id')->get();
        $balances = $this->balances($advances->pluck('id')->all());

        return $advances
            ->map(fn (StaffAdvance $a) => [
                'advance' => $a,
                'staff_name' => $a->staff?->fullName() ?? '—',
                'employee_code' => $a->staff?->employee_code,
                'recovered' => Rupees::money(Rupees::sub($a->amount, $balances[$a->id])),
                'balance' => $balances[$a->id],
            ])
            ->filter(fn (array $row) => Rupees::cmp($row['balance'], '0') > 0)
            ->sortBy('staff_name')
            ->values()
            ->all();
    }

    public static function monthLabel(int $year, int $month): string
    {
        return CarbonImmutable::create($year, $month, 1)->format('F Y');
    }

    // ----------------------------------------------------------- helpers --

    private function lockedOpen(StaffAdvance $advance): StaffAdvance
    {
        /** @var StaffAdvance $fresh */
        $fresh = StaffAdvance::query()->whereKey($advance->id)->lockForUpdate()->firstOrFail();

        if (! $fresh->isOpen()) {
            throw new DomainRefusal(__('This advance is :status; its schedule cannot change.', ['status' => __($fresh->status)]));
        }

        return $fresh;
    }

    /** The month's live sheet when it is past draft - approved or paid - else null. */
    private function lockedRun(int $year, int $month): ?PayrollRun
    {
        return PayrollRun::query()->where('year', $year)->where('month', $month)
            ->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID])
            ->first();
    }

    private function assertMonthOpen(int $year, int $month): void
    {
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            throw DomainRefusal::forField('month', __('Choose a month.'));
        }

        if (($run = $this->lockedRun($year, $month)) !== null) {
            throw DomainRefusal::forField('month', __('The :month salary sheet is already :status; its recovery cannot change. Reverse the sheet first.', [
                'month' => $run->label(), 'status' => __($run->status),
            ]));
        }
    }

    private function day(mixed $value, string $field): CarbonImmutable
    {
        if ($value instanceof CarbonInterface) {
            return CarbonImmutable::parse($value)->startOfDay();
        }

        $value = trim((string) $value);

        if ($value === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw DomainRefusal::forField($field, __('Choose a date.'));
        }

        return CarbonImmutable::parse($value)->startOfDay();
    }

    /** @return array{0: int, 1: int} */
    private function month(mixed $value, string $field): array
    {
        $value = trim((string) $value);

        if (! preg_match('/^(\d{4})-(\d{2})$/', $value, $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            throw DomainRefusal::forField($field, __('Choose the month recovery starts.'));
        }

        return [(int) $m[1], (int) $m[2]];
    }

    private function wholeRupees(mixed $value, string $field, string $message): string
    {
        $value = trim(str_replace([',', '₹', ' '], '', (string) $value));

        if ($value === '' || ! is_numeric($value) || Rupees::cmp($value, '0') <= 0 || Rupees::cmp($value, '9999999999') > 0
            || ! Rupees::isZero(Rupees::sub($value, Rupees::round($value)))) {
            throw DomainRefusal::forField($field, $message);
        }

        return Rupees::money($value);
    }

    /** A cash or bank ledger of that company (the advance's), or the refusal. */
    private function cashOrBank(mixed $id, string $field, string $message, int $companyId): Ledger
    {
        return $this->staffCompanies->cashBankLedger($companyId, $id)
            ?? throw DomainRefusal::forField($field, $message);
    }

    /**
     * The company an advance lives in: where its voucher was posted, else the
     * person's primary company today.
     */
    public function advanceCompanyId(StaffAdvance $advance): int
    {
        if ($advance->voucher_id !== null) {
            // scope-exempt: the advance's voucher, in whichever company it was posted.
            $company = Voucher::query()->withoutGlobalScope('company')->whereKey($advance->voucher_id)->value('company_id');
            if ($company !== null) {
                return (int) $company;
            }
        }

        return $this->staffCompanies->primaryCompanyId((int) $advance->staff_id);
    }

    /**
     * The company a new advance for this person is given in, and its cash
     * and bank ledgers - for the Give drawer.
     *
     * @return array{company_id: int, name: string, ledgers: array<int, string>}
     */
    public function givingCompany(int $staffId): array
    {
        $company = $this->staffCompanies->primaryCompanyId($staffId);

        return ['company_id' => $company, 'name' => $this->staffCompanies->companyName($company), 'ledgers' => $this->staffCompanies->cashBankLedgers($company)];
    }

    private function note(mixed $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 255);
    }
}
