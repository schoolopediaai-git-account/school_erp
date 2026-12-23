<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherEditLog;
use App\Models\Accounts\VoucherLine;
use App\Services\DocumentNumberService;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The one door into the books (M10-03, plan §6.1).
 *
 * Every voucher - from the expense form, the fee listener, payroll, the
 * inventory counter - is written here and nowhere else. post():
 *
 *   - refuses unless the debits equal the credits and are more than zero,
 *     and every line is one-sided and names a live ledger of this school;
 *   - refuses a date in a locked month or a closed financial year;
 *   - takes the voucher number inside the same transaction (ADR-010), so a
 *     voucher that fails to save gives its number back;
 *   - is idempotent on `source_key`: posting the same key twice returns the
 *     first voucher and writes nothing (ADR-008 - listeners are retried).
 *
 * Amounts are taken as strings, ints or floats and kept as two-decimal
 * strings throughout; sums use bcmath, never float arithmetic.
 *
 * Every voucher is written in the current accounts company
 * (AccountsContext::companyId(); multi-company contract §4). cancel(),
 * alter(), approve() and reject() run in the company the voucher itself
 * belongs to, whatever company is current.
 */
class PostingService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly FinancialYearService $years,
        private readonly ChartOfAccountsService $chart,
        private readonly DocumentNumberService $numbers,
        private readonly AccountsContext $companies,
    ) {}

    /**
     * Post a voucher.
     *
     * $voucher: type (RV|PV|CV|JV|PU|SV|DN|CN), voucher_date, and optionally
     * narration, party_ledger_id, source_key, source_type, source_id,
     * status ('posted' default, or 'pending'), created_by.
     *
     * $lines: each ['ledger_id' => int] or ['ledger' => system_key], with
     * 'debit' or 'credit' (the other absent or zero), and optional
     * 'narration' and 'academic_session_id' (which session's RTE claim a
     * receipt line pays - kept as given; VoucherEntryService decides when
     * it is required).
     *
     * @param  array<string, mixed>  $voucher
     * @param  list<array<string, mixed>>  $lines
     *
     * @throws DomainRefusal
     */
    public function post(array $voucher, array $lines): Voucher
    {
        $schoolId = $this->context->schoolId();
        $companyId = $this->companies->companyId();
        $sourceKey = $voucher['source_key'] ?? null;

        if ($sourceKey !== null && ($existing = $this->bySourceKey($sourceKey)) !== null) {
            return $existing;
        }

        $type = (string) ($voucher['type'] ?? '');
        if (! in_array($type, Voucher::TYPES, true)) {
            throw DomainRefusal::forField('type', __('Unknown voucher type “:type”.', ['type' => $type]));
        }

        $status = (string) ($voucher['status'] ?? Voucher::POSTED);
        if (! in_array($status, [Voucher::POSTED, Voucher::PENDING], true)) {
            throw DomainRefusal::forField('status', __('A new voucher is either posted or pending approval.'));
        }

        if (empty($voucher['voucher_date'])) {
            throw DomainRefusal::forField('voucher_date', __('A voucher needs a date.'));
        }

        $date = CarbonImmutable::parse($voucher['voucher_date'])->startOfDay();
        [$rows, $total] = $this->normaliseLines($lines);

        if (! empty($voucher['party_ledger_id'])) {
            $this->liveLedgers([(int) $voucher['party_ledger_id']]);
        }

        try {
            return DB::transaction(function () use ($voucher, $type, $status, $date, $rows, $total, $schoolId, $companyId, $sourceKey) {
                $year = $this->years->assertOpen($date);

                return $this->write($year->id, $year->name, $schoolId, $companyId, [
                    'type' => $type,
                    'voucher_date' => $date->toDateString(),
                    'party_ledger_id' => $voucher['party_ledger_id'] ?? null,
                    'narration' => $voucher['narration'] ?? null,
                    'total_amount' => $total,
                    'status' => $status,
                    'source_key' => $sourceKey,
                    'source_type' => $voucher['source_type'] ?? null,
                    'source_id' => $voucher['source_id'] ?? null,
                    'reversal_of_id' => $voucher['reversal_of_id'] ?? null,
                    'created_by' => $voucher['created_by'] ?? auth()->id(),
                ], $rows);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two workers posted the same source at once: the other one won,
            // and its voucher is the answer.
            if ($sourceKey !== null && ($existing = $this->bySourceKey($sourceKey)) !== null) {
                return $existing;
            }

            throw $e;
        }
    }

    /**
     * Money in: Dr the cash/bank ledger it came into, Cr the income ledger.
     *
     * @param  array<string, mixed>  $extra  more voucher fields (source_key, party_ledger_id, ...)
     */
    public function income(int $incomeLedgerId, string|int|float $amount, int $throughLedgerId, CarbonInterface|string $date, ?string $narration = null, array $extra = []): Voucher
    {
        return $this->post(['type' => Voucher::RECEIPT, 'voucher_date' => $date, 'narration' => $narration] + $extra, [
            ['ledger_id' => $throughLedgerId, 'debit' => $amount],
            ['ledger_id' => $incomeLedgerId, 'credit' => $amount],
        ]);
    }

    /**
     * Money out: Dr the expense ledger, Cr the cash/bank ledger it was paid from.
     *
     * @param  array<string, mixed>  $extra
     */
    public function expense(int $expenseLedgerId, string|int|float $amount, int $throughLedgerId, CarbonInterface|string $date, ?string $narration = null, array $extra = []): Voucher
    {
        return $this->post(['type' => Voucher::PAYMENT, 'voucher_date' => $date, 'narration' => $narration] + $extra, [
            ['ledger_id' => $expenseLedgerId, 'debit' => $amount],
            ['ledger_id' => $throughLedgerId, 'credit' => $amount],
        ]);
    }

    /**
     * Cash to bank, bank to bank, bank to cash: Dr where it went, Cr where it came from.
     *
     * @param  array<string, mixed>  $extra
     */
    public function transfer(int $fromLedgerId, int $toLedgerId, string|int|float $amount, CarbonInterface|string $date, ?string $narration = null, array $extra = []): Voucher
    {
        if ($fromLedgerId === $toLedgerId) {
            throw DomainRefusal::forField('to_ledger_id', __('Choose two different accounts to move money between.'));
        }

        return $this->post(['type' => Voucher::CONTRA, 'voucher_date' => $date, 'narration' => $narration] + $extra, [
            ['ledger_id' => $toLedgerId, 'debit' => $amount],
            ['ledger_id' => $fromLedgerId, 'credit' => $amount],
        ]);
    }

    /**
     * Cancel a posted voucher: post its reversal (same type, every line
     * swapped, `reversal_of_id` set) and mark it cancelled. Returns the
     * reversal.
     *
     * The reversal is dated **the original's date** while that month is open
     * and its year is not closed, so the month the voucher was in nets to
     * zero and every report of it reads as if it never happened. When that
     * month is locked or the year closed, the reversal is dated **today**
     * instead (and today must be open).
     *
     * Idempotent: cancelling an already cancelled voucher returns its reversal.
     *
     * @throws DomainRefusal
     */
    public function cancel(Voucher $voucher, string $reason, ?int $userId = null): Voucher
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why the voucher is being cancelled.'));
        }

        return $this->companies->forCompany((int) $voucher->company_id, fn () => DB::transaction(function () use ($voucher, $reason, $userId) {
            /** @var Voucher $original */
            $original = Voucher::query()->withoutGlobalScope(Voucher::NOT_REMOVED)->whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            if ($original->isCancelled()) {
                return $original->reversal()->firstOrFail();
            }

            return $this->reverse($original, $reason, $userId);
        }));
    }

    /**
     * Alter a posted voucher (M10-69, Tally plan §4.3): cancel it and post the
     * corrected one in its place, **with the same number**, and write the edit
     * log - all in one transaction.
     *
     * Nothing is edited (ADR-009). The original is cancelled by a reversal
     * dated the original's date; the corrected voucher is a fresh one. All
     * three share the visible number and are told apart by `revision`
     * (original r, reversal r+1, corrected r+2 - see the add_revision
     * migration), so an Alter takes nothing from the number series and the
     * printed number the vendor holds still finds the voucher.
     *
     * Refused when the original's month is locked or its year closed (the
     * reversal would have to be dated today, and the voucher would no longer
     * read as one entry), and when the type would change - the number carries
     * the type. Who may alter, and which vouchers (not one Fees or Payroll
     * posted), is the caller's rule: VoucherEntryService.
     *
     * $voucher and $lines are as for post(); `type` defaults to the original's.
     * Call it inside the caller's transaction when more must change with it
     * (bill-wise settlements): it locks the original before anything else.
     *
     * @param  array<string, mixed>  $voucher
     * @param  list<array<string, mixed>>  $lines
     *
     * @throws DomainRefusal
     */
    public function alter(Voucher $original, array $voucher, array $lines, ?string $reason = null, ?int $userId = null): Voucher
    {
        $type = (string) ($voucher['type'] ?? $original->type);
        if ($type !== $original->type) {
            throw DomainRefusal::forField('type', __('Alter keeps the voucher type. Cancel this voucher and enter a new one instead.'));
        }

        if (empty($voucher['voucher_date'])) {
            throw DomainRefusal::forField('voucher_date', __('A voucher needs a date.'));
        }

        $status = (string) ($voucher['status'] ?? Voucher::POSTED);
        if (! in_array($status, [Voucher::POSTED, Voucher::PENDING], true)) {
            throw DomainRefusal::forField('status', __('A new voucher is either posted or pending approval.'));
        }

        $date = CarbonImmutable::parse($voucher['voucher_date'])->startOfDay();
        [$rows, $total] = $this->normaliseLines($lines);

        if (! empty($voucher['party_ledger_id'])) {
            $this->liveLedgers([(int) $voucher['party_ledger_id']]);
        }

        $userId ??= auth()->id();
        $reason = trim((string) $reason);

        return $this->companies->forCompany((int) $original->company_id, fn () => DB::transaction(function () use ($original, $voucher, $type, $status, $date, $rows, $total, $reason, $userId) {
            /** @var Voucher $old */
            $old = Voucher::query()->whereKey($original->id)->lockForUpdate()->firstOrFail();

            if ($old->status !== Voucher::POSTED || $old->isReversal()) {
                throw new DomainRefusal(__('Only a posted voucher can be altered. :number is :status.', ['number' => $old->number, 'status' => __($old->status)]));
            }

            $this->assertAlterableDate($old);

            $before = $this->snapshot($old);
            $top = (int) Voucher::query()->where('number', $old->number)->max('revision');

            $this->reverse($old, $reason !== '' ? $reason : __('Altered'), $userId, $top + 1);

            $year = $this->years->assertOpen($date);
            if ($year->id !== $old->financial_year_id) {
                // The number names its year ("PV/2026-27/0042").
                throw DomainRefusal::forField('voucher_date', __('Alter keeps :number in its financial year. Cancel it and enter a new voucher in the other year.', ['number' => $old->number]));
            }

            $altered = $this->write($year->id, $year->name, $old->school_id, (int) $old->company_id, [
                'type' => $type,
                'voucher_date' => $date->toDateString(),
                'party_ledger_id' => $voucher['party_ledger_id'] ?? null,
                'narration' => $voucher['narration'] ?? null,
                'total_amount' => $total,
                'status' => $status,
                'source_key' => null,
                'source_type' => $voucher['source_type'] ?? $old->source_type,
                'source_id' => $voucher['source_id'] ?? null,
                'altered_from_id' => $old->id,
                'created_by' => $userId,
            ], $rows, ['number' => $old->number, 'revision' => $top + 2]);

            VoucherEditLog::query()->create([
                'school_id' => $old->school_id,
                'company_id' => $old->company_id,
                'voucher_id' => $altered->id,
                'original_voucher_id' => $old->id,
                'number' => $old->number,
                'user_id' => $userId,
                'reason' => $reason !== '' ? mb_substr($reason, 0, 200) : null,
                'old_values' => $before,
                'new_values' => $this->snapshot($altered),
                'created_at' => now(),
            ]);

            return $altered;
        }));
    }

    /**
     * Refuses an Alter of a voucher whose month is locked or whose year is
     * closed. Public so a screen can say so before the accountant retypes it.
     *
     * @throws DomainRefusal
     */
    public function assertAlterableDate(Voucher $voucher): void
    {
        $date = CarbonImmutable::parse($voucher->voucher_date)->startOfDay();
        $year = $this->years->forDate($date);

        if (! $year->isOpen() || $this->years->isMonthLocked($date)) {
            throw new DomainRefusal(__(':month is locked, so :number cannot be altered. Ask the principal to unlock the month, or post a correcting journal.', [
                'month' => $date->format('F Y'), 'number' => $voucher->number,
            ]));
        }
    }

    /**
     * A voucher as the edit log keeps it: the fields an accountant reads, and
     * every line with its ledger's name copied (so a later rename does not
     * rewrite history).
     *
     * @return array<string, mixed>
     */
    public function snapshot(Voucher $voucher): array
    {
        $voucher->loadMissing(['lines.ledger', 'party']);
        $sessions = AcademicSession::query()
            ->whereIn('id', $voucher->lines->pluck('academic_session_id')->filter()->unique())
            ->pluck('name', 'id');

        return [
            'type' => $voucher->type,
            'voucher_date' => CarbonImmutable::parse($voucher->voucher_date)->toDateString(),
            'party' => $voucher->party?->name,
            'narration' => $voucher->narration,
            'total' => bcadd((string) $voucher->total_amount, '0', 2),
            'lines' => $voucher->lines->map(fn (VoucherLine $line) => [
                'ledger' => $line->ledger?->name,
                'debit' => bcadd((string) $line->debit_amount, '0', 2),
                'credit' => bcadd((string) $line->credit_amount, '0', 2),
                'narration' => $line->narration,
                'session' => $line->academic_session_id ? ($sessions[$line->academic_session_id] ?? null) : null,
            ])->values()->all(),
        ];
    }

    /**
     * Post the reversal of a locked, posted voucher and mark it cancelled.
     * $revision: the reversal carries the original's number at that revision
     * (Alter); null takes the next number of its series (cancel).
     */
    private function reverse(Voucher $original, string $reason, ?int $userId, ?int $revision = null): Voucher
    {
        if ($original->isReversal()) {
            throw new DomainRefusal(__('A cancellation cannot itself be cancelled. Post a fresh voucher instead.'));
        }

        if ($original->status !== Voucher::POSTED) {
            throw new DomainRefusal(__('Only a posted voucher can be cancelled. A pending one is rejected instead.'));
        }

        $date = $this->reversalDate($original);
        $year = $this->years->assertOpen($date);

        $rows = $original->lines()->get()->map(fn (VoucherLine $line, int $i) => [
            'ledger_id' => $line->ledger_id,
            // Swapped: the reversal debits what the original credited.
            'debit_amount' => $line->credit_amount,
            'credit_amount' => $line->debit_amount,
            'narration' => $line->narration,
            // The reversal takes the money off the same RTE claim session.
            'academic_session_id' => $line->academic_session_id,
            'sort_order' => $i,
        ])->all();

        $reversal = $this->write($year->id, $year->name, $original->school_id, (int) $original->company_id, [
            'type' => $original->type,
            'voucher_date' => $date->toDateString(),
            'party_ledger_id' => $original->party_ledger_id,
            'narration' => mb_substr(__('Cancellation of :number: :reason', ['number' => $original->number, 'reason' => $reason]), 0, 500),
            'total_amount' => $original->total_amount,
            'status' => Voucher::POSTED,
            'source_key' => 'reversal:'.$original->id,
            'source_type' => 'voucher_reversal',
            'source_id' => $original->id,
            'reversal_of_id' => $original->id,
            'created_by' => $userId ?? auth()->id(),
        ], $rows, $revision === null ? null : ['number' => $original->number, 'revision' => $revision]);

        $original->fill([
            'status' => Voucher::CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => $userId ?? auth()->id(),
            'cancel_reason' => mb_substr($reason, 0, 200),
        ])->save();

        return $reversal;
    }

    /** Pass a pending voucher: from now on it counts. Its month must still be open. */
    public function approve(Voucher $voucher, ?int $userId = null): Voucher
    {
        return $this->companies->forCompany((int) $voucher->company_id, fn () => DB::transaction(function () use ($voucher, $userId) {
            $fresh = Voucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== Voucher::PENDING) {
                throw new DomainRefusal(__('Only a voucher waiting for approval can be approved.'));
            }

            $this->years->assertOpen($fresh->voucher_date);

            $fresh->fill(['status' => Voucher::POSTED, 'approved_by' => $userId ?? auth()->id(), 'approved_at' => now()])->save();

            return $fresh;
        }));
    }

    /** Refuse a pending voucher. It keeps its number and never counts. */
    public function reject(Voucher $voucher, string $reason, ?int $userId = null): Voucher
    {
        return $this->companies->forCompany((int) $voucher->company_id, fn () => DB::transaction(function () use ($voucher, $reason, $userId) {
            $fresh = Voucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== Voucher::PENDING) {
                throw new DomainRefusal(__('Only a voucher waiting for approval can be rejected.'));
            }

            $fresh->fill([
                'status' => Voucher::REJECTED,
                'cancelled_at' => now(),
                'cancelled_by' => $userId ?? auth()->id(),
                'cancel_reason' => mb_substr(trim($reason), 0, 200),
            ])->save();

            return $fresh;
        }));
    }

    /** The voucher already posted for a source, if any - in the current company. */
    public function bySourceKey(string $sourceKey): ?Voucher
    {
        return Voucher::query()->withoutGlobalScope(Voucher::NOT_REMOVED)->where('source_key', $sourceKey)->first();
    }

    /**
     * The voucher posted for a source in any company of this school - for
     * undoing it (a cancelled receipt) in the company it was posted in,
     * whichever company is current now. The oldest when two companies have
     * one.
     */
    public function bySourceKeyInAnyCompany(string $sourceKey): ?Voucher
    {
        // scope-exempt: across this school's companies on purpose; the school scope still applies.
        return Voucher::query()->withoutGlobalScopes(['company', Voucher::NOT_REMOVED])
            ->where('source_key', $sourceKey)
            ->orderBy('id')
            ->first();
    }

    /** "RV/2026-27/0042" */
    public static function formatNumber(string $type, string $yearName, int $n): string
    {
        return sprintf('%s/%s/%04d', $type, $yearName, $n);
    }

    /** The series a voucher type numbers from; one counter per type and financial year. */
    public static function series(string $type): string
    {
        return 'ACC-'.$type;
    }

    /**
     * An amount as a two-decimal string, or a refusal.
     *
     * @throws DomainRefusal
     */
    public static function amount(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        if (is_int($value)) {
            return $value.'.00';
        }

        if (is_float($value)) {
            return number_format(round($value, 2), 2, '.', '');
        }

        $value = trim((string) $value);

        if (! preg_match('/^-?\d+(\.\d{1,2})?$/', $value)) {
            throw DomainRefusal::forField('amount', __('“:value” is not an amount in rupees and paise.', ['value' => $value]));
        }

        return bcadd($value, '0', 2);
    }

    /**
     * Validate the lines and shape them for the table.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private function normaliseLines(array $lines): array
    {
        if (count($lines) < 2) {
            throw DomainRefusal::forField('lines', __('A voucher needs at least one debit and one credit.'));
        }

        $debits = '0.00';
        $credits = '0.00';
        $rows = [];

        foreach (array_values($lines) as $i => $line) {
            $ledgerId = isset($line['ledger_id'])
                ? (int) $line['ledger_id']
                : (isset($line['ledger']) ? $this->chart->ledgerId((string) $line['ledger']) : 0);

            if ($ledgerId <= 0) {
                throw DomainRefusal::forField("lines.{$i}.ledger_id", __('Line :n has no account.', ['n' => $i + 1]));
            }

            $debit = self::amount($line['debit'] ?? null);
            $credit = self::amount($line['credit'] ?? null);

            if (bccomp($debit, '0', 2) < 0 || bccomp($credit, '0', 2) < 0) {
                throw DomainRefusal::forField("lines.{$i}.amount", __('Line :n has a negative amount. Put it on the other side instead.', ['n' => $i + 1]));
            }

            $hasDebit = bccomp($debit, '0', 2) > 0;
            $hasCredit = bccomp($credit, '0', 2) > 0;

            if ($hasDebit === $hasCredit) {
                throw DomainRefusal::forField("lines.{$i}.amount", __('Line :n must be either a debit or a credit, not both and not neither.', ['n' => $i + 1]));
            }

            $debits = bcadd($debits, $debit, 2);
            $credits = bcadd($credits, $credit, 2);

            $rows[] = [
                'ledger_id' => $ledgerId,
                'debit_amount' => $debit,
                'credit_amount' => $credit,
                'narration' => isset($line['narration']) ? mb_substr((string) $line['narration'], 0, 200) : null,
                'academic_session_id' => self::sessionId($line['academic_session_id'] ?? null),
                'sort_order' => $i,
            ];
        }

        if (bccomp($debits, $credits, 2) !== 0) {
            throw DomainRefusal::forField('lines', __('Debits (₹:dr) and credits (₹:cr) do not match. Every voucher must balance.', ['dr' => $debits, 'cr' => $credits]));
        }

        $this->liveLedgers(array_column($rows, 'ledger_id'));

        return [$rows, $debits];
    }

    /** A line's academic_session_id: a positive int, or null. */
    private static function sessionId(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * Every ledger named must be this school's, active and not removed.
     *
     * @param  list<int>  $ids
     */
    private function liveLedgers(array $ids): void
    {
        $ids = array_values(array_unique($ids));

        $found = Ledger::query()->whereIn('id', $ids)->where('is_active', true)->pluck('id')->all();

        if (count($found) !== count($ids)) {
            throw DomainRefusal::forField('lines', __('One of the accounts on this voucher does not exist or has been switched off.'));
        }
    }

    /**
     * Number and save, inside the caller's transaction.
     *
     * $fixed: ['number' => ..., 'revision' => ...] to reuse a number (Alter);
     * null takes the next one of the type's series.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $rows
     * @param  array{number: string, revision: int}|null  $fixed
     */
    private function write(int $yearId, string $yearName, ?int $schoolId, int $companyId, array $attributes, array $rows, ?array $fixed = null): Voucher
    {
        if ($fixed === null) {
            $n = $this->numbers->next(self::series($attributes['type']), $yearId, $schoolId);
            $fixed = ['number' => self::formatNumber($attributes['type'], $yearName, $n), 'revision' => 0];
        }

        $voucher = Voucher::query()->create($attributes + [
            'school_id' => $schoolId,
            'company_id' => $companyId,
            'financial_year_id' => $yearId,
            'number' => $fixed['number'],
            'revision' => $fixed['revision'],
        ]);

        $now = now();

        foreach ($rows as $row) {
            VoucherLine::query()->create($row + [
                'school_id' => $schoolId,
                'company_id' => $companyId,

                'voucher_id' => $voucher->id,
                'financial_year_id' => $yearId,
                'voucher_date' => $attributes['voucher_date'],
                'created_at' => $now,
            ]);
        }

        return $voucher->load('lines');
    }

    private function reversalDate(Voucher $original): CarbonImmutable
    {
        $originalDate = CarbonImmutable::parse($original->voucher_date)->startOfDay();
        $year = $this->years->forDate($originalDate);

        if ($year->isOpen() && ! $this->years->isMonthLocked($originalDate)) {
            return $originalDate;
        }

        return CarbonImmutable::today();
    }
}
