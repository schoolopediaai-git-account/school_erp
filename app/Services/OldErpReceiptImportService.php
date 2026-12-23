<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\Ledger;
use App\Models\FeeDemand;
use App\Models\FeeReceipt;
use App\Models\Student;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The old ERP's "Fee Master Roll" brought over as receipts of this one
 * (owner, 2026-10-22). One row of that report is one payment: the student by
 * admission number, the date, the amount, Cash or Online.
 *
 * Everything is linked by id. The student is found by admission number and
 * must carry the same name, or the row is left out; the money goes to the
 * student's own bills (fee_demands) through FeeCollectionService, oldest
 * first, exactly as the counter would - so the fee head is the bill's head,
 * never a name read off the sheet.
 *
 * Only this session's money comes in. The report's "Dues Clear" on a
 * student's first row is what was owed before April; a payment clears that
 * first (as the old ERP did) and only the rest becomes a receipt here. A row
 * that only cleared last year's dues is left out, and so is an advance the
 * old ERP was holding from last year.
 *
 * The old ERP charged no late fee on these, so none is worked out: only the
 * fine the row itself shows is charged. Running it twice changes nothing - a
 * row whose receipt is already here (by its old receipt number) is skipped.
 */
class OldErpReceiptImportService
{
    /** What the remark of an imported receipt starts with; it also finds a row already imported. */
    public const REMARK = 'Old ERP receipt';

    private const COLUMNS = [
        'sno' => 'sno.',
        'txn' => 'transaction id',
        'receipt' => 'receipt no.',
        'date' => 'transaction date',
        'admission_no' => 'admission no.',
        'name' => 'student name',
        'class' => 'class',
        'start' => 'start date',
        'end' => 'end date',
        'fine' => 'fine',
        'total' => 'total amount',
        'mode' => 'payment mode',
        'remarks' => 'remarks',
        'collected_by' => 'collected by',
        'admission_fee' => 'admission fee',
        'i1' => 'installment i',
        'i2' => 'installment ii',
        'i3' => 'installment iii',
        'i4' => 'installment iv',
        'dues' => 'dues clear',
        'balance' => 'bal. rem.',
    ];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeCollectionService $collection,
        private readonly FeeLedgerService $ledger,
        private readonly FeeCalculationService $calculator,
    ) {}

    /**
     * The report's payment rows, in the order they were taken.
     *
     * @return list<array<string, mixed>>
     */
    public function read(string $file): array
    {
        $columns = null;
        $rows = [];

        foreach (Sheet::rows($file) as $cells) {
            if ($columns === null) {
                $headings = array_map(fn ($cell) => Sheet::normal((string) Sheet::text($cell)), $cells);

                if (in_array(self::COLUMNS['receipt'], $headings, true)) {
                    $columns = [];

                    foreach (self::COLUMNS as $key => $heading) {
                        $at = array_search($heading, $headings, true);

                        if ($at === false) {
                            throw new DomainRefusal("The sheet has no \"{$heading}\" column.");
                        }

                        $columns[$key] = $at;
                    }
                }

                continue;
            }

            // The total line and anything below the payments.
            if (! is_numeric(Sheet::text($cells[$columns['sno']] ?? null))) {
                continue;
            }

            $row = [];

            foreach ($columns as $key => $at) {
                $row[$key] = $cells[$at] ?? null;
            }

            $rows[] = [
                'sno' => (int) Sheet::text($row['sno']),
                'txn' => Sheet::text($row['txn']),
                'receipt' => Sheet::text($row['receipt']),
                'date' => Sheet::date($row['date']),
                'admission_no' => Sheet::text($row['admission_no']),
                'name' => (string) Sheet::text($row['name']),
                'class' => (string) Sheet::text($row['class']),
                'start' => Sheet::date($row['start']),
                'end' => Sheet::date($row['end']),
                'fine' => $this->amount($row['fine']),
                'total' => $this->amount($row['total']),
                'mode' => Sheet::normal((string) Sheet::text($row['mode'])),
                'remarks' => Sheet::text($row['remarks']),
                'collected_by' => Sheet::text($row['collected_by']),
                'admission_fee' => $this->amount($row['admission_fee']),
                'instalments' => $this->amount($row['i1']) + $this->amount($row['i2']) + $this->amount($row['i3']) + $this->amount($row['i4']),
                'dues' => $this->amount($row['dues']),
                'balance' => $this->amount($row['balance']),
            ];
        }

        if ($columns === null) {
            throw new DomainRefusal('This is not the old ERP\'s Fee Master Roll: no "Receipt No." heading was found.');
        }

        usort($rows, fn (array $a, array $b) => [$a['date'], $a['sno']] <=> [$b['date'], $b['sno']]);

        return $rows;
    }

    /**
     * Bring the rows in, or with $commit false only say what would happen.
     *
     * @param  list<array<string, mixed>>  $rows  from read()
     * @return array{rows: list<array<string, mixed>>, students: list<array<string, mixed>>}
     */
    public function import(array $rows, bool $commit): array
    {
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal('Pick an academic session before importing receipts.');
        }

        $sessionStart = Carbon::parse($session->starts_on)->startOfDay();
        $bank = Ledger::query()->where('kind', Ledger::BANK)->where('is_active', true)->pluck('id');
        $bankId = $bank->count() === 1 ? (int) $bank->first() : null;
        $whoTook = [];
        $previousUser = auth()->user();

        $report = [];
        $students = [];

        foreach ($rows as $row) {
            $line = $row + ['student_id' => null, 'last_year' => 0.0, 'this_year' => 0.0, 'result' => '', 'receipt_no' => null, 'note' => ''];
            $key = Sheet::normal((string) $row['admission_no']);
            $student = $row['admission_no'] !== null ? Student::query()->where('admission_no', $row['admission_no'])->first() : null;

            if ($student === null) {
                $report[] = ['result' => 'Not imported', 'note' => $row['admission_no'] === null ? 'No admission number on the row' : 'No student with this admission number'] + $line;

                continue;
            }

            $line['student_id'] = $student->id;

            if (Sheet::normal($student->fullName()) !== Sheet::normal($row['name'])) {
                $report[] = ['result' => 'Not imported', 'note' => 'Admission number belongs to '.$student->fullName()] + $line;

                continue;
            }

            $demands = FeeDemand::query()
                ->where('student_id', $student->id)
                ->where('academic_session_id', $session->id)
                ->whereNotIn('status', [FeeDemand::CANCELLED, FeeDemand::SPLIT])
                ->orderBy('due_date')->orderBy('id')
                ->get();

            if ($demands->isEmpty()) {
                $report[] = ['result' => 'Not imported', 'note' => 'No fees are given to this student for '.$session->name] + $line;

                continue;
            }

            // Last year's dues, as the old ERP carried them into this one.
            $students[$key] ??= [
                'student_id' => $student->id,
                'admission_no' => $row['admission_no'],
                'name' => $student->fullName(),
                'last_year' => $row['dues'],
                'last_year_paid' => 0.0,
                'this_year_paid' => 0.0,
                'excel_paid' => 0.0,
                'excel_balance' => 0.0,
                'months' => [],
            ];
            $carry = &$students[$key];
            $carry['excel_paid'] += $row['total'];
            $carry['excel_balance'] = $row['balance'];
            $carry['last_year'] += $this->lastYearCharges($row, $demands, $sessionStart, $carry['months']);

            $toLastYear = Money::paise(min($row['total'], max(0.0, $carry['last_year'] - $carry['last_year_paid'])));
            $thisYear = Money::paise($row['total'] - $toLastYear);
            $carry['last_year_paid'] += $toLastYear;
            $line['last_year'] = $toLastYear;
            $line['this_year'] = $thisYear;
            unset($carry);

            if ($thisYear <= 0.004) {
                $report[] = ['result' => 'Not imported', 'note' => 'Only last year\'s dues were paid'] + $line;

                continue;
            }

            $remark = sprintf('%s %s (txn %s)', self::REMARK, $row['receipt'], $row['txn']);
            $already = FeeReceipt::query()->where('student_id', $student->id)
                ->where('remark', 'like', sprintf('%s %s (%%', self::REMARK, $row['receipt']))
                ->issued()->value('receipt_no');

            if ($already !== null) {
                $students[$key]['this_year_paid'] += $thisYear;
                $report[] = ['result' => 'Already imported', 'receipt_no' => $already] + $line;

                continue;
            }

            if (! $commit) {
                $students[$key]['this_year_paid'] += $thisYear;
                $report[] = ['result' => 'Will import'] + $line;

                continue;
            }

            try {
                $fine = $row['start'] !== null && Carbon::parse($row['start'])->gte($sessionStart) ? min($row['fine'], $thisYear) : 0.0;
                $online = $row['mode'] === 'online';
                $this->actAs($row['collected_by'], $whoTook);

                $receipt = DB::transaction(function () use ($student, $session, $row, $fine, $online, $bankId, $remark, $thisYear) {
                    // The late fee the old ERP charged on this payment, on the oldest bill still owing.
                    // Only that fine is taken from the money; one this ERP
                    // charged stays for the school to receive or waive.
                    $fineFor = [];
                    if ($fine > 0.004) {
                        $oldest = $this->calculator->quote($student, $row['date'], $session->id, false)['lines'][0]['demand'] ?? null;

                        if ($oldest !== null) {
                            $this->ledger->fine($oldest, $fine, $row['date'], 'Late fee from old ERP receipt '.$row['receipt']);
                            $fineFor[(int) $oldest->id] = $fine;
                        }
                    }

                    return $this->collection->collect($student, $thisYear, [
                        'mode_code' => $online ? 'ONLINE' : 'CASH',
                        'deposit_ledger_id' => $online ? $bankId : null,
                        'on' => $row['date'],
                        'remark' => $remark.($row['remarks'] !== null ? ' - '.mb_substr((string) preg_replace('/\s+/u', ' ', $row['remarks']), 0, 150) : ''),
                        'fines' => false,
                        'fine_for' => $fineFor,
                        // History, not a choice: an old receipt is brought
                        // over as the old ERP spread it, even out of order.
                        'in_order' => false,
                    ]);
                });

                $students[$key]['this_year_paid'] += $thisYear;
                $report[] = ['result' => 'Imported', 'receipt_no' => $receipt->receipt_no] + $line;
            } catch (Throwable $e) {
                $report[] = ['result' => 'Failed', 'note' => $e->getMessage()] + $line;
            }
        }

        $previousUser !== null ? auth()->setUser($previousUser) : auth()->forgetUser();

        return ['rows' => $report, 'students' => array_values($students)];
    }

    /**
     * What a row charged for months before this session: a row that starts
     * before April bills last year's months too (Installment IV is January
     * to March). This session's share is the months from April at the
     * student's own monthly tuition here, plus the admission fee.
     *
     * The old ERP lists last year's unpaid months again on every later row
     * that starts at the same month; $counted holds the months already
     * charged, so a month is carried once.
     *
     * @param  list<string>  $counted
     */
    private function lastYearCharges(array $row, $demands, Carbon $sessionStart, array &$counted): float
    {
        if ($row['start'] === null || Carbon::parse($row['start'])->gte($sessionStart)) {
            return 0.0;
        }

        $lastYear = [];

        for ($month = Carbon::parse($row['start'])->startOfMonth(); $month->lt($sessionStart); $month->addMonth()) {
            $lastYear[] = $month->format('Y-m');
        }

        if (array_diff($lastYear, $counted) === []) {
            return 0.0;
        }

        $counted = array_values(array_unique([...$counted, ...$lastYear]));

        $from = $sessionStart;
        $to = $row['end'] !== null ? Carbon::parse($row['end']) : $from->copy()->subDay();
        $months = $to->lt($from) ? 0 : ($to->year - $from->year) * 12 + $to->month - $from->month + 1;

        // The head billed in the most instalments is the monthly one (tuition).
        $recurring = $demands->groupBy('fee_head_id')->sortByDesc(fn ($group) => $group->count())->first();
        $perMonth = $recurring !== null && $recurring->count() > 1
            ? (float) $recurring->first()->gross_amount / (12 / $recurring->count())
            : 0.0;

        $thisYear = $months * $perMonth + $row['admission_fee'];

        return Money::paise(max(0.0, $row['instalments'] + $row['admission_fee'] - $thisYear));
    }

    /** The receipt is written by whoever took the money in the old ERP, when they are a user here. */
    private function actAs(?string $name, array &$cache): void
    {
        $key = Sheet::normal((string) $name);

        if (! array_key_exists($key, $cache)) {
            $cache[$key] = $key === '' ? null : User::query()->get(['id', 'name'])
                ->first(fn (User $user) => Sheet::normal((string) $user->name) === $key);
        }

        if ($cache[$key] !== null) {
            auth()->setUser($cache[$key]);
        }
    }

    /** A number cell; blank is 0, and a negative (credit) is kept. */
    private function amount(mixed $cell): float
    {
        $text = str_replace([',', '₹', ' '], '', (string) Sheet::text($cell));

        return is_numeric($text) ? (float) $text : 0.0;
    }
}
