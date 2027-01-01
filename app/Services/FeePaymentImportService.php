<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeePoster;
use App\Models\AcademicSession;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlanInstalment;
use App\Models\FeePreviousYearDue;
use App\Models\FeeReceipt;
use App\Models\Student;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use App\Support\Imports\NotImported;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A school's own record of fees already taken - one row per payment: the
 * admission number, the date, the session, the fee category and type
 * ("Instalment Fee" / "2nd Instalment (July-Sept)"), the amount and the mode
 * (owner, 2026-10-31) - brought in as receipts of this ERP.
 *
 * Nothing is guessed. A row comes in only when its admission number is one
 * student here, the name on the row is that student's, the session is this
 * one, the fee type names a bill (fee demand) the student has, and the amount
 * is no more than what is left on that bill at that point - rows are taken in
 * date order, then sheet order. Every other row is left out with the reason
 * in plain words, so the office can fix the sheet or the ERP and run it again.
 *
 * The money goes in through FeeCollectionService::collect() - the counter's
 * own door - so the receipt, its lines, the fee ledger and the accounts
 * voucher are written exactly as at the counter: dated the sheet's day, but
 * entered by the person importing, at the moment of the import - so Fee
 * transactions and Accounts say who brought each payment in and when, and it
 * is changed or deleted there like any other (owner, 2026-12-30). Two things
 * the counter would do are left out, because this is history, not a choice:
 *
 *   - no late fee is worked out: the sheet's Fine column is what the school
 *     took, and the only fine charged. A late fee the ERP had already put
 *     on an instalment comes off when the sheet clears that instalment's
 *     fee (dropLateFees, owner 2026-12-30); one still owing keeps it;
 *   - "Collect fees in order" is not applied: the money goes to the
 *     instalment the row names. A row that leaves an earlier instalment
 *     unpaid comes in with a note saying so.
 *
 * Rows of one student on one day in one mode are one receipt with a line per
 * bill; a different mode is a separate receipt.
 */
class FeePaymentImportService
{
    /** What an imported receipt's remark starts with; it also finds a row already brought in. */
    public const REMARK = 'Fee payments sheet row';

    /** About how many rows one request imports when the page runs the import in parts. */
    public const PART_ROWS = 200;

    /** The sheet's headings, compared without case, spacing or punctuation. */
    private const COLUMNS = [
        'admission_no' => ['admission no', 'admission number', 'adm no'],
        'name' => ['student name', 'name'],
        'date' => ['date', 'payment date'],
        'session' => ['session year', 'session', 'year'],
        'category' => ['fee category', 'category'],
        'type' => ['fees type', 'fee type'],
        'amount' => ['amount paid', 'amount'],
        'fine' => ['fine if any', 'fine', 'fine received', 'late fee'],
        'mode' => ['mode', 'payment mode'],
        // Optional (owner, 2026-11-06): relief given on the same fee, and why.
        'concession' => ['concession', 'concession given', 'concession if any'],
        'discount' => ['discount', 'discount given', 'discount if any', 'waive off', 'waived'],
        'remarks' => ['remarks', 'remark', 'reason', 'note'],
    ];

    /** The ledger reason of a concession, discount or fine a row brought in ends with this and the row's line. */
    public const ROW_MARK = '(Fee payments sheet row %d)';

    /** Without these a row cannot be read at all. */
    private const REQUIRED = ['admission_no', 'date', 'category', 'type', 'amount', 'mode'];

    /** @var array<int, array{demands: Collection<int, FeeDemand>, balance: array<int, float>}> */
    private array $students = [];

    /**
     * Read "Nth Instalment (<name>)" as "up to and including instalment N":
     * the money is spread oldest first over instalments 1..N of that fee,
     * as the counter would. Off by default - then a row pays only the
     * instalment it names.
     */
    private bool $upTo = false;

    /**
     * Money over the instalment the row names goes on to the next instalments
     * of the same fee, then to the earlier ones still owing (owner,
     * 2026-11-01: "fees setup main fees hai 6000 and collection main entry hai
     * 8000, to 6000 1st instalment main and balance 2000 2nd instalment
     * main"; and a "4th Instalment" row of a whole year's fee fills the year).
     * That order picks the lines; the counter's collect() then spreads the
     * receipt over them oldest first, as it does every receipt. A row is left
     * out only when it pays more than the whole year still owes. Off by
     * default.
     */
    private bool $carry = false;

    /** This session's name ("2026-27"): a row of an earlier session is previous-year fee. */
    private string $sessionName = '';

    /** @var array<int, string> student id => why the previous-year dues could not be entered */
    private array $duesRefusals = [];

    /** @var array<int, string> student id => why the transport fee could not be entered */
    private array $transportRefusals = [];

    /** Who the import is for: a concession or discount on a row needs what the counter would need. Null (a console dry run) checks nothing. */
    private ?User $by = null;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeCollectionService $collection,
        private readonly FeeCalculationService $calculator,
        private readonly LookupCatalogue $lookups,
        private readonly PreviousYearDuesService $dues,
        private readonly FeeLedgerService $ledger,
        private readonly ActivityLogger $activity,
        private readonly TransportFeeService $transport,
    ) {}

    /**
     * The payment rows of the sheet, in date order, then sheet order.
     * $onProgress($rowsRead, null) after each row (the total is not known
     * until the file is read through).
     *
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return array{headings: list<string>, rows: list<array<string, mixed>>}
     */
    public function read(string $file, ?string $sheetName = 'Fee Payments', ?callable $onProgress = null): array
    {
        if (! is_file($file)) {
            throw new DomainRefusal(__('There is no file at :file.', ['file' => $file]));
        }

        $isCsv = str_ends_with(strtolower($file), '.csv');
        $columns = null;
        $headings = [];
        $rows = [];

        foreach (Sheet::rows($file, $isCsv ? null : $sheetName) as $number => $cells) {
            if ($columns === null) {
                $headings = array_map(fn ($cell) => (string) Sheet::text($cell), $cells);
                $columns = $this->columns($headings);

                continue;
            }

            if ($onProgress !== null) {
                $onProgress($number, null);
            }

            if (Sheet::isBlankRow($cells)) {
                continue;
            }

            $at = fn (string $key) => isset($columns[$key]) ? ($cells[$columns[$key]] ?? null) : null;
            $fineText = Sheet::text($at('fine'));
            // Blank is nothing; text that is not an amount is null, and the row says so.
            $optional = function (string $key) use ($at): array {
                $text = Sheet::text($at($key));

                return [$text === null ? 0.0 : (Sheet::money($at($key)) !== null ? (float) Sheet::money($at($key)) : null), $text];
            };
            [$concession, $concessionText] = $optional('concession');
            [$discount, $discountText] = $optional('discount');

            $rows[] = [
                // The line on the sheet, as the office sees it in Excel.
                'row' => $number + 1,
                'cells' => array_map(fn ($cell) => Sheet::text($cell), array_pad($cells, count($headings), null)),
                'admission_no' => Sheet::text($at('admission_no')),
                'name' => Sheet::text($at('name')),
                'date' => Sheet::date($at('date')),
                'date_text' => Sheet::text($at('date')),
                'session' => Sheet::text($at('session')),
                'category' => Sheet::text($at('category')),
                'type' => Sheet::text($at('type')),
                'amount' => Sheet::money($at('amount')) !== null ? (float) Sheet::money($at('amount')) : null,
                'amount_text' => Sheet::text($at('amount')),
                'fine' => $fineText === null ? 0.0 : (Sheet::money($at('fine')) !== null ? (float) Sheet::money($at('fine')) : null),
                'fine_text' => $fineText,
                'mode' => Sheet::text($at('mode')),
                'concession' => $concession,
                'concession_text' => $concessionText,
                'discount' => $discount,
                'discount_text' => $discountText,
                'remarks' => Sheet::text($at('remarks')),
            ];
        }

        if ($columns === null) {
            throw new DomainRefusal($sheetName !== null && ! $isCsv
                ? __('The workbook has no sheet called ":sheet", or it is empty.', ['sheet' => $sheetName])
                : __('The sheet is empty.'));
        }

        // Date order, then sheet order; a row without a date is reported where it stands.
        usort($rows, fn (array $a, array $b) => [$a['date'] ?? '', $a['row']] <=> [$b['date'] ?? '', $b['row']]);

        return ['headings' => $headings, 'rows' => $rows];
    }

    /**
     * Bring the rows in, or with $commit false only say what would happen.
     *
     * $onProgress($done, $total, $phase) as it goes - phase "dues" (per
     * student given previous-year dues), "match" (per row) and, committing,
     * "write" (per receipt).
     *
     * @param  array{headings: list<string>, rows: list<array<string, mixed>>}  $sheet  from read()
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @param  array<int, string>  $duesRefusals  a part of an import run in parts: from previousDues()
     * @param  bool  $addTransport  enter each student's transport fee from the sheet's Transport Fee rows first (addTransportFees())
     * @param  array<int, string>  $transportRefusals  a part of an import run in parts: from transportFees()
     * @param  bool  $replace  delete the sheet's students' earlier imports first (clearEarlierImports()); an import in parts does that once itself and passes false
     * @return array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>, receipts: list<array<string, mixed>>, modes: array<string, string>, previous_dues: list<array<string, mixed>>, transport_fees: list<array<string, mixed>>, replaced: array{students: int, receipts: int, amount: float, entries: int}}
     */
    public function import(array $sheet, bool $commit, ?User $by = null, bool $upTo = false, bool $addPreviousDues = false, bool $carry = false, ?callable $onProgress = null, array $duesRefusals = [], bool $addTransport = false, array $transportRefusals = [], bool $replace = false): array
    {
        $this->upTo = $upTo;
        $this->carry = $carry;
        $this->sessionName = (string) ($this->context->session()?->name ?? '');
        // A part of an import run in parts: why the dues of the first part could not be entered.
        $this->duesRefusals = $duesRefusals;
        $this->transportRefusals = $transportRefusals;
        $this->by = $by;
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session before importing fee payments.'));
        }

        if ($commit && $by === null) {
            throw new DomainRefusal(__('Say which user the receipts are written by.'));
        }

        $this->students = [];
        $instalments = FeePlanInstalment::query()->where('academic_session_id', $session->id)->get();
        $heads = FeeHead::query()->withTrashed()->get(['id', 'name', 'system_key']);
        $modes = $this->modes();
        $today = Carbon::today()->toDateString();
        $starts = Carbon::parse($session->starts_on)->toDateString();
        $ends = Carbon::parse($session->ends_on)->toDateString();

        $added = [];
        $transport = [];
        $receipts = [];
        $rejected = [];

        // A dry run that enters previous-year dues or transport fees does it
        // for real and takes it back at the end, so it reads exactly as the
        // import will.
        // Replacing earlier imports, the same: deleted for real, then taken back.
        $rollBack = ! $commit && ($addPreviousDues || $addTransport || $replace);
        $replaced = ['students' => 0, 'receipts' => 0, 'amount' => 0.0, 'entries' => 0];
        if ($rollBack) {
            DB::beginTransaction();
        }

        try {
            if ($replace) {
                $replaced = $this->clearEarlierImports($sheet['rows']);
            }

            if ($addPreviousDues) {
                $added = $this->addPreviousDues($sheet['rows'], $starts, $ends, $today, $modes, $by, $onProgress);
            }

            if ($addTransport) {
                $transport = $this->addTransportFees($sheet['rows'], $starts, $ends, $today, $modes, $by, $onProgress);
            }

            [$rejected, $receipts] = $this->matchAll($sheet['rows'], $session, $starts, $ends, $today, $instalments, $heads, $modes, $commit, $by, $onProgress);
        } finally {
            if ($rollBack) {
                DB::rollBack();
            }
        }

        $imported = [];
        foreach ($receipts as $receipt) {
            foreach ($receipt['rows'] as $row) {
                $imported[] = $row + ['receipt_no' => $receipt['receipt_no'] ?? null, 'receipt_note' => $receipt['note'] ?? null];
            }
        }

        usort($imported, fn (array $a, array $b) => $a['row'] <=> $b['row']);
        usort($rejected, fn (array $a, array $b) => $a['row'] <=> $b['row']);

        return [
            'imported' => $imported,
            'rejected' => $rejected,
            'receipts' => $receipts,
            'modes' => array_map(fn (array $mode) => $mode['code'], $modes),
            'previous_dues' => $added,
            'transport_fees' => $transport,
            'replaced' => $replaced,
        ];
    }

    // ------------------------------------------------- replace earlier imports

    /**
     * A corrected sheet brought in again (owner, 2026-11-25: "admission
     * number ke hisab se update hoga agar nehi hai to wo import hojayga"):
     * for every student of the sheet - found by admission number, as a row
     * finds its student - everything an earlier run of this import wrote in
     * this session is deleted outright (owner: "poora delete karke naya
     * import"), so the sheet's rows come in again as if for the first time:
     *
     *   - its receipts (remark "Fee payments sheet row ..."), their lines,
     *     cheques and mode changes;
     *   - their payment entries in the fee ledger, and any reversal of them;
     *   - the accounts vouchers of those receipts and of their mode changes,
     *     with any reversal or altered copy of them;
     *   - the concession, discount and late fee a row brought in (the ledger
     *     reason ends "(Fee payments sheet row N)"), and any reversal of them.
     *
     * A receipt taken at the counter is never touched, nor is a student who
     * is not on the sheet. Previous-year dues and transport fees the import
     * entered stay: they are dues, and the import sizes them again
     * (existingDues(), existingTransport()). Each student is one transaction.
     *
     * Run once for the whole sheet, before previousDues() and the parts -
     * never per part, or a later part would delete what an earlier one wrote.
     *
     * @param  list<array<string, mixed>>  $rows  from read()
     * @return array{students: int, receipts: int, amount: float, entries: int}
     */
    public function clearEarlierImports(array $rows): array
    {
        $session = $this->context->session();
        $done = ['students' => 0, 'receipts' => 0, 'amount' => 0.0, 'entries' => 0];

        if ($session === null) {
            return $done;
        }

        $numbers = collect($rows)->pluck('admission_no')
            ->map(fn ($adm) => trim((string) $adm))->filter(fn (string $adm) => $adm !== '')->unique()->values();

        // One student per admission number, as basics() reads a row; any other is left alone.
        $students = Student::query()->whereIn('admission_no', $numbers->all())->get(['id', 'admission_no', 'first_name', 'middle_name', 'last_name'])
            ->groupBy(fn (Student $s) => mb_strtolower(trim((string) $s->admission_no)))
            ->filter(fn (Collection $same) => $same->count() === 1)
            ->map(fn (Collection $same) => $same->first());

        foreach ($students as $student) {
            $gone = DB::transaction(fn () => $this->clearStudent($student, (int) $session->id));

            if ($gone['receipts'] > 0 || $gone['entries'] > 0) {
                $done['students']++;
                $done['receipts'] += $gone['receipts'];
                $done['amount'] = Money::paise($done['amount'] + $gone['amount']);
                $done['entries'] += $gone['entries'];
            }
        }

        if ($done['students'] > 0) {
            $this->activity->log('fee.imported.replaced', sprintf(
                'Fee payments sheet imported again: earlier imported receipts of %d students deleted (%d receipts, %s), to be brought in from the corrected sheet',
                $done['students'], $done['receipts'], $this->rupees($done['amount']),
            ));
        }

        return $done;
    }

    /**
     * One student's earlier import, deleted (clearEarlierImports()).
     *
     * @return array{receipts: int, amount: float, entries: int}
     */
    private function clearStudent(Student $student, int $sessionId): array
    {
        $receipts = DB::table('fee_receipts')
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('remark', 'like', self::REMARK.'%')
            ->get(['id', 'receipt_no', 'total_amount', 'status']);

        $receiptIds = $receipts->pluck('id')->map(fn ($id) => (int) $id)->all();

        // The payment entries: "Receipt <no>", "Advance against receipt <no>", or tied by reference.
        $reasons = $receipts->flatMap(fn ($r) => ['Receipt '.$r->receipt_no, 'Advance against receipt '.$r->receipt_no])->all();
        $paymentIds = $receiptIds === [] ? [] : DB::table('fee_ledger_entries')
            ->where('student_id', $student->id)
            ->where('type', FeeLedgerEntry::PAYMENT)
            ->where(fn ($q) => $q->whereIn('reason', $reasons)
                ->orWhere(fn ($r) => $r->where('reference_type', 'FeeReceipt')->whereIn('reference_id', $receiptIds)))
            ->pluck('id')->all();

        // What a row let off or the fine it brought: the reason ends with its row mark.
        $reliefIds = DB::table('fee_ledger_entries')
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->whereIn('type', [FeeLedgerEntry::CONCESSION, FeeLedgerEntry::WAIVER, FeeLedgerEntry::FINE])
            ->whereNull('reversal_of_id')
            ->where('reason', 'like', '%(Fee payments sheet row %)')
            ->pluck('id')->all();

        $entryIds = array_merge($paymentIds, $reliefIds);
        $entries = 0;

        if ($entryIds !== []) {
            // Reversals first: they point at the entries they reverse.
            $entries += DB::table('fee_ledger_entries')->whereIn('reversal_of_id', $entryIds)->delete();
            $entries += DB::table('fee_ledger_entries')->whereIn('id', $entryIds)->delete();
        }

        if ($receiptIds !== []) {
            $keys = array_map(fn (int $id) => FeePoster::receiptKey($id), $receiptIds);
            $voucherIds = DB::table('vouchers')->whereIn('source_key', $keys)->pluck('id')
                ->merge(DB::table('fee_receipt_mode_changes')->whereIn('fee_receipt_id', $receiptIds)->whereNotNull('voucher_id')->pluck('voucher_id'))
                ->map(fn ($id) => (int) $id)->unique()->values()->all();

            if ($voucherIds !== []) {
                $voucherIds = array_values(array_unique(array_merge($voucherIds, DB::table('vouchers')
                    ->where(fn ($q) => $q->whereIn('reversal_of_id', $voucherIds)->orWhereIn('altered_from_id', $voucherIds))
                    ->pluck('id')->map(fn ($id) => (int) $id)->all())));

                DB::table('fee_receipt_mode_changes')->whereIn('voucher_id', $voucherIds)->update(['voucher_id' => null]);
                DB::table('cheques')->whereIn('voucher_id', $voucherIds)->delete();
                DB::table('voucher_edit_logs')->whereIn('voucher_id', $voucherIds)->orWhereIn('original_voucher_id', $voucherIds)->delete();
                DB::table('voucher_lines')->whereIn('voucher_id', $voucherIds)->delete();
                DB::table('vouchers')->whereIn('id', $voucherIds)->update(['reversal_of_id' => null, 'altered_from_id' => null]);
                DB::table('vouchers')->whereIn('id', $voucherIds)->delete();
            }

            DB::table('cheques')->whereIn('fee_receipt_id', $receiptIds)->delete();
            DB::table('stock_handover_dues')->whereIn('fee_receipt_id', $receiptIds)->update(['fee_receipt_id' => null]);
            DB::table('fee_receipt_mode_changes')->whereIn('fee_receipt_id', $receiptIds)->delete();
            DB::table('fee_receipt_lines')->whereIn('fee_receipt_id', $receiptIds)->delete();
            DB::table('fee_receipts')->whereIn('replaced_by_receipt_id', $receiptIds)->update(['replaced_by_receipt_id' => null]);
            DB::table('fee_receipts')->whereIn('id', $receiptIds)->delete();
        }

        return [
            'receipts' => count($receiptIds),
            'amount' => Money::paise((float) $receipts->where('status', FeeReceipt::ISSUED)->sum('total_amount')),
            'entries' => $entries,
        ];
    }

    // ------------------------------------------------------- import in parts

    /**
     * An import run in parts (owner, 2026-11-14: the live host stopped one
     * long request at 612 of 3,623 receipts). The page enters the
     * previous-year dues of the whole sheet first (previousDues()), then
     * imports parts() one request at a time with import(commit: true,
     * addPreviousDues: false, duesRefusals: what previousDues() gave). Each
     * part is short enough for any host; a part sent twice brings nothing in
     * twice (alreadyImported()).
     *
     * @param  array{headings: list<string>, rows: list<array<string, mixed>>}  $sheet  from read()
     * @return array{previous_dues: list<array<string, mixed>>, refusals: array<int, string>}
     */
    public function previousDues(array $sheet, User $by, ?callable $onProgress = null): array
    {
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session before importing fee payments.'));
        }

        $this->upTo = false;
        $this->carry = false;
        $this->sessionName = (string) $session->name;
        $this->duesRefusals = [];
        $this->by = $by;
        $this->students = [];

        $added = $this->addPreviousDues(
            $sheet['rows'],
            Carbon::parse($session->starts_on)->toDateString(),
            Carbon::parse($session->ends_on)->toDateString(),
            Carbon::today()->toDateString(),
            $this->modes(),
            $by,
            $onProgress,
        );

        return ['previous_dues' => $added, 'refusals' => $this->duesRefusals];
    }

    /**
     * An import run in parts: the transport fees of the whole sheet, entered
     * before the parts (as previousDues() does for previous-year dues); the
     * parts then get import(addTransport: false, transportRefusals: what this
     * gave).
     *
     * @param  array{headings: list<string>, rows: list<array<string, mixed>>}  $sheet  from read()
     * @return array{transport_fees: list<array<string, mixed>>, refusals: array<int, string>}
     */
    public function transportFees(array $sheet, User $by, ?callable $onProgress = null): array
    {
        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session before importing fee payments.'));
        }

        $this->sessionName = (string) $session->name;
        $this->transportRefusals = [];
        $this->by = $by;
        $this->students = [];

        $added = $this->addTransportFees(
            $sheet['rows'],
            Carbon::parse($session->starts_on)->toDateString(),
            Carbon::parse($session->ends_on)->toDateString(),
            Carbon::today()->toDateString(),
            $this->modes(),
            $by,
            $onProgress,
        );

        return ['transport_fees' => $added, 'refusals' => $this->transportRefusals];
    }

    /**
     * The sheet's rows (date order, from read()) in parts of about $size
     * rows. The rows of one student on one day stay in one part, so a part
     * boundary never splits a receipt (one student, one day, one mode).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<list<array<string, mixed>>>
     */
    public static function parts(array $rows, int $size = self::PART_ROWS): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $key = $row['date'] === null
                ? 'row-'.$row['row']
                // Student and day only, not the mode: two spellings of one mode are still one receipt.
                : mb_strtolower(trim((string) $row['admission_no'])).'|'.$row['date'];
            $groups[$key][] = $row;
        }

        $parts = [];
        $part = [];

        foreach ($groups as $group) {
            if ($part !== [] && count($part) + count($group) > $size) {
                $parts[] = $part;
                $part = [];
            }

            array_push($part, ...$group);
        }

        if ($part !== []) {
            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * The rows grouped by student, for a Check done one row a request
     * (owner, 2026-11-26): a row is matched against what the student's
     * earlier rows took, and the student's previous-year dues, transport
     * fees and earlier imports come from all their rows. A row with no
     * admission number is a group of its own. Groups in the order the
     * students first appear; rows in sheet order.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<list<array<string, mixed>>>
     */
    public static function byStudent(array $rows): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $no = mb_strtolower(trim((string) ($row['admission_no'] ?? '')));
            $groups[$no === '' ? 'row-'.$row['row'] : 'no-'.$no][] = $row;
        }

        return array_values($groups);
    }

    /**
     * An import() result cut down to what totals(), report() and
     * notImported() read - plain values, no models - so the results of the
     * parts can be kept in a file between requests and added together.
     *
     * @param  array<string, mixed>  $result
     * @return array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>, receipts: list<array{total: float}>, previous_dues: list<array<string, mixed>>, transport_fees: list<array<string, mixed>>}
     */
    public static function slim(array $result): array
    {
        $pick = fn (array $row, array $keys) => array_intersect_key($row, array_flip($keys));

        return [
            'imported' => array_map(fn (array $r) => $pick($r, ['row', 'admission_no', 'name', 'erp_name', 'date', 'label', 'amount', 'amount_value', 'fine_value', 'concession_value', 'discount_value', 'mode_name', 'receipt_no', 'note', 'receipt_note']), $result['imported'] ?? []),
            'rejected' => array_map(fn (array $r) => $pick($r, ['row', 'cells', 'admission_no', 'name', 'amount', 'reason']), $result['rejected'] ?? []),
            'receipts' => array_map(fn (array $r) => ['total' => (float) $r['total']], $result['receipts'] ?? []),
            'previous_dues' => array_values($result['previous_dues'] ?? []),
            'transport_fees' => array_values($result['transport_fees'] ?? []),
        ];
    }

    /**
     * Match every row, group the receipts and - committing - write them.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<int, FeePlanInstalment>  $instalments
     * @param  Collection<int, FeeHead>  $heads
     * @param  array<string, array{code: string, name: string}>  $modes
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function matchAll(array $rows, AcademicSession $session, string $starts, string $ends, string $today, Collection $instalments, Collection $heads, array $modes, bool $commit, ?User $by, ?callable $onProgress = null): array
    {
        $accepted = [];
        $rejected = [];
        $total = count($rows);
        $onProgress !== null && $onProgress(0, $total, 'match');

        foreach ($rows as $i => $row) {
            $onProgress !== null && $i > 0 && $onProgress($i, $total, 'match');
            $refusal = null;
            $match = null;

            try {
                $match = $this->match($row, $session->id, (string) $session->name, $starts, $ends, $today, $instalments, $heads, $modes);
            } catch (DomainRefusal $e) {
                $refusal = $e->getMessage();
            } catch (Throwable $e) {
                // Anything else on one row: that row is left out with why,
                // and the rest go on (owner, 2026-11-25: "us ko skip karke
                // age barjayga and not import list main usko add kardega").
                report($e);
                $refusal = __('The ERP could not read this row: :error', ['error' => $e->getMessage()]);
            }

            if ($refusal !== null || $match === null) {
                $rejected[] = $row + ['reason' => $refusal ?? __('Not matched')];

                continue;
            }

            $accepted[] = $row + $match;
        }

        $onProgress !== null && $onProgress($total, $total, 'match');
        $receipts = $this->receipts($accepted);
        $this->noteOrder($receipts);

        if ($commit && $by !== null) {
            $receipts = $this->write($receipts, $by, $rejected, $onProgress);
        }

        return [$rejected, $receipts];
    }

    /**
     * Turn the school's late fee off - the same row Fee setup -> Late fee
     * saves, set to "No late fee" (FeeRules::FINE_NONE). Only the mode
     * changes: the amount, percent, cap and grace stay, so the school turns
     * it back on by picking the old way again on that tab. Nothing already
     * charged is touched.
     *
     * @return array{before: array<string, mixed>|null, after: string}
     */
    public function turnLateFeeOff(): array
    {
        $rule = FeeFineRule::query()->first();

        if ($rule === null) {
            // No row yet: the shipped rule is in force; save it, switched off.
            $shipped = FeeFineRule::current();
            FeeFineRule::query()->create([
                'mode' => FeeRules::FINE_NONE,
                'grace_days' => (int) ($shipped->grace_days ?? 0),
                'amount' => (float) $shipped->amount,
                'percent' => (float) $shipped->percent,
                'cap_percent' => $shipped->cap_percent,
            ]);

            return ['before' => null, 'after' => FeeRules::FINE_NONE];
        }

        $before = $rule->only(['id', 'mode', 'grace_days', 'amount', 'percent', 'cap_percent']);

        if ($rule->mode !== FeeRules::FINE_NONE) {
            $rule->update(['mode' => FeeRules::FINE_NONE]);
        }

        return ['before' => $before, 'after' => FeeRules::FINE_NONE];
    }

    /**
     * Enter "Previous year pending fees" (PreviousYearDuesService::add, as on
     * Collect fees -> Previous year dues) for each student whose sheet rows
     * pay previous-year fees - a "Previous Year Fee" row, or any row of an
     * earlier session ("2025-26" tuition too; owner, 2026-11-12): one line of
     * what the rows paid and let off, for the year the rows name, dated the
     * day of the first payment. Dues already entered: see existingDues().
     * A row that would be left out anyway (wrong student, no amount, a
     * concession...) adds nothing.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, array{code: string, name: string}>  $modes
     * @return list<array<string, mixed>>
     */
    private function addPreviousDues(array $rows, string $starts, string $ends, string $today, array $modes, ?User $by, ?callable $onProgress = null): array
    {
        $byStudent = [];

        foreach ($rows as $row) {
            if (! $this->isPreviousYear($row)) {
                continue;
            }

            try {
                $basics = $this->basics($row, $starts, $ends, $today, $modes);
                $student = $basics['student'];
                // What was owed from last year: what came in, and what was let off.
                $amount = Money::paise($basics['amount'] + $basics['discount']);
            } catch (DomainRefusal) {
                continue;
            }

            if ($amount <= 0.004) {
                continue;
            }

            // match() leaves such a row out, so it must not owe anything either.
            if ($basics['concession'] > 0.004) {
                continue;
            }

            if ($this->alreadyImported($student, $row) !== null) {
                continue;
            }

            $byStudent[$student->id] ??= ['student' => $student, 'amount' => 0.0, 'rows' => [], 'date' => $row['date'], 'for_year' => $this->forYear($row)];
            $byStudent[$student->id]['amount'] = Money::paise($byStudent[$student->id]['amount'] + $amount);
            $byStudent[$student->id]['rows'][] = $row['row'];
            $byStudent[$student->id]['date'] = min($byStudent[$student->id]['date'], $row['date']);
        }

        $previousName = $this->dues->previousSession()?->name;
        $userId = $by !== null ? (int) $by->id : (int) (auth()->id() ?? User::query()->min('id'));
        $clock = Carbon::getTestNow();
        $previousUser = auth()->user();
        $added = [];

        if ($by !== null) {
            auth()->setUser($by);
        }

        $total = count($byStudent);
        $done = 0;
        $onProgress !== null && $onProgress(0, $total, 'dues');

        try {
            foreach ($byStudent as $studentId => $entry) {
                $onProgress !== null && $done > 0 && $onProgress($done, $total, 'dues');
                $done++;
                $forYear = (string) ($entry['for_year'] ?? $previousName ?? 'Previous year');
                $rowsText = (count($entry['rows']) > 1 ? 'rows ' : 'row ').implode(', ', $entry['rows']);
                $note = 'Entered from the fee payments sheet, '.$rowsText;
                // Entered the morning of the first payment, before its receipt.
                Carbon::setTestNow(Carbon::parse($entry['date'])->setTime(9, 0));

                try {
                    // Taking an old line off and entering the new one: both or neither.
                    $made = DB::transaction(function () use ($entry, $rowsText, $userId, $forYear, $note) {
                        $existing = $this->existingDues($entry['student'], $entry['amount'], $rowsText, $userId);

                        if ($existing['skip']) {
                            return null;
                        }

                        $forYear = $existing['for_year'] ?? $forYear;

                        return [$forYear, $this->dues->add($entry['student'], [
                            'amount' => number_format($entry['amount'], 2, '.', ''),
                            'for_year' => $forYear,
                            'note' => $note.$existing['note'],
                            'carry' => false,
                        ], $userId)];
                    });
                } catch (DomainRefusal $e) {
                    $this->duesRefusals[$studentId] = __('Previous year fee: the dues could not be entered - :error', ['error' => $e->getMessage()]);

                    continue;
                }

                if ($made === null) {
                    continue;
                }

                [$forYear, $demandId] = $made;

                $added[] = [
                    'student_id' => $studentId,
                    'admission_no' => $entry['student']->admission_no,
                    'name' => $entry['student']->fullName(),
                    'amount' => $entry['amount'],
                    'for_year' => $forYear,
                    'date' => $entry['date'],
                    'fee_demand_id' => $demandId,
                    'rows' => $entry['rows'],
                ];
            }
        } finally {
            Carbon::setTestNow($clock);
            $previousUser !== null ? auth()->setUser($previousUser) : auth()->forgetUser();
        }

        $onProgress !== null && $onProgress($total, $total, 'dues');

        return $added;
    }

    /**
     * What to do when the student already has "Previous year pending fees"
     * lines this session and the sheet's previous-year rows pay $amount
     * (decided 2026-11-12, for the 2025-26 fees import):
     *
     *   - nothing entered: enter the sheet's total;
     *   - what is still owed covers the rows: leave it, the rows pay it;
     *   - one line still owed, nothing paid on it and nothing brought
     *     forward with it, but smaller than the rows: raise it - the line
     *     is taken off (PreviousYearDuesService::remove, which reverses its
     *     entries; nothing is deleted) and entered again for the sheet's
     *     total, keeping its year;
     *   - lines already paid, and paid only by earlier runs of this import
     *     (a row fixed and imported again): enter the new rows' total as a
     *     new line;
     *   - anything else (part paid at the counter, brought forward, several
     *     lines): leave the lines as they are; the rows that do not fit are
     *     left out with the reason, so the office decides on Collect fees.
     *
     * Runs inside the caller's transaction.
     *
     * @return array{skip: bool, for_year: ?string, note: string}
     */
    private function existingDues(Student $student, float $amount, string $rowsText, int $userId): array
    {
        $enter = ['skip' => false, 'for_year' => null, 'note' => ''];
        $skip = ['skip' => true, 'for_year' => null, 'note' => ''];
        $lines = $this->dues->lines($student);

        if ($lines === []) {
            return $enter;
        }

        $owed = Money::paise(array_sum(array_map(fn (array $l) => (float) $l['outstanding'], $lines)));
        $open = array_values(array_filter($lines, fn (array $l) => (float) $l['outstanding'] > 0.004));

        if ($open !== [] && $owed + 0.004 >= $amount) {
            return $skip;
        }

        if (count($open) === 1 && (float) $open[0]['paid'] <= 0.004 && (float) $open[0]['carried'] <= 0.004) {
            $line = $open[0];

            $this->dues->remove(
                $line['id'],
                sprintf('Raised from %s to %s to match the fee payments sheet, %s', $this->rupees((float) $line['amount']), $this->rupees($amount), $rowsText),
                $userId,
            );

            return ['skip' => false, 'for_year' => $line['for_year'], 'note' => sprintf(' (in place of the %s entered before)', $this->rupees((float) $line['amount']))];
        }

        if ($open === [] && $this->settledOnlyByImport(array_map(fn (array $l) => $l['id'], $lines))) {
            return $enter;
        }

        $this->duesRefusals[$student->id] = $open === []
            ? __('Previous year fee: the previous year dues entered for this student (:amount) are already paid at the counter, so the import does not add more. If this is a different payment, add its dues on Collect fees -> Previous year dues, then import again.',
                [
                    'amount' => $this->rupees(Money::paise(array_sum(array_map(fn (array $l) => (float) $l['amount'], $lines)))),
                ],
            )
            : __('Previous year fee: only :owed is still owed on the previous year dues entered for this student, but the sheet pays :amount. Part of those dues is already paid or was brought forward, so the import does not change them. Change them on Collect fees -> Previous year dues, then import again.',
                [
                    'owed' => $this->rupees($owed),
                    'amount' => $this->rupees($amount),
                ],
            );

        return $skip;
    }

    /**
     * Whether nothing but this import's own rows paid or let off these lines:
     * no receipt from the counter, no waive off from anywhere else.
     *
     * @param  list<int>  $demandIds
     */
    private function settledOnlyByImport(array $demandIds): bool
    {
        $counter = FeeReceipt::query()
            ->issued()
            ->whereHas('lines', fn ($q) => $q->whereIn('fee_demand_id', $demandIds))
            ->where(fn ($q) => $q->whereNull('remark')->orWhere('remark', 'not like', self::REMARK.'%'))
            ->exists();

        $waived = FeeLedgerEntry::query()
            ->whereIn('fee_demand_id', $demandIds)
            ->ofType(FeeLedgerEntry::WAIVER)
            ->whereNull('reversal_of_id')
            ->whereDoesntHave('reversedBy')
            ->where('reason', 'not like', '%(Fee payments sheet row %')
            ->exists();

        return ! $counter && ! $waived;
    }

    // ------------------------------------------------------- transport fees

    /**
     * Enter each student's transport fee from the sheet's "Transport Fee"
     * rows (owner, 2026-11-18: "Transport Fee yea student wise add hoga like
     * previous year fees"): one transport line (TransportFeeService, as on
     * Collect fees -> Transport fees) of what the rows paid and let off,
     * dated the day of the first payment. The rows then pay it as receipts,
     * credited to the "Transport fees" income ledger. A line already there:
     * see existingTransport(). A row that would be left out anyway (wrong
     * student, no amount, a concession...) adds nothing.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, array{code: string, name: string}>  $modes
     * @return list<array<string, mixed>>
     */
    private function addTransportFees(array $rows, string $starts, string $ends, string $today, array $modes, ?User $by, ?callable $onProgress = null): array
    {
        $heads = FeeHead::query()->withTrashed()->get(['id', 'name', 'system_key']);
        $byStudent = [];

        foreach ($rows as $row) {
            if ($this->isPreviousYear($row) || ! $this->isTransport($row, $heads)) {
                continue;
            }

            if ($this->key((string) $row['session']) !== $this->key($this->sessionName)) {
                continue;
            }

            try {
                $basics = $this->basics($row, $starts, $ends, $today, $modes);
            } catch (DomainRefusal) {
                continue;
            }

            $student = $basics['student'];
            $amount = Money::paise($basics['amount'] + $basics['discount']);

            // match() leaves a concession on a one-off line out, so it adds nothing either.
            if ($amount <= 0.004 || $basics['concession'] > 0.004 || $this->alreadyImported($student, $row) !== null) {
                continue;
            }

            $byStudent[$student->id] ??= ['student' => $student, 'amount' => 0.0, 'rows' => [], 'date' => $row['date']];
            $byStudent[$student->id]['amount'] = Money::paise($byStudent[$student->id]['amount'] + $amount);
            $byStudent[$student->id]['rows'][] = $row['row'];
            $byStudent[$student->id]['date'] = min($byStudent[$student->id]['date'], $row['date']);
        }

        $clock = Carbon::getTestNow();
        $previousUser = auth()->user();
        $added = [];

        if ($by !== null) {
            auth()->setUser($by);
        }

        $total = count($byStudent);
        $done = 0;
        $onProgress !== null && $onProgress(0, $total, 'transport');

        try {
            foreach ($byStudent as $studentId => $entry) {
                $onProgress !== null && $done > 0 && $onProgress($done, $total, 'transport');
                $done++;
                $rowsText = (count($entry['rows']) > 1 ? 'rows ' : 'row ').implode(', ', $entry['rows']);
                // Entered the morning of the first payment, before its receipt.
                Carbon::setTestNow(Carbon::parse($entry['date'])->setTime(9, 0));

                try {
                    // Taking an old line off and entering the new one: both or neither.
                    $made = DB::transaction(function () use ($entry, $rowsText) {
                        $existing = $this->existingTransport($entry['student'], $entry['amount'], $rowsText);

                        if ($existing['skip']) {
                            return null;
                        }

                        return $this->transport->add(
                            $entry['student'],
                            number_format($entry['amount'], 2, '.', ''),
                            'From the fee payments sheet, '.$rowsText.$existing['note'],
                            $entry['date'],
                        );
                    });
                } catch (DomainRefusal $e) {
                    $this->transportRefusals[$studentId] = __('Transport fee: it could not be entered - :error', ['error' => $e->getMessage()]);

                    continue;
                }

                if ($made === null) {
                    continue;
                }

                $added[] = [
                    'student_id' => $studentId,
                    'admission_no' => $entry['student']->admission_no,
                    'name' => $entry['student']->fullName(),
                    'amount' => $entry['amount'],
                    'date' => $entry['date'],
                    'fee_demand_id' => $made,
                    'rows' => $entry['rows'],
                ];
            }
        } finally {
            Carbon::setTestNow($clock);
            $previousUser !== null ? auth()->setUser($previousUser) : auth()->forgetUser();
        }

        $onProgress !== null && $onProgress($total, $total, 'transport');

        return $added;
    }

    /**
     * What to do when the student already has a transport line this session
     * and the sheet's Transport Fee rows pay $amount - as existingDues():
     *
     *   - no line: enter the sheet's total;
     *   - what is still owed covers the rows: leave it, the rows pay it;
     *   - the line is unpaid but smaller than the rows: take it off (reversed,
     *     never deleted) and enter the sheet's total;
     *   - anything else (part paid at the counter, or already paid): leave
     *     it; the rows that do not fit are left out with the reason, so the
     *     office decides on Collect fees.
     *
     * Runs inside the caller's transaction.
     *
     * @return array{skip: bool, note: string}
     */
    private function existingTransport(Student $student, float $amount, string $rowsText): array
    {
        $lines = $this->transport->lines($student);

        if ($lines === []) {
            return ['skip' => false, 'note' => ''];
        }

        $owed = Money::paise(array_sum(array_map(fn (array $l) => $l['outstanding'], $lines)));

        if ($owed > 0.004 && $owed + 0.004 >= $amount) {
            return ['skip' => true, 'note' => ''];
        }

        $line = reset($lines);

        if (count($lines) === 1 && $line['paid'] <= 0.004) {
            $this->transport->remove(
                $line['id'],
                sprintf('Raised from %s to %s to match the fee payments sheet, %s', $this->rupees($line['amount']), $this->rupees($amount), $rowsText),
            );

            return ['skip' => false, 'note' => sprintf(' (in place of the %s entered before)', $this->rupees($line['amount']))];
        }

        $this->transportRefusals[$student->id] = $owed <= 0.004
            ? __('Transport fee: the transport fee given to this student (:amount) is already paid, so the import does not add more. Change it on Collect fees -> Transport fees, then import again.', ['amount' => $this->rupees($line['amount'])])
            : __('Transport fee: only :owed is still owed on the transport fee given to this student, but the sheet pays :amount. Part of it is already paid, so the import does not change it. Change it on Collect fees -> Transport fees, then import again.', ['owed' => $this->rupees($owed), 'amount' => $this->rupees($amount)]);

        return ['skip' => true, 'note' => ''];
    }

    /**
     * A "Transport Fee" row: its category names transport, and no fee head
     * of the school's own carries that name - a school that bills transport
     * through Fee setup keeps its instalments.
     *
     * @param  Collection<int, FeeHead>  $heads
     */
    private function isTransport(array $row, Collection $heads): bool
    {
        $category = $this->key((string) $row['category']);

        if (! in_array($category, ['transport', 'transport fee', 'transport fees', 'bus fee', 'bus fees', 'van fee', 'van fees'], true)) {
            return false;
        }

        return ! $heads->contains(fn (FeeHead $h) => $h->system_key === null && $this->key((string) $h->name) === $category);
    }

    /**
     * The year a previous-year row is for: its own session when that is an
     * earlier one ("2025-26"), else the session before this one in the ERP.
     */
    private function forYear(array $row): ?string
    {
        $session = trim((string) $row['session']);

        if ($session !== '' && $this->isEarlierSession($session)) {
            return $session;
        }

        return $this->dues->previousSession()?->name;
    }

    // -------------------------------------------------------------- matching

    /**
     * The bill(s) one row pays, or a DomainRefusal saying why it cannot come in.
     * The amount is taken off the in-memory balance here, so the next row of
     * the same bill sees what is left.
     *
     * @param  Collection<int, FeePlanInstalment>  $instalments
     * @param  Collection<int, FeeHead>  $heads
     * @param  array<string, array{code: string, name: string}>  $modes
     * @return array<string, mixed>
     */
    private function match(array $row, int $sessionId, string $sessionName, string $starts, string $ends, string $today, Collection $instalments, Collection $heads, array $modes): array
    {
        $basics = $this->basics($row, $starts, $ends, $today, $modes);
        ['student' => $student, 'amount' => $amount, 'mode' => $mode, 'fine' => $fine, 'concession' => $concession, 'discount' => $discount] = $basics;

        $already = $this->alreadyImported($student, $row);

        if ($already !== null) {
            throw new DomainRefusal(__('Already imported as :already.', ['already' => $already]));
        }

        $previousYear = $this->isPreviousYear($row);

        if ($previousYear && $concession > 0.004) {
            throw new DomainRefusal(__('A concession cannot be given on previous year fees. Put what was let off in the Discount column.'));
        }

        $transport = ! $previousYear && $this->isTransport($row, $heads);

        [$demands, $label] = match (true) {
            $previousYear => $this->previousYearDemands($student, $sessionId),
            $transport => $this->transportDemands($row, $student, $sessionId, $sessionName),
            default => $this->instalmentDemands($row, $student, $sessionId, $sessionName, $instalments, $heads),
        };

        if ($concession > 0.004 && collect($demands)->contains(fn (FeeDemand $d) => $d->isOneOff() || $d->isSplit())) {
            throw new DomainRefusal(__('A concession cannot be given on :fee. Put what was let off in the Discount column.', ['fee' => $label]));
        }

        $state = $this->state($student, $sessionId, $row['date']);
        $left = Money::paise(array_sum(array_map(fn (FeeDemand $d) => $state['balance'][$d->id] ?? 0.0, $demands)));
        $needed = Money::paise($amount + $concession + $discount);

        // Previous-year dues the import could not enter or raise: say why, not just "too much".
        if ($previousYear && $needed > $left + 0.004 && isset($this->duesRefusals[$student->id])) {
            throw new DomainRefusal($this->duesRefusals[$student->id]);
        }

        // A transport fee the import could not enter or raise: the same.
        if ($transport && $needed > $left + 0.004 && isset($this->transportRefusals[$student->id])) {
            throw new DomainRefusal($this->transportRefusals[$student->id]);
        }

        // Only a fine on the row: it is charged and paid on that fee even when the fee itself is paid.
        if ($left <= 0.004 && $needed > 0.004) {
            throw new DomainRefusal(__('Nothing is left to pay on :fee: it is already paid in the ERP or by an earlier row.', ['fee' => $label]));
        }

        if ($needed > $left + 0.004) {
            throw new DomainRefusal($concession + $discount > 0.004
                ? __('Paid :amount with :let_off let off (concession :concession, discount :discount) but only :left is left on :fee.',
                    [
                        'amount' => $this->rupees($amount),
                        'let_off' => $this->rupees(Money::paise($concession + $discount)),
                        'concession' => $this->rupees($concession),
                        'discount' => $this->rupees($discount),
                        'left' => $this->rupees($left),
                        'fee' => $label,
                    ],
                )
                : __('Paid :amount but only :left is left on :fee.', ['amount' => $this->rupees($amount), 'left' => $this->rupees($left), 'fee' => $label]));
        }

        // What is let off comes off first - the concession, then the discount -
        // oldest line first, as the counter gives it before the money is taken.
        $balance = fn (int $id) => $this->students[$student->id]['balance'][$id] ?? 0.0;
        $relief = ['concession' => [], 'discount' => []];

        foreach (['concession' => $concession, 'discount' => $discount] as $kind => $value) {
            $rest = $value;

            foreach ($demands as $demand) {
                $take = Money::paise(min($rest, $balance((int) $demand->id)));

                if ($take > 0.004) {
                    $relief[$kind][(int) $demand->id] = $take;
                    $this->students[$student->id]['balance'][$demand->id] = Money::paise($balance((int) $demand->id) - $take);
                    $rest = Money::paise($rest - $take);
                }
            }
        }

        $state = $this->students[$student->id];

        // Oldest first across the bill's lines (a quarter paid month by month has several).
        $allocation = [];
        $rest = $amount;
        foreach ($demands as $demand) {
            $take = Money::paise(min($rest, $state['balance'][$demand->id] ?? 0.0));

            if ($take > 0.004) {
                $allocation[$demand->id] = $take;
                $this->students[$student->id]['balance'][$demand->id] = Money::paise(($state['balance'][$demand->id] ?? 0.0) - $take);
                $rest = Money::paise($rest - $take);
            }
        }

        // Carried on: the lines are chosen in that order, but the counter's
        // collect() spreads a receipt oldest first over them - so the money
        // is put where collect() will put it, and the balances stay true.
        $note = null;
        if ($this->carry && count($allocation) > 1) {
            $chosen = collect($demands)->whereIn('id', array_keys($allocation))
                ->sortBy(fn (FeeDemand $d) => [$d->due_date?->toDateString(), (int) $d->id]);
            $allocation = [];
            $rest = $amount;

            foreach ($chosen as $demand) {
                $take = Money::paise(min($rest, $state['balance'][$demand->id] ?? 0.0));

                if ($take > 0.004) {
                    $allocation[$demand->id] = $take;
                    $rest = Money::paise($rest - $take);
                }
            }

            foreach (array_keys($allocation) as $id) {
                $this->students[$student->id]['balance'][$id] = Money::paise(($state['balance'][$id] ?? 0.0) - $allocation[$id]);
            }

            $byId = collect($demands)->keyBy('id');
            $note = __('Paid in order: :lines.', ['lines' => collect($allocation)
                ->map(fn (float $take, int $id) => $this->instalmentName($byId[$id]).' '.$this->rupees($take))
                ->implode(', ')]);
        }

        // The fine the school took goes on the first line the money pays (the
        // named one when only the fine was paid), and is paid with it: it
        // adds to that line and leaves it as it was.
        $fineDemandId = null;
        if ($fine > 0.004) {
            $fineDemandId = (int) (array_key_first($allocation) ?? $demands[0]->id);
            $allocation[$fineDemandId] = Money::paise(($allocation[$fineDemandId] ?? 0.0) + $fine);
        }

        // Every rupee the row takes off a line - paid, fine paid, let off -
        // for replaying the balances in date order.
        $taken = $allocation;
        foreach ($relief as $byDemand) {
            foreach ($byDemand as $id => $take) {
                $taken[$id] = Money::paise(($taken[$id] ?? 0.0) + $take);
            }
        }

        return [
            'student' => $student,
            'student_id' => $student->id,
            'erp_name' => $student->fullName(),
            'amount_value' => $amount,
            'fine_value' => $fine,
            'fine_demand_id' => $fineDemandId,
            'concession_value' => $concession,
            'discount_value' => $discount,
            'relief' => $relief,
            'mode_code' => $mode['code'],
            'mode_name' => $mode['name'],
            'label' => $label,
            'allocation' => $allocation,
            'taken' => $taken,
            'note' => $note,
        ];
    }

    /**
     * The checks every row passes before its fee is looked at: one student,
     * the same name, a date in this session, the figures, a known mode when
     * money came in - and, for a concession or a discount, that whoever
     * imports may give one at the counter.
     *
     * @param  array<string, array{code: string, name: string}>  $modes
     * @return array{student: Student, amount: float, mode: array{code: string, name: string}, fine: float, concession: float, discount: float}
     *
     * @throws DomainRefusal
     */
    private function basics(array $row, string $starts, string $ends, string $today, array $modes): array
    {
        $adm = $row['admission_no'];

        if ($adm === null) {
            throw new DomainRefusal(__('No admission number on the row.'));
        }

        $students = Student::query()->where('admission_no', $adm)->limit(2)->get();

        if ($students->isEmpty()) {
            throw new DomainRefusal(__('Admission no :admission_no is not in the ERP.', ['admission_no' => $adm]));
        }

        if ($students->count() > 1) {
            throw new DomainRefusal(__('Admission no :admission_no belongs to more than one student in the ERP.', ['admission_no' => $adm]));
        }

        /** @var Student $student */
        $student = $students->first();

        if ($row['name'] !== null && ! $this->sameName($student->fullName(), $row['name'])) {
            throw new DomainRefusal(__('Admission no :admission_no is :student in the ERP, but the sheet says :name.', ['admission_no' => $adm, 'student' => $student->fullName(), 'name' => $row['name']]));
        }

        if ($row['date'] === null) {
            throw new DomainRefusal($row['date_text'] === null ? __('No date on the row.') : __('":date" is not a date (use dd/mm/yyyy).', ['date' => $row['date_text']]));
        }

        if ($row['date'] < $starts || $row['date'] > $ends) {
            throw new DomainRefusal(__('Date :date is outside this session (:from to :to).', ['date' => $this->dmy($row['date']), 'from' => $this->dmy($starts), 'to' => $this->dmy($ends)]));
        }

        if ($row['date'] > $today) {
            throw new DomainRefusal(__('Date :date is in the future.', ['date' => $this->dmy($row['date'])]));
        }

        // Blank Amount Paid is nothing paid: a row may only let fees off.
        $amount = $row['amount_text'] === null ? 0.0 : $row['amount'];

        if ($amount === null || $amount < 0) {
            throw new DomainRefusal(__('Amount Paid ":amount" is not an amount.', ['amount' => $row['amount_text']]));
        }

        foreach (['fine' => 'Fine', 'concession' => 'Concession', 'discount' => 'Discount'] as $key => $column) {
            // Null is text that is not an amount (read()); a row without the column is 0.
            $value = array_key_exists($key, $row) ? $row[$key] : 0.0;

            if ($value === null || $value < 0) {
                throw new DomainRefusal(__(':column ":text" is not an amount.', ['column' => $column, 'text' => (string) ($row[$key.'_text'] ?? '')]));
            }
        }

        $amount = Money::paise($amount);
        $fine = Money::paise((float) $row['fine']);
        $concession = Money::paise((float) ($row['concession'] ?? 0.0));
        $discount = Money::paise((float) ($row['discount'] ?? 0.0));

        if ($amount + $fine + $concession + $discount <= 0.004) {
            throw new DomainRefusal(__('Nothing on the row: Amount Paid, Fine, Concession and Discount are all blank or 0.'));
        }

        $mode = ['code' => '', 'name' => '-'];

        if ($amount + $fine > 0.004) {
            $mode = $modes[$this->key((string) $row['mode'])] ?? null;

            if ($mode === null) {
                throw new DomainRefusal(__(
                    'Mode ":mode" is not one of the school\'s payment modes (:list).',
                    [
                        'mode' => (string) $row['mode'],
                        'list' => implode(', ', array_unique(array_map(fn (array $m) => $m['name'], $modes))),
                    ],
                ));
            }
        }

        // What the counter asks of whoever gives it (CollectFees).
        if ($concession > 0.004 && $this->by !== null && ! ($this->by->can('fees.concession') && $this->by->can('fees.concession:add'))) {
            throw new DomainRefusal(__('A concession is on the row, but you may not give concessions (Concession setup, Add). Ask someone who can, or clear the Concession column.'));
        }

        if ($discount > 0.004 && $this->by !== null && ! $this->by->can('fees.waive')) {
            throw new DomainRefusal(__('A discount is on the row, but you may not waive fees (Waive fees). Ask someone who can, or clear the Discount column.'));
        }

        return ['student' => $student, 'amount' => $amount, 'mode' => $mode, 'fine' => $fine, 'concession' => $concession, 'discount' => $discount];
    }

    private function isPreviousYear(array $row): bool
    {
        return str_contains($this->key((string) $row['category']), 'previous year')
            || str_contains($this->key((string) $row['type']), 'previous year')
            || $this->isEarlierSession((string) $row['session']);
    }

    /**
     * A row of a session before this one ("2025-26" in 2026-27) - money for
     * last year's fees taken this year, so it pays the previous-year dues
     * (owner, 2026-11-01: "yea wala previous year jeyse entry hoga current
     * session main").
     */
    private function isEarlierSession(string $session): bool
    {
        $year = fn (string $name) => preg_match('/^\s*(\d{4})/', $name, $m) ? (int) $m[1] : null;
        $row = $year($session);
        $current = $year($this->sessionName);

        return $row !== null && $current !== null && $row < $current;
    }

    /**
     * The student's open bill lines for "Nth Instalment (<name>)": the plan
     * instalment of that name (and number), on the head the category names
     * when it names one - otherwise the one head whose plan has it.
     *
     * @param  Collection<int, FeePlanInstalment>  $instalments
     * @param  Collection<int, FeeHead>  $heads
     * @return array{0: list<FeeDemand>, 1: string}
     */
    private function instalmentDemands(array $row, Student $student, int $sessionId, string $sessionName, Collection $instalments, Collection $heads): array
    {
        if ($this->key((string) $row['session']) !== $this->key($sessionName)) {
            throw new DomainRefusal($row['session'] === null
                ? __('No session on the row (this session is :session).', ['session' => $sessionName])
                : __('Session :row_session is not this session (:session).', ['row_session' => $row['session'], 'session' => $sessionName]));
        }

        $type = (string) $row['type'];

        if (! preg_match('/^\s*(\d+)\s*(?:st|nd|rd|th)?\.?\s*instal+ments?\s*\((.+)\)\s*$/iu', $type, $m)) {
            throw new DomainRefusal(__('Fees Type ":type" is not in the form "1st Instalment (April-June)".', ['type' => $type]));
        }

        $seq = (int) $m[1];
        $name = trim($m[2]);
        $named = $instalments->filter(fn (FeePlanInstalment $i) => $this->squash((string) $i->name) === $this->squash($name));

        if ($named->isEmpty()) {
            throw new DomainRefusal(__('There is no instalment called ":name" in the ERP\'s fee plans for this session.', ['name' => $name]));
        }

        $demands = FeeDemand::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->whereIn('fee_plan_instalment_id', $named->pluck('id'))
            ->whereNotIn('status', [FeeDemand::SPLIT])
            ->with('head')
            ->orderBy('due_date')->orderBy('id')
            ->get();

        // "Instalment Fee" names no head; a category that is a head's name picks
        // that head - every head of that name, as each fee chart has its own
        // (two "Tuition Fee" heads): the student's bill has only its own chart's.
        $headIds = $this->headIdsNamed($heads, (string) $row['category']);

        if ($headIds !== []) {
            $demands = $demands->whereIn('fee_head_id', $headIds)->values();
        } elseif (! $this->namesNoHead((string) $row['category'])) {
            // A fee the ERP does not have ("CBSE Registration Fee"): never put
            // it on whichever fee happens to share the instalment - a one-time
            // fee would land on the RTE fee (owner, 2026-11-16).
            throw new DomainRefusal(__('The ERP has no fee head called ":category", so this row is not imported. Add the fee head on Fee setup first.', ['category' => trim((string) $row['category'])]));
        }

        if ($demands->isEmpty()) {
            throw new DomainRefusal(__(':student has no ":name" fee to pay in the ERP.', ['student' => $student->fullName(), 'name' => $name]));
        }

        if ($demands->pluck('fee_head_id')->unique()->count() > 1) {
            throw new DomainRefusal(__(
                '":name" is an instalment of more than one fee (:list) for this student: put the fee head\'s name in Fee Category.',
                [
                    'name' => $name,
                    'list' => $demands->map(fn (FeeDemand $d) => $d->head?->name)->filter()->unique()->implode(', '),
                ],
            ));
        }

        /** @var FeeDemand $first */
        $first = $demands->first();
        $planSeq = (int) ($named->firstWhere('id', $first->fee_plan_instalment_id)->seq ?? $first->instalment_seq);

        if ($planSeq !== $seq) {
            throw new DomainRefusal(__('Fees Type says instalment :seq, but :name is instalment :plan_seq in the ERP.', ['seq' => $seq, 'name' => $name, 'plan_seq' => $planSeq]));
        }

        $label = ($first->head?->name ?? __('Fee')).' '.$name;

        if ($this->upTo) {
            // Instalments 1..N of the same plan, on the same head.
            $planId = $named->firstWhere('id', $first->fee_plan_instalment_id)?->fee_plan_id;
            $through = $instalments->where('fee_plan_id', $planId)->filter(fn (FeePlanInstalment $i) => (int) $i->seq <= $seq)->pluck('id');

            $demands = FeeDemand::query()
                ->where('student_id', $student->id)
                ->where('academic_session_id', $sessionId)
                ->where('fee_head_id', $first->fee_head_id)
                ->whereIn('fee_plan_instalment_id', $through)
                ->whereNotIn('status', [FeeDemand::SPLIT])
                ->with('head')
                ->orderBy('due_date')->orderBy('id')
                ->get();

            $label = __(':head up to :name', ['head' => $first->head?->name ?? __('Fee'), 'name' => $name]);
        } elseif ($this->carry) {
            // Every instalment of the same plan, on the same head: the named
            // one and the later ones first, then the earlier ones still owing
            // (owner, 2026-11-01: a "4th Instalment" row of a whole year's fee).
            $planId = $named->firstWhere('id', $first->fee_plan_instalment_id)?->fee_plan_id;
            $seqOf = $instalments->where('fee_plan_id', $planId)->mapWithKeys(fn (FeePlanInstalment $i) => [(int) $i->id => (int) $i->seq]);

            $demands = FeeDemand::query()
                ->where('student_id', $student->id)
                ->where('academic_session_id', $sessionId)
                ->where('fee_head_id', $first->fee_head_id)
                ->whereIn('fee_plan_instalment_id', $seqOf->keys())
                ->whereNotIn('status', [FeeDemand::SPLIT])
                ->with('head')
                ->get()
                ->sortBy(fn (FeeDemand $d) => [
                    ($seqOf[(int) $d->fee_plan_instalment_id] ?? 0) >= $seq ? 0 : 1,
                    $d->due_date?->toDateString(),
                    (int) $d->id,
                ])
                ->values();

            $label = __(':head :name (then the other instalments)', ['head' => $first->head?->name ?? __('Fee'), 'name' => $name]);
        }

        $open = $demands->where('status', FeeDemand::OPEN)->values();

        if ($open->isEmpty()) {
            throw new DomainRefusal("{$label} is no longer open in the ERP (".strtolower((string) $first->status).').');
        }

        return [$open->all(), $label];
    }

    /**
     * The student's transport line this session (Collect fees -> Transport
     * fees, or entered from the sheet). The row's Fees Type does not matter:
     * the year is one line.
     *
     * @return array{0: list<FeeDemand>, 1: string}
     */
    private function transportDemands(array $row, Student $student, int $sessionId, string $sessionName): array
    {
        if ($this->key((string) $row['session']) !== $this->key($sessionName)) {
            throw new DomainRefusal($row['session'] === null
                ? __('No session on the row (this session is :session).', ['session' => $sessionName])
                : __('Session :row_session is not this session (:session).', ['row_session' => $row['session'], 'session' => $sessionName]));
        }

        $ids = array_keys(array_filter($this->transport->lines($student, $sessionId), fn (array $l) => $l['outstanding'] > 0.004));
        $demands = $ids === [] ? collect() : FeeDemand::query()->whereKey($ids)->open()->orderBy('due_date')->orderBy('id')->get();

        if ($demands->isEmpty() && isset($this->transportRefusals[$student->id])) {
            throw new DomainRefusal($this->transportRefusals[$student->id]);
        }

        if ($demands->isEmpty()) {
            throw new DomainRefusal($this->transport->lines($student, $sessionId) === []
                ? __('Transport fee: no transport fee is given to this student. Tick "Add transport fees from the Transport Fee rows", or add it on Collect fees -> Transport fees first.')
                : __('Transport fee: the transport fee given to this student is already paid.'));
        }

        return [$demands->all(), TransportFeeService::HEAD_NAME];
    }

    /**
     * The student's "Previous year pending fees" line, when the office has
     * entered it (Collect fees -> Previous year dues).
     *
     * @return array{0: list<FeeDemand>, 1: string}
     */
    private function previousYearDemands(Student $student, int $sessionId): array
    {
        $demandIds = FeePreviousYearDue::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->whereNull('removed_at')
            ->whereNotNull('fee_demand_id')
            ->pluck('fee_demand_id');

        $demands = FeeDemand::query()->whereKey($demandIds)->open()->orderBy('due_date')->orderBy('id')->get();

        if ($demands->isEmpty() && isset($this->duesRefusals[$student->id])) {
            throw new DomainRefusal($this->duesRefusals[$student->id]);
        }

        if ($demands->isEmpty()) {
            throw new DomainRefusal(__('Previous year fee: no previous-year dues are entered for this student in the ERP. Add them on Collect fees -> Previous year dues first.'));
        }

        return [$demands->all(), FeePreviousYearDue::HEAD_NAME];
    }

    /**
     * What each of the student's open bill lines still owes - read once, the
     * first time the student comes up, as the counter would quote it without
     * a late fee; afterwards kept in memory as rows are taken off it.
     *
     * @return array{demands: Collection<int, FeeDemand>, balance: array<int, float>}
     */
    private function state(Student $student, int $sessionId, string $on): array
    {
        if (! isset($this->students[$student->id])) {
            $lines = $this->calculator->quote($student, $on, $sessionId, false)['lines'];
            $balance = [];

            // What a row may put on an instalment is never more than its
            // assigned fee still owes: a late fee this ERP charged is left
            // out, as collect() never takes it from imported money (owner,
            // 2026-11-25). The sheet's own Fine is added on top per row.
            foreach ($lines as $line) {
                $balance[(int) $line['demand']->id] = Money::paise(max(0.0, (float) $line['balance'] - (float) $line['fine_owing']));
            }

            $this->students[$student->id] = [
                'demands' => collect($lines)->map(fn (array $line) => $line['demand'])->keyBy('id'),
                'balance' => $balance,
            ];
        }

        return $this->students[$student->id];
    }

    // -------------------------------------------------------------- receipts

    /**
     * Rows of one student, one day, one mode become one receipt - unless the
     * counter's oldest-first spread of their total would not put the money
     * where the rows say (a part payment of an earlier instalment with a
     * later one), when each row is its own receipt.
     *
     * @param  list<array<string, mixed>>  $accepted
     * @return list<array<string, mixed>>
     */
    private function receipts(array $accepted): array
    {
        $groups = [];

        foreach ($accepted as $row) {
            $groups[$row['student_id'].'|'.$row['date'].'|'.$row['mode_code']][] = $row;
        }

        // Replayed group by group (they are in date order), so each check
        // sees the bill as it stood right after that day.
        $balance = $this->startBalances($accepted);
        $receipts = [];

        foreach ($groups as $rows) {
            $first = $rows[0];
            $intended = [];

            foreach ($rows as $row) {
                foreach ($row['allocation'] as $demandId => $take) {
                    $intended[$demandId] = Money::paise(($intended[$demandId] ?? 0.0) + $take);
                }

                foreach ($row['taken'] as $demandId => $take) {
                    $balance[$row['student_id']][$demandId] = Money::paise(($balance[$row['student_id']][$demandId] ?? 0.0) - $take);
                }
            }

            $receipt = fn (array $rows, array $alloc) => [
                'student' => $first['student'],
                'student_id' => $first['student_id'],
                'admission_no' => $first['admission_no'],
                'name' => $first['erp_name'],
                'date' => $first['date'],
                'mode_code' => $first['mode_code'],
                'mode_name' => $first['mode_name'],
                'demand_ids' => array_map('intval', array_keys($alloc)),
                'allocation' => $alloc,
                'total' => Money::paise(array_sum($alloc)),
                'rows' => $rows,
                'note' => null,
            ];

            // Only let off (no money): no receipt, the relief is posted on its day.
            if ($intended === [] || count($rows) === 1 || $this->spreadsAsIntended($first['student_id'], $intended, $balance[$first['student_id']])) {
                $receipts[] = $receipt($rows, $intended);

                continue;
            }

            foreach ($rows as $row) {
                $one = $receipt([$row], $row['allocation']);
                $one['note'] = __('Own receipt: one receipt for the day would have spread the money oldest first, not as the sheet says.');
                $receipts[] = $one;
            }
        }

        usort($receipts, fn (array $a, array $b) => [$a['date'], $a['rows'][0]['row']] <=> [$b['date'], $b['rows'][0]['row']]);

        return $receipts;
    }

    /**
     * Whether collect() - which spreads oldest first over the chosen lines -
     * lands each rupee where the rows put it: every line but the last must
     * be paid off in full.
     *
     * @param  array<int, float>  $intended
     * @param  array<int, float>  $after  each line's balance right after this receipt
     */
    private function spreadsAsIntended(int $studentId, array $intended, array $after): bool
    {
        $demands = $this->students[$studentId]['demands'];
        $ids = array_map('intval', array_keys($intended));
        usort($ids, fn (int $a, int $b) => [$demands[$a]->due_date?->toDateString(), $a] <=> [$demands[$b]->due_date?->toDateString(), $b]);

        $last = array_pop($ids);

        foreach ($ids as $id) {
            // Fully paid by this receipt: nothing of it left after the day.
            if (($after[$id] ?? 0.0) > 0.004) {
                return false;
            }
        }

        return $last !== null;
    }

    /**
     * What each line owed before the first row: what is left now plus every
     * accepted row's share of it.
     *
     * @param  list<array<string, mixed>>  $accepted
     * @return array<int, array<int, float>>
     */
    private function startBalances(array $accepted): array
    {
        $balance = [];

        foreach ($this->students as $id => $state) {
            $balance[$id] = $state['balance'];
        }

        foreach ($accepted as $row) {
            foreach ($row['taken'] as $demandId => $take) {
                $balance[$row['student_id']][$demandId] = Money::paise(($balance[$row['student_id']][$demandId] ?? 0.0) + $take);
            }
        }

        return $balance;
    }

    /**
     * "Collect fees in order" is not applied: say so on a row whose payment
     * leaves an earlier instalment of the student unpaid at that point.
     *
     * @param  list<array<string, mixed>>  $receipts
     */
    private function noteOrder(array &$receipts): void
    {
        // Replay the balances from before the first row, receipt by receipt (date order).
        $balance = $this->startBalances(array_merge(...array_map(fn (array $r) => $r['rows'], $receipts ?: [['rows' => []]])));

        foreach ($receipts as &$receipt) {
            $sid = $receipt['student_id'];
            $demands = $this->students[$sid]['demands'];

            foreach ($receipt['rows'] as $row) {
                foreach ($row['taken'] as $demandId => $take) {
                    $balance[$sid][$demandId] = Money::paise(($balance[$sid][$demandId] ?? 0.0) - $take);
                }
            }

            foreach ($receipt['rows'] as &$row) {
                if ($row['allocation'] === []) {
                    continue;
                }

                $earliest = collect(array_keys($row['allocation']))->map(fn ($id) => $demands[$id]->due_date?->toDateString())->min();
                $unpaid = [];

                foreach ($demands as $demand) {
                    if ($demand->due_date?->toDateString() < $earliest && ($balance[$sid][$demand->id] ?? 0.0) > 0.004) {
                        $unpaid[] = sprintf('%s %s', $demand->head?->name ?? __('Fee'), $this->instalmentName($demand));
                    }
                }

                if ($unpaid !== []) {
                    // Kept beside a carried-over note, never in place of it.
                    $row['note'] = trim(($row['note'] ?? '').' '.__('Earlier instalment still unpaid: :fees.', ['fees' => implode(', ', array_unique($unpaid))]));
                }
            }
            unset($row);
        }
        unset($receipt);
    }

    /**
     * Take the receipts through the counter's own collect(), each on its
     * own day. A receipt the ERP refuses is reported, its rows moved to the
     * rejected list, and the rest go on.
     *
     * @param  list<array<string, mixed>>  $receipts
     * @param  list<array<string, mixed>>  $rejected
     * @return list<array<string, mixed>>
     */
    private function write(array $receipts, User $by, array &$rejected, ?callable $onProgress = null): array
    {
        $previousUser = auth()->user();
        $banks = Ledger::query()->where('kind', Ledger::BANK)->where('is_active', true)->pluck('id');
        // The school's one bank account, as the old-ERP import does; with
        // several, accounts uses the payment mode's own ledger.
        $bankId = $banks->count() === 1 ? (int) $banks->first() : null;
        $written = [];

        $total = count($receipts);
        $onProgress !== null && $onProgress(0, $total, 'write');

        auth()->setUser($by);

        try {
            foreach ($receipts as $i => $receipt) {
                $onProgress !== null && $i > 0 && $onProgress($i, $total, 'write');
                $rows = array_column($receipt['rows'], 'row');

                try {
                    // The concession, discount and fine of each row, then the
                    // money - all or nothing for the receipt.
                    $made = DB::transaction(function () use ($receipt, $rows, $bankId) {
                        foreach ($receipt['rows'] as $row) {
                            $this->postRelief($row);
                        }

                        if ($receipt['total'] <= 0.004) {
                            $this->dropLateFees($receipt, null);

                            return null;
                        }

                        $made = $this->collection->collect($receipt['student'], $receipt['total'], [
                            'mode_code' => $receipt['mode_code'],
                            'deposit_ledger_id' => $receipt['mode_code'] !== 'CASH' ? $bankId : null,
                            'on' => $receipt['date'],
                            'demand_ids' => $receipt['demand_ids'],
                            'remark' => (count($rows) > 1 ? self::REMARK.'s ' : self::REMARK.' ').implode(', ', $rows),
                            // History: no late fee worked out - only the fine the
                            // sheet shows, posted above - and spread as the sheet says.
                            'fines' => false,
                            // Only the fine the sheet's rows show is taken as
                            // fine; a fine the ERP charged stays for the school
                            // to receive or waive (owner, 2026-11-20).
                            'fine_for' => $this->sheetFines($receipt['rows']),
                            'in_order' => false,
                        ]);

                        $this->dropLateFees($receipt, $made);

                        return $made;
                    });
                } catch (Throwable $e) {
                    foreach ($receipt['rows'] as $row) {
                        $rejected[] = $row + ['reason' => __('The ERP refused the payment: :error', ['error' => $e->getMessage()])];
                    }

                    continue;
                }

                if ($made === null) {
                    // Only let off: the entries, no receipt.
                    $receipt['receipt_no'] = null;
                    $receipt['note'] = trim(($receipt['note'] ?? '').' '.__('Let off only: no money, so no receipt.'));
                    $written[] = $receipt;

                    continue;
                }

                $receipt['receipt_no'] = $made->receipt_no;
                $receipt['receipt_id'] = $made->id;
                $receipt['fine_amount'] = (float) $made->fine_amount;
                $receipt['voucher_no'] = Voucher::query()->where('source_key', FeePoster::receiptKey($made->id))->value('number');

                if ($receipt['voucher_no'] === null) {
                    $receipt['note'] = trim(($receipt['note'] ?? '').' '.__('Not posted to accounts yet: run php artisan accounts:post-fees.'));
                }

                $written[] = $receipt;
            }
        } finally {
            $previousUser !== null ? auth()->setUser($previousUser) : auth()->forgetUser();
        }

        $onProgress !== null && $onProgress($total, $total, 'write');

        return $written;
    }

    // -------------------------------------------------------------- helpers

    /**
     * Take the unpaid late fee off every line this receipt's rows touched
     * whose fee is now cleared: the ERP charged it before it knew of the
     * payment (owner, 2026-12-30). The fine the sheet shows is paid by the
     * receipt, so it stays.
     *
     * @param  array<string, mixed>  $receipt
     */
    private function dropLateFees(array $receipt, ?FeeReceipt $made): void
    {
        $ids = [];

        foreach ($receipt['rows'] as $row) {
            array_push($ids, ...array_keys($row['taken']));
        }

        if ($made !== null) {
            array_push($ids, ...$made->lines()->pluck('fee_demand_id')->filter()->all());
        }

        foreach (FeeDemand::query()->whereKey(array_unique($ids))->get() as $demand) {
            $this->calculator->dropUnpaidFineOnCleared($demand);
        }
    }

    /**
     * The late fee a receipt's rows say was paid, by the line it was posted
     * on (postRelief) - the only fine collect() may take from the money.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, float>
     */
    private function sheetFines(array $rows): array
    {
        $fines = [];

        foreach ($rows as $row) {
            if (($row['fine_value'] ?? 0) > 0.004 && ($row['fine_demand_id'] ?? null) !== null) {
                $id = (int) $row['fine_demand_id'];
                $fines[$id] = Money::paise(($fines[$id] ?? 0.0) + (float) $row['fine_value']);
            }
        }

        return $fines;
    }

    /**
     * A row's concession (as one typed at the counter: FeeCounterConcessionService,
     * marked REF_COUNTER_CONCESSION so no rule's refresh takes it back), its
     * discount (a waiver, as Collect fees -> Waive off writes it) and its
     * fine (a late fee on the line the money pays first) - each dated the
     * row's day, its reason ending with the row so a second run finds it.
     * Neither concession nor discount goes to Accounts: the books are cash-basis.
     */
    private function postRelief(array $row): void
    {
        $mark = sprintf(self::ROW_MARK, (int) $row['row']);
        $why = fn (string $word) => mb_substr(trim(($row['remarks'] ?? null) ?: $word).' '.$mark, 0, 200);
        $demands = FeeDemand::query()->whereKey(array_keys($row['taken']))->get()->keyBy('id');

        foreach ($row['relief']['concession'] as $id => $amount) {
            $this->ledger->post(FeeLedgerEntry::CONCESSION, $demands[$id], $amount, $row['date'], $why('Concession'), FeeLedgerEntry::REF_COUNTER_CONCESSION);
        }

        foreach ($row['relief']['discount'] as $id => $amount) {
            $this->ledger->waive($demands[$id], $amount, $why('Discount'), $row['date']);
        }

        if ($row['fine_value'] > 0.004 && $row['fine_demand_id'] !== null) {
            $this->ledger->fine($demands[$row['fine_demand_id']], $row['fine_value'], $row['date'], 'Late fee '.$mark);
        }

        $given = Money::paise($row['concession_value'] + $row['discount_value']);

        if ($given > 0.004) {
            $this->activity->log('fee.imported.relief', sprintf(
                'Fee payments sheet row %d: %s let off for %s (concession %s, discount %s)',
                (int) $row['row'], $this->rupees($given), $row['erp_name'], $this->rupees($row['concession_value']), $this->rupees($row['discount_value']),
            ), $row['student']);
        }
    }

    /**
     * What this row already became, from an earlier run: one of the
     * student's receipts that day whose remark names the row - or, for a
     * row that only let fees off, its concession or discount entry.
     */
    private function alreadyImported(Student $student, array $row): ?string
    {
        $receipts = FeeReceipt::query()
            ->where('student_id', $student->id)
            ->whereDate('receipt_date', $row['date'])
            ->where('remark', 'like', self::REMARK.'%')
            ->issued()
            ->get(['receipt_no', 'remark']);

        foreach ($receipts as $receipt) {
            $numbers = array_map('intval', preg_split('/\D+/', (string) $receipt->remark, -1, PREG_SPLIT_NO_EMPTY) ?: []);

            if (in_array((int) $row['row'], $numbers, true)) {
                return __('receipt :number', ['number' => $receipt->receipt_no]);
            }
        }

        $entry = FeeLedgerEntry::query()
            ->where('student_id', $student->id)
            ->whereDate('value_date', $row['date'])
            ->whereIn('type', [FeeLedgerEntry::CONCESSION, FeeLedgerEntry::WAIVER])
            ->where('reason', 'like', '%'.sprintf(self::ROW_MARK, (int) $row['row']))
            ->whereNull('reversal_of_id')
            ->exists();

        return $entry ? __('a concession or discount on :date', ['date' => $this->dmy($row['date'])]) : null;
    }

    /**
     * The school's payment modes, found by code or by name ("online" is the
     * ONLINE mode, "Bank transfer" the BANK one); the name without its
     * bracket ("Online (gateway)") too.
     *
     * @return array<string, array{code: string, name: string}>
     */
    private function modes(): array
    {
        $modes = [];

        foreach ($this->lookups->options('payment_mode') as $code => $name) {
            $mode = ['code' => (string) $code, 'name' => (string) $name];
            $modes[$this->key((string) $code)] = $mode;
            $modes[$this->key((string) $name)] ??= $mode;
            $modes[$this->key((string) preg_replace('/\s*\(.*\)\s*$/', '', (string) $name))] ??= $mode;
        }

        return $modes;
    }

    /**
     * The heading positions, by the sheet's own headings.
     *
     * @param  list<string>  $headings
     * @return array<string, int>
     */
    private function columns(array $headings): array
    {
        $columns = [];

        foreach (self::COLUMNS as $key => $names) {
            foreach ($headings as $position => $heading) {
                if (in_array($this->key($heading), $names, true)) {
                    $columns[$key] = $position;

                    break;
                }
            }
        }

        $missing = array_diff(self::REQUIRED, array_keys($columns));

        if ($missing !== []) {
            throw new DomainRefusal(__('The sheet has no :columns column.', ['columns' => implode(', ', array_map(fn ($key) => '"'.ucfirst(str_replace('_', ' ', $key)).'"', $missing))]));
        }

        return $columns;
    }

    /**
     * The same child: every word of the shorter name is in the longer one
     * ("Kartik" is "Kartik Sharma"; "Bhuvi Mangal" is not "Vaidehi Dhakar").
     */
    private function sameName(string $erp, string $sheet): bool
    {
        $a = preg_split('/\s+/', $this->key($erp), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $b = preg_split('/\s+/', $this->key($sheet), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($a === [] || $b === []) {
            return false;
        }

        [$short, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];

        return array_diff($short, $long) === [];
    }

    private function instalmentName(FeeDemand $demand): string
    {
        $name = $demand->fee_plan_instalment_id !== null
            ? FeePlanInstalment::query()->whereKey($demand->fee_plan_instalment_id)->value('name')
            : null;

        return (string) ($name ?? $demand->instalmentLabel());
    }

    /** Lower case, letters and digits, single spaces. */
    /** "Instalment Fee" (or nothing): a category that names no head, so the instalment picks it. */
    /**
     * The fee heads the Fee Category names: the same name - or, when none has
     * it, a head whose name only adds a note in brackets at the end ("CBSE
     * Registration Fee (2026-27)" for "CBSE Registration Fee", Barrage
     * 2026-11-20).
     *
     * @param  Collection<int, FeeHead>  $heads
     * @return list<int>
     */
    private function headIdsNamed(Collection $heads, string $category): array
    {
        $wanted = $this->key($category);

        if ($wanted === '') {
            return [];
        }

        $ids = fn (Collection $found) => $found->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $exact = $heads->filter(fn (FeeHead $h) => $this->key((string) $h->name) === $wanted);

        if ($exact->isNotEmpty()) {
            return $ids($exact);
        }

        return $ids($heads->filter(fn (FeeHead $h) => $this->key((string) preg_replace('/(\s*\([^()]*\))+\s*$/u', '', (string) $h->name)) === $wanted));
    }

    private function namesNoHead(string $category): bool
    {
        return in_array($this->key($category), ['', 'instalment fee', 'installment fee', 'instalment fees', 'installment fees', 'instalment', 'installment'], true);
    }

    private function key(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($text)));
    }

    /** Letters and digits only: "July - Sept" is "julysept". */
    private function squash(string $text): string
    {
        return str_replace(' ', '', $this->key($text));
    }

    private function rupees(float $amount): string
    {
        return Money::rupees($amount, abs($amount - round($amount)) > 0.004);
    }

    private function dmy(string $date): string
    {
        return Carbon::parse($date)->format('d/m/Y');
    }

    // --------------------------------------------------------------- report

    /**
     * The totals of an import() result, for the screen and the console.
     *
     * @param  array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>, receipts: list<array<string, mixed>>, previous_dues: list<array<string, mixed>>}  $result
     * @return array{rows_in: int, rows_out: int, receipts: int, paid: float, fine: float, concession: float, discount: float, received: float, previous_dues: int, previous_dues_amount: float, transport_fees: int, transport_fees_amount: float, rejected_amount: float}
     */
    public static function totals(array $result): array
    {
        $in = collect($result['imported']);
        $receipts = collect($result['receipts'])->filter(fn (array $r) => (float) $r['total'] > 0.004);

        return [
            'rows_in' => $in->count(),
            'rows_out' => count($result['rejected']),
            'receipts' => $receipts->count(),
            'paid' => Money::paise((float) $in->sum('amount_value')),
            'fine' => Money::paise((float) $in->sum('fine_value')),
            'concession' => Money::paise((float) $in->sum('concession_value')),
            'discount' => Money::paise((float) $in->sum('discount_value')),
            'received' => Money::paise((float) $receipts->sum('total')),
            'previous_dues' => count($result['previous_dues'] ?? []),
            'previous_dues_amount' => Money::paise((float) collect($result['previous_dues'] ?? [])->sum('amount')),
            'transport_fees' => count($result['transport_fees'] ?? []),
            'transport_fees_amount' => Money::paise((float) collect($result['transport_fees'] ?? [])->sum('amount')),
            'rejected_amount' => Money::paise((float) collect($result['rejected'])->sum(fn (array $r) => (float) ($r['amount'] ?? 0))),
        ];
    }

    /**
     * The rows left out as the "not imported" workbook (NotImported): the
     * "Fee Payments" sheet's own columns in its own order, the rows as
     * typed, and a "Why not imported" column - to fix and upload again on
     * the same page (a row already brought in is never brought in twice).
     * Returns the kept file's id.
     *
     * @param  list<string>  $headings  the sheet's own headings
     * @param  array{rejected: list<array<string, mixed>>}  $result
     */
    public static function notImported(array $headings, array $result): string
    {
        $rejected = $result['rejected'];
        usort($rejected, fn (array $a, array $b) => (int) $a['row'] <=> (int) $b['row']);

        return NotImported::keep(FeePaymentTemplateService::SHEET, $headings, array_map(
            fn (array $r) => [(array) $r['cells'], NotImported::reason((int) $r['row'], (string) $r['reason'])],
            $rejected,
        ));
    }

    /**
     * The workbook of what came in (with its receipt) and what did not (the
     * row as the school typed it, and why).
     *
     * @param  list<string>  $headings  the sheet's own headings
     * @param  array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>}  $result
     */
    public static function report(string $target, array $headings, array $result): void
    {
        $imported = array_map(fn (array $r) => [
            $r['row'], $r['admission_no'], $r['erp_name'], $r['date'] !== null ? date('d/m/Y', (int) strtotime($r['date'])) : null,
            $r['label'], $r['amount_value'], $r['fine_value'] ?? 0, $r['concession_value'] ?? 0, $r['discount_value'] ?? 0,
            $r['mode_name'], $r['receipt_no'],
            trim(($r['note'] ?? '').' '.($r['receipt_note'] ?? '')) ?: null,
        ], $result['imported']);

        $rejected = array_map(fn (array $r) => [$r['row'], ...$r['cells'], $r['reason']], $result['rejected']);

        $columns = array_map(fn ($h, $i) => $h !== '' ? $h : __('Column :number', ['number' => $i + 1]), $headings, array_keys($headings));

        Sheet::writeBook($target, [
            [
                'name' => __('Imported'),
                'headings' => [__('Row'), __('Admission No.'), __('Student (ERP)'), __('Date'), __('Fee'), __('Amount Paid'), __('Fine'), __('Concession'), __('Discount'), __('Mode'), __('Receipt no.'), __('Note')],
                'rows' => $imported,
                'widths' => [3 => 26, 5 => 30, 12 => 70],
            ],
            [
                'name' => __('Not imported'),
                'headings' => [__('Row'), ...$columns, __('Reason')],
                'rows' => $rejected,
                'widths' => [count($columns) + 2 => 90],
            ],
        ]);
    }
}
