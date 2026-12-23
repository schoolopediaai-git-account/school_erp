<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\BankClearance;
use App\Models\Accounts\BankStatementLine;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Support\Accounts\ListSearch;
use App\Support\Context\AccountsContext;
use App\Support\Imports\Sheet;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Bank reconciliation (M10-23, plan §5.3).
 *
 * The books' bank ledger and the bank's statement disagree for a while for
 * ordinary reasons: a cheque deposited is in the books today and in the bank
 * in three days; a cheque issued is in the books today and in the bank when
 * the vendor presents it; the bank's charges and interest are in the bank
 * first and in the books only once somebody posts them.
 *
 * A bank ledger line is "cleared" when a BankClearance row says on which date
 * the bank passed it (voucher lines are append-only, so the mark lives beside
 * them). The statement is uploaded as CSV / Excel; lines are matched to book
 * lines by amount and a date within MATCH_DAYS, or by hand.
 *
 * Bank reconciliation statement (BRS), as of a date:
 *   balance as per books (debit positive)
 *   - deposits in the books the bank has not credited yet
 *   + payments in the books the bank has not debited yet
 *   + deposits on the statement not in the books (unmatched)
 *   - withdrawals on the statement not in the books (unmatched)
 *   = balance as per bank, which must equal the statement's closing balance.
 * A cancelled voucher and its reversal, both uncleared, net to nothing and
 * are left out of the uncleared items.
 */
class BankReconciliationService
{
    /** How many days either side of a statement line a book line may be dated and still auto-match. */
    public const MATCH_DAYS = 3;

    /** The columns a statement is read by; the first two and one of withdrawal / deposit are needed. */
    public const COLUMNS = ['date', 'description', 'reference', 'withdrawal', 'deposit', 'balance'];

    /** Headings banks use for each column, compared lower case. */
    private const HEADINGS = [
        'date' => ['date', 'txn date', 'tran date', 'transaction date', 'value date', 'posting date', 'value dt', 'txn. date'],
        'description' => ['description', 'narration', 'particulars', 'remarks', 'details', 'transaction details', 'transaction remarks'],
        'reference' => ['reference', 'ref no', 'ref no.', 'reference no', 'reference no.', 'chq no', 'chq. no.', 'cheque no', 'cheque no.', 'chq./ref.no.', 'ref no./cheque no.', 'utr', 'instrument no', 'chq/ref number'],
        'withdrawal' => ['withdrawal', 'withdrawals', 'withdrawal amt', 'withdrawal amt.', 'withdrawal amount', 'withdrawal (dr)', 'debit', 'debits', 'debit amount', 'dr', 'dr amount'],
        'deposit' => ['deposit', 'deposits', 'deposit amt', 'deposit amt.', 'deposit amount', 'deposit (cr)', 'credit', 'credits', 'credit amount', 'cr', 'cr amount'],
        'balance' => ['balance', 'closing balance', 'running balance', 'balance amt', 'balance (inr)', 'balance amount'],
    ];

    public function __construct(
        private readonly PostingService $posting,
        private readonly LedgerBalanceService $balances,
        private readonly ChartOfAccountsService $chart,
    ) {}

    /** @return Collection<int, Ledger> */
    public function bankLedgers(): Collection
    {
        $this->chart->ensureInstalled();

        return Ledger::query()->active()->ofKind(Ledger::BANK)->orderByRaw("system_key = 'bank' DESC")->orderBy('name')->get();
    }

    // ------------------------------------------------------------ statement upload

    /**
     * The heading row of a statement file and a first guess at which column
     * is which. Banks put a few lines of their own above the table, so the
     * heading row is the first of the top 30 that names a date and an amount.
     *
     * @return array{header_row: int, headings: list<string>, mapping: array<string, int|null>, preview: list<list<string>>}
     */
    public function inspect(string $path): array
    {
        $rows = [];
        foreach (Sheet::rows($path) as $number => $cells) {
            $rows[$number] = array_map(fn ($c) => (string) Sheet::text($c), $cells);
            if ($number >= 40) {
                break;
            }
        }

        $headerRow = 0;
        $mapping = array_fill_keys(self::COLUMNS, null);

        foreach (array_slice($rows, 0, 30, true) as $number => $cells) {
            $guess = $this->guess($cells);
            if ($guess['date'] !== null && ($guess['withdrawal'] !== null || $guess['deposit'] !== null)) {
                $headerRow = $number;
                $mapping = $guess;
                break;
            }
        }

        $headings = $rows[$headerRow] ?? [];

        return [
            'header_row' => $headerRow,
            'headings' => array_values($headings),
            'mapping' => $mapping,
            'preview' => array_values(array_slice(array_filter($rows, fn ($cells, $n) => $n > $headerRow && implode('', $cells) !== '', ARRAY_FILTER_USE_BOTH), 0, 3)),
        ];
    }

    /**
     * Read the statement into lines for one bank ledger. A line already
     * uploaded (same date, amounts, reference and description) is skipped, so
     * uploading overlapping statements is safe.
     *
     * Three passes, so a progress bar can follow them: read the sheet's rows,
     * check each one (date, amounts, already uploaded?), then save the good
     * lines. $onProgress($done, $total, $phase) with phase "read" (rows read,
     * total not known yet), "check" (rows checked) and "save" (lines saved).
     * Null does nothing.
     *
     * Every line that did not go in - a date or an amount that could not be
     * read, both sides filled, already uploaded - comes back in `left_out`
     * as it was on the statement, with why, under the statement's own
     * heading row (`headings`), for the "not imported" workbook. A total or
     * footer line (no date, no amount) and a line of nothing are not
     * transactions, so they are not in it.
     *
     * @param  array<string, int|string|null>  $mapping  column => position on the sheet
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return array{batch: string, imported: int, duplicates: int, problems: list<string>, headings: list<mixed>, left_out: list<array{line: int, cells: list<mixed>, reason: string}>}
     *
     * @throws DomainRefusal
     */
    public function import(int $ledgerId, string $path, int $headerRow, array $mapping, ?int $userId = null, ?callable $onProgress = null): array
    {
        $ledger = $this->bankLedger($ledgerId);
        $map = [];
        foreach (self::COLUMNS as $column) {
            $value = $mapping[$column] ?? null;
            $map[$column] = $value === null || $value === '' ? null : (int) $value;
        }

        if ($map['date'] === null) {
            throw DomainRefusal::forField('mapping.date', __('Say which column holds the date.'));
        }
        if ($map['withdrawal'] === null && $map['deposit'] === null) {
            throw DomainRefusal::forField('mapping.withdrawal', __('Say which column holds the withdrawals or the deposits.'));
        }

        // 1. Read: the rows under the heading, blank ones left out.
        $rows = [];
        $headings = [];
        foreach (Sheet::rows($path) as $number => $cells) {
            if ($number === $headerRow) {
                $headings = $cells;
            }

            if ($number <= $headerRow || Sheet::isBlankRow($cells)) {
                continue;
            }

            $rows[$number] = $cells;

            if ($onProgress !== null) {
                $onProgress(count($rows), null, 'read');
            }
        }

        // The total is known now: the read step ends on "N of N", which is
        // always sent (a count with no total is throttled).
        if ($onProgress !== null) {
            $onProgress(count($rows), count($rows), 'read');
        }

        $batch = (string) Str::ulid();
        $imported = 0;
        $duplicates = 0;
        $problems = [];
        $leftOut = [];

        DB::transaction(function () use ($ledger, $rows, $map, $batch, $userId, $onProgress, &$imported, &$duplicates, &$problems, &$leftOut) {
            // 2. Check: each row becomes a line to save, a problem, a duplicate or nothing.
            $lines = [];
            $checked = 0;
            $total = count($rows);

            foreach ($rows as $number => $cells) {
                if ($onProgress !== null) {
                    $onProgress($checked++, $total, 'check');
                }

                $line = $number + 1;
                $date = $this->date($cells[$map['date']] ?? null);
                $out = $map['withdrawal'] !== null ? $this->money($cells[$map['withdrawal']] ?? null) : '0.00';
                $in = $map['deposit'] !== null ? $this->money($cells[$map['deposit']] ?? null) : '0.00';

                if ($date === null) {
                    // A total or a footer row, not a transaction.
                    if ($out !== '0.00' || $in !== '0.00') {
                        if (count($problems) < 20) {
                            $problems[] = __('Line :n: the date could not be read.', ['n' => $line]);
                        }

                        $leftOut[] = ['line' => $line, 'cells' => $cells, 'reason' => __('The date could not be read. Write it as dd/mm/yyyy.')];
                    }

                    continue;
                }

                if ($out === null || $in === null) {
                    $problems[] = __('Line :n: the amount could not be read.', ['n' => $line]);
                    $leftOut[] = ['line' => $line, 'cells' => $cells, 'reason' => __('The amount could not be read. Write it as a number, like 1500.00.')];

                    continue;
                }

                // One column holding both: a negative figure is a withdrawal.
                if ($map['withdrawal'] === $map['deposit']) {
                    [$out, $in] = str_starts_with($in, '-') ? [ltrim($in, '-'), '0.00'] : ['0.00', $in];
                }
                $out = ltrim($out, '-');
                $in = ltrim($in, '-');

                if (bccomp($out, '0', 2) === 0 && bccomp($in, '0', 2) === 0) {
                    continue;
                }

                if (bccomp($out, '0', 2) > 0 && bccomp($in, '0', 2) > 0) {
                    $problems[] = __('Line :n has both a withdrawal and a deposit.', ['n' => $line]);
                    $leftOut[] = ['line' => $line, 'cells' => $cells, 'reason' => __('This line has both a withdrawal and a deposit. Keep one of them.')];

                    continue;
                }

                $description = $map['description'] !== null ? mb_substr((string) Sheet::text($cells[$map['description']] ?? null), 0, 300) : '';
                $reference = $map['reference'] !== null ? mb_substr((string) Sheet::text($cells[$map['reference']] ?? null), 0, 120) : '';
                $balance = $map['balance'] !== null ? $this->money($cells[$map['balance']] ?? null, true) : null;

                $earlier = BankStatementLine::query()
                    ->where('ledger_id', $ledger->id)
                    ->whereDate('txn_date', $date)
                    ->where('debit_amount', $out)
                    ->where('credit_amount', $in)
                    ->where('reference', $reference !== '' ? $reference : null)
                    ->where('description', $description !== '' ? $description : null)
                    ->where('batch', '<>', $batch)
                    ->orderBy('id')
                    ->first(['id', 'created_at']);

                if ($earlier !== null) {
                    $duplicates++;
                    $leftOut[] = ['line' => $line, 'cells' => $cells, 'reason' => $earlier->created_at !== null
                        ? __('Already uploaded on :date.', ['date' => $earlier->created_at->timezone('Asia/Kolkata')->format('d/m/Y')])
                        : __('Already uploaded.')];

                    continue;
                }

                $lines[] = [
                    'ledger_id' => $ledger->id,
                    'txn_date' => $date,
                    'description' => $description !== '' ? $description : null,
                    'reference' => $reference !== '' ? $reference : null,
                    'debit_amount' => $out,
                    'credit_amount' => $in,
                    'balance_amount' => $balance,
                    'imported_by' => $userId ?? auth()->id(),
                    'batch' => $batch,
                ];
            }

            if ($onProgress !== null) {
                $onProgress($total, $total, 'check');
            }

            // 3. Save the good lines. A duplicate is looked for in earlier
            // batches only, so saving after checking changes nothing.
            $count = count($lines);

            if ($onProgress !== null) {
                $onProgress(0, $count, 'save');
            }

            foreach ($lines as $attributes) {
                BankStatementLine::create($attributes);
                $imported++;

                if ($onProgress !== null) {
                    $onProgress($imported, $count, 'save');
                }
            }
        });

        return [
            'batch' => $batch,
            'imported' => $imported,
            'duplicates' => $duplicates,
            'problems' => array_slice($problems, 0, 20),
            'headings' => $headings,
            'left_out' => $leftOut,
        ];
    }

    // ------------------------------------------------------------ matching

    /**
     * Match every unmatched statement line of the ledger to an uncleared book
     * line of the same amount on the matching side, dated within MATCH_DAYS.
     * The closest date wins; a book line is used once.
     *
     * $onProgress($done, $total) per statement line looked at, for a
     * progress bar. Null does nothing.
     *
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return int how many were matched
     */
    public function autoMatch(int $ledgerId, ?int $userId = null, ?callable $onProgress = null): int
    {
        $ledger = $this->bankLedger($ledgerId);
        $matched = 0;

        $statement = $this->statementLines($ledger->id, onlyUnmatched: true)->get();
        if ($statement->isEmpty()) {
            return 0;
        }

        $book = $this->openLines($ledger->id)->get();
        $used = [];
        $total = $statement->count();

        foreach ($statement->values() as $index => $sLine) {
            if ($onProgress !== null) {
                $onProgress($index, $total);
            }

            $withdrawal = $sLine->isWithdrawal();
            $amount = $sLine->amount();
            $best = null;
            $bestGap = PHP_INT_MAX;

            foreach ($book as $bLine) {
                if (isset($used[$bLine->id])) {
                    continue;
                }

                // A withdrawal on the statement is a credit to the bank ledger.
                $bookAmount = $withdrawal ? (string) $bLine->credit_amount : (string) $bLine->debit_amount;
                if (bccomp($bookAmount, $amount, 2) !== 0) {
                    continue;
                }

                $gap = (int) abs(CarbonImmutable::parse($bLine->voucher_date)->diffInDays($sLine->txn_date, false));
                if ($gap <= self::MATCH_DAYS && $gap < $bestGap) {
                    $best = $bLine;
                    $bestGap = $gap;
                }
            }

            if ($best !== null) {
                $used[$best->id] = true;
                $this->clear($best->id, $sLine->txn_date, $sLine->id, $userId);
                $matched++;
            }
        }

        if ($onProgress !== null) {
            $onProgress($total, $total);
        }

        return $matched;
    }

    /**
     * Mark a bank ledger line cleared on a date, optionally against the
     * statement line it matched. Clearing an already cleared line returns
     * the existing mark.
     *
     * @throws DomainRefusal
     */
    public function clear(int $voucherLineId, CarbonInterface|string $date, ?int $statementLineId = null, ?int $userId = null): BankClearance
    {
        $line = VoucherLine::query()->with('voucher:id,status')->find($voucherLineId);
        if ($line === null || ! in_array($line->voucher?->status, Voucher::COUNTED, true)) {
            throw new DomainRefusal(__('That entry is not in the books.'));
        }

        if (! Ledger::query()->whereKey($line->ledger_id)->where('kind', Ledger::BANK)->exists()) {
            throw new DomainRefusal(__('Only a bank account entry can be cleared.'));
        }

        $statement = null;
        if ($statementLineId !== null) {
            $statement = BankStatementLine::query()->where('ledger_id', $line->ledger_id)->find($statementLineId);
            if ($statement === null) {
                throw new DomainRefusal(__('That statement line is not of this bank account.'));
            }
        }

        $existing = BankClearance::query()->where('voucher_line_id', $line->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($line, $date, $statement, $userId) {
                $clearance = BankClearance::create([
                    'voucher_line_id' => $line->id,
                    'cleared_on' => CarbonImmutable::parse($date)->toDateString(),
                    'statement_line_id' => $statement?->id,
                    'created_by' => $userId ?? auth()->id(),
                ]);

                if ($statement !== null && $statement->matched_voucher_line_id === null) {
                    $statement->forceFill(['matched_voucher_line_id' => $line->id])->save();
                }

                return $clearance;
            });
        } catch (UniqueConstraintViolationException) {
            return BankClearance::query()->where('voucher_line_id', $line->id)->firstOrFail();
        }
    }

    /** Take the cleared mark off a line, and its statement line's match with it. */
    public function unclear(int $voucherLineId): void
    {
        DB::transaction(function () use ($voucherLineId) {
            $clearance = BankClearance::query()->where('voucher_line_id', $voucherLineId)->lockForUpdate()->first();
            if ($clearance === null) {
                return;
            }

            BankStatementLine::query()->where('matched_voucher_line_id', $voucherLineId)->update(['matched_voucher_line_id' => null]);

            if ($clearance->statement_line_id !== null) {
                // Another book line cleared against the same statement line keeps it matched.
                $other = BankClearance::query()->where('statement_line_id', $clearance->statement_line_id)->where('id', '<>', $clearance->id)->value('voucher_line_id');
                if ($other !== null) {
                    BankStatementLine::query()->whereKey($clearance->statement_line_id)->update(['matched_voucher_line_id' => $other]);
                }
            }

            $clearance->delete();
        });
    }

    /**
     * Post a statement line that is not in the books yet - bank charges (a
     * withdrawal) or interest (a deposit) - and clear it at once.
     *
     * @throws DomainRefusal
     */
    public function postFromStatement(int $statementLineId, ?int $userId = null): Voucher
    {
        $sLine = BankStatementLine::query()->find($statementLineId);
        if ($sLine === null) {
            throw new DomainRefusal(__('That statement line is not there any more.'));
        }

        if ($this->isMatched($sLine)) {
            throw new DomainRefusal(__('That statement line is already matched to an entry in the books.'));
        }

        $narration = mb_substr(trim(($sLine->isWithdrawal() ? __('Bank charges') : __('Bank interest')).': '.($sLine->description ?? $sLine->reference ?? '')), 0, 500);
        $extra = [
            'source_key' => "bank_statement_line:{$sLine->id}:posted",
            'source_type' => 'bank_statement_line',
            'source_id' => $sLine->id,
            'created_by' => $userId ?? auth()->id(),
        ];

        return DB::transaction(function () use ($sLine, $narration, $extra, $userId) {
            $voucher = $sLine->isWithdrawal()
                ? $this->posting->expense($this->chart->ledgerId('bank_charges'), $sLine->amount(), $sLine->ledger_id, $sLine->txn_date, $narration, $extra)
                : $this->posting->income($this->chart->ledgerId('bank_interest'), $sLine->amount(), $sLine->ledger_id, $sLine->txn_date, $narration, $extra);

            foreach ($this->bankLinesOf($voucher) as $line) {
                if ($line->ledger_id === $sLine->ledger_id) {
                    $this->clear($line->id, $sLine->txn_date, $sLine->id, $userId);
                }
            }

            return $voucher;
        });
    }

    /** @return Collection<int, VoucherLine> the voucher's lines on bank ledgers */
    public function bankLinesOf(Voucher $voucher): Collection
    {
        return VoucherLine::query()
            ->where('voucher_id', $voucher->id)
            ->whereIn('ledger_id', Ledger::query()->where('kind', Ledger::BANK)->select('id'))
            ->get();
    }

    // ------------------------------------------------------------ lists

    /**
     * Statement lines of a ledger, oldest first.
     *
     * @return Builder<BankStatementLine>
     */
    public function statementLines(int $ledgerId, CarbonInterface|string|null $from = null, CarbonInterface|string|null $to = null, bool $onlyUnmatched = false, ?string $search = null): Builder
    {
        $term = ListSearch::clean($search);

        return BankStatementLine::query()
            ->where('ledger_id', $ledgerId)
            ->when($from !== null, fn ($q) => $q->where('txn_date', '>=', CarbonImmutable::parse($from)->toDateString()))
            ->when($to !== null, fn ($q) => $q->where('txn_date', '<=', CarbonImmutable::parse($to)->toDateString()))
            ->when($onlyUnmatched, fn ($q) => $q->whereNull('matched_voucher_line_id')
                ->whereNotIn('id', BankClearance::query()->whereNotNull('statement_line_id')->select('statement_line_id')))
            // The search box: the bank's description or reference (cheque / UTR number), or the amount.
            ->when($term !== '', function ($q) use ($term) {
                $like = ListSearch::like($term);
                $amount = ListSearch::amount($term);

                $q->where(function ($w) use ($like, $amount) {
                    $w->where('description', 'like', $like)->orWhere('reference', 'like', $like);

                    if ($amount !== null) {
                        $w->orWhere('debit_amount', $amount)->orWhere('credit_amount', $amount);
                    }
                });
            })
            ->orderBy('txn_date')
            ->orderBy('id');
    }

    /**
     * Book lines of the bank ledger the bank has not passed (as of a date),
     * with a cancelled voucher and its reversal left out when neither is
     * cleared - together they are nothing.
     *
     * @return Collection<int, VoucherLine>
     */
    public function uncleared(int $ledgerId, CarbonInterface|string|null $asOf = null, ?string $search = null): Collection
    {
        $lines = $this->openLines($ledgerId, $asOf)->with('voucher:id,number,type,status,narration,reversal_of_id,voucher_date')->get();

        $byVoucher = $lines->groupBy('voucher_id');
        $drop = [];

        foreach ($lines as $line) {
            $original = $line->voucher?->reversal_of_id;
            if ($original !== null && $byVoucher->has($original)) {
                $drop[$line->voucher_id] = true;
                $drop[$original] = true;
            }
        }

        return $this->matching($lines->reject(fn (VoucherLine $l) => isset($drop[$l->voucher_id]))->values(), $search);
    }

    /**
     * Recently cleared book lines, newest first, for un-ticking.
     *
     * @return Collection<int, VoucherLine>
     */
    public function recentlyCleared(int $ledgerId, CarbonInterface|string $from, CarbonInterface|string $to, ?string $search = null): Collection
    {
        $term = ListSearch::clean($search);

        return VoucherLine::query()
            ->select('voucher_lines.*', 'bank_clearances.cleared_on as cleared_on')
            ->join('bank_clearances', 'bank_clearances.voucher_line_id', '=', 'voucher_lines.id')
            ->where('bank_clearances.company_id', app(AccountsContext::class)->companyId())
            ->where('voucher_lines.ledger_id', $ledgerId)
            ->whereBetween('bank_clearances.cleared_on', [CarbonImmutable::parse($from)->toDateString(), CarbonImmutable::parse($to)->toDateString()])
            ->with('voucher:id,number,type,narration')
            // The search box, in the query so the 200 kept are 200 that match.
            ->when($term !== '', function ($q) use ($term) {
                $like = ListSearch::like($term);
                $amount = ListSearch::amount($term);

                $q->where(function ($w) use ($term, $like, $amount) {
                    $w->where('voucher_lines.narration', 'like', $like)
                        ->orWhereIn('voucher_lines.voucher_id', Voucher::query()->search($term)->select('vouchers.id'));

                    if ($amount !== null) {
                        $w->orWhere('voucher_lines.debit_amount', $amount)->orWhere('voucher_lines.credit_amount', $amount);
                    }
                });
            })
            ->orderByDesc('bank_clearances.cleared_on')
            ->orderByDesc('voucher_lines.id')
            ->limit(200)
            ->get();
    }

    // ------------------------------------------------------------ BRS

    /**
     * The bank reconciliation statement as of a date.
     *
     * @param  string|null  $statementClosing  the bank's closing balance as typed; null reads it from the last uploaded line that carries one
     * @return array{
     *   ledger: Ledger, as_of: string, books: string,
     *   deposits_not_credited: list<array{date: string, number: string, narration: ?string, amount: string}>, deposits_total: string,
     *   payments_not_debited: list<array{date: string, number: string, narration: ?string, amount: string}>, payments_total: string,
     *   bank_credits: list<array{date: string, description: ?string, amount: string}>, bank_credits_total: string,
     *   bank_debits: list<array{date: string, description: ?string, amount: string}>, bank_debits_total: string,
     *   per_bank: string, statement_closing: ?string, statement_source: string, difference: ?string, agrees: ?bool
     * }
     */
    public function brs(int $ledgerId, CarbonInterface|string $asOf, ?string $statementClosing = null): array
    {
        $ledger = $this->bankLedger($ledgerId);
        $day = CarbonImmutable::parse($asOf)->toDateString();
        $books = $this->balances->balance($ledger->id, $day);

        $deposits = [];
        $payments = [];
        $depositsTotal = '0.00';
        $paymentsTotal = '0.00';

        foreach ($this->uncleared($ledger->id, $day) as $line) {
            $row = [
                'date' => CarbonImmutable::parse($line->voucher_date)->toDateString(),
                'number' => (string) $line->voucher?->number,
                'narration' => $line->narration ?? $line->voucher?->narration,
            ];

            if (bccomp((string) $line->debit_amount, '0', 2) > 0) {
                $deposits[] = $row + ['amount' => (string) $line->debit_amount];
                $depositsTotal = bcadd($depositsTotal, (string) $line->debit_amount, 2);
            } else {
                $payments[] = $row + ['amount' => (string) $line->credit_amount];
                $paymentsTotal = bcadd($paymentsTotal, (string) $line->credit_amount, 2);
            }
        }

        $credits = [];
        $debits = [];
        $creditsTotal = '0.00';
        $debitsTotal = '0.00';

        foreach ($this->statementLines($ledger->id, null, $day, onlyUnmatched: true)->get() as $sLine) {
            $row = ['date' => $sLine->txn_date->toDateString(), 'description' => $sLine->description ?? $sLine->reference];

            if ($sLine->isWithdrawal()) {
                $debits[] = $row + ['amount' => (string) $sLine->debit_amount];
                $debitsTotal = bcadd($debitsTotal, (string) $sLine->debit_amount, 2);
            } else {
                $credits[] = $row + ['amount' => (string) $sLine->credit_amount];
                $creditsTotal = bcadd($creditsTotal, (string) $sLine->credit_amount, 2);
            }
        }

        $perBank = bcadd(bcsub(bcadd(bcsub($books, $depositsTotal, 2), $paymentsTotal, 2), $debitsTotal, 2), $creditsTotal, 2);

        $source = 'typed';
        if ($statementClosing === null || trim($statementClosing) === '') {
            $statementClosing = BankStatementLine::query()
                ->where('ledger_id', $ledger->id)
                ->where('txn_date', '<=', $day)
                ->whereNotNull('balance_amount')
                ->orderByDesc('txn_date')
                ->orderByDesc('id')
                ->value('balance_amount');
            $statementClosing = $statementClosing !== null ? PostingService::amount((string) $statementClosing) : null;
            $source = $statementClosing !== null ? 'statement' : 'none';
        } else {
            $statementClosing = $this->money($statementClosing, true);
            if ($statementClosing === null) {
                throw DomainRefusal::forField('statement_closing', __('Enter the balance as a number.'));
            }
        }

        $difference = $statementClosing !== null ? bcsub($statementClosing, $perBank, 2) : null;

        return [
            'ledger' => $ledger,
            'as_of' => $day,
            'books' => $books,
            'deposits_not_credited' => $deposits,
            'deposits_total' => $depositsTotal,
            'payments_not_debited' => $payments,
            'payments_total' => $paymentsTotal,
            'bank_credits' => $credits,
            'bank_credits_total' => $creditsTotal,
            'bank_debits' => $debits,
            'bank_debits_total' => $debitsTotal,
            'per_bank' => $perBank,
            'statement_closing' => $statementClosing,
            'statement_source' => $source,
            'difference' => $difference,
            'agrees' => $difference !== null ? bccomp($difference, '0', 2) === 0 : null,
        ];
    }

    // ------------------------------------------------------------ internal

    public function isMatched(BankStatementLine $line): bool
    {
        return $line->matched_voucher_line_id !== null
            || BankClearance::query()->where('statement_line_id', $line->id)->exists();
    }

    /** @throws DomainRefusal */
    public function bankLedger(int $ledgerId): Ledger
    {
        $ledger = Ledger::query()->where('kind', Ledger::BANK)->find($ledgerId);
        if ($ledger === null) {
            throw DomainRefusal::forField('ledger_id', __('Choose a bank account.'));
        }

        return $ledger;
    }

    /**
     * Counted book lines of the ledger without a clearance on or before the
     * date (null: without any clearance).
     *
     * @return Builder<VoucherLine>
     */
    /**
     * The book lines a search keeps: its voucher matches (number, narration,
     * party, a ledger), its own narration has the term, or its amount is it.
     *
     * @param  Collection<int, VoucherLine>  $lines
     * @return Collection<int, VoucherLine>
     */
    private function matching(Collection $lines, ?string $search): Collection
    {
        $term = ListSearch::clean($search);

        if ($term === '' || $lines->isEmpty()) {
            return $lines;
        }

        $amount = ListSearch::amount($term);
        $vouchers = ListSearch::matchingVouchers($lines->map(fn (VoucherLine $l) => $l->voucher_id)->all(), $term);

        return $lines->filter(fn (VoucherLine $l) => isset($vouchers[$l->voucher_id])
            || ListSearch::textHas($term, $l->narration)
            || ListSearch::amountIs($amount, $l->debit_amount, $l->credit_amount))->values();
    }

    private function openLines(int $ledgerId, CarbonInterface|string|null $asOf = null): Builder
    {
        $day = $asOf !== null ? CarbonImmutable::parse($asOf)->toDateString() : null;

        return VoucherLine::query()
            ->select('voucher_lines.*')
            ->join('vouchers', 'vouchers.id', '=', 'voucher_lines.voucher_id')
            ->where('vouchers.company_id', app(AccountsContext::class)->companyId())
            ->where('voucher_lines.ledger_id', $ledgerId)
            ->whereIn('vouchers.status', Voucher::COUNTED)
            ->when($day !== null, fn ($q) => $q->where('voucher_lines.voucher_date', '<=', $day))
            ->whereNotExists(function ($q) use ($day) {
                $q->selectRaw('1')->from('bank_clearances')
                    ->whereColumn('bank_clearances.voucher_line_id', 'voucher_lines.id')
                    ->where('bank_clearances.company_id', app(AccountsContext::class)->companyId())
                    ->when($day !== null, fn ($w) => $w->where('bank_clearances.cleared_on', '<=', $day));
            })
            ->orderBy('voucher_lines.voucher_date')
            ->orderBy('voucher_lines.id');
    }

    private function guess(array $cells): array
    {
        $mapping = array_fill_keys(self::COLUMNS, null);

        foreach ($cells as $position => $cell) {
            $heading = Sheet::normal((string) $cell);
            if ($heading === '') {
                continue;
            }

            foreach (self::HEADINGS as $column => $names) {
                if ($mapping[$column] === null && in_array($heading, $names, true)) {
                    $mapping[$column] = (int) $position;
                    break;
                }
            }
        }

        return $mapping;
    }

    /** A statement date: what Sheet reads, plus the bank styles 02-Oct-2026, 02 Oct 26, 02/10/26. */
    private function date(mixed $cell): ?string
    {
        $date = Sheet::date($cell);
        if ($date !== null) {
            return $date;
        }

        $text = trim((string) Sheet::text($cell));
        foreach (['d-M-Y', 'd M Y', 'd-M-y', 'd M y', 'd/m/y', 'd-m-y', 'd.m.Y', 'M d, Y', 'd-M-Y H:i:s', 'd/m/Y H:i:s', 'Y-m-d H:i:s'] as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat('!'.$format, $text);
                if ($parsed !== null && $parsed->format($format) === $text) {
                    return $parsed->toDateString();
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * An amount from a statement cell: 1,23,456.50 / ₹ 500 / 500.00 Dr. Blank
     * is zero. Null when it is not a number. Negative kept only when $signed.
     */
    private function money(mixed $cell, bool $signed = false): ?string
    {
        if (is_int($cell) || is_float($cell)) {
            $value = number_format((float) $cell, 2, '.', '');
        } else {
            $text = (string) Sheet::text($cell);
            if ($text === '' || $text === '-') {
                return $signed ? null : '0.00';
            }

            $negative = (bool) preg_match('/(^-|^\(.*\)$|\bdr\.?$)/i', trim($text));
            $clean = (string) preg_replace('/[^0-9.]/', '', $text);
            if ($clean === '' || ! is_numeric($clean)) {
                return null;
            }

            $value = number_format((float) $clean, 2, '.', '');
            if ($negative && $value !== '0.00') {
                $value = '-'.$value;
            }
        }

        return $value;
    }
}
