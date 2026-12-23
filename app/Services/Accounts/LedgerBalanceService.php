<?php

namespace App\Services\Accounts;

use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Support\Context\AccountsContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Balances, read from the voucher lines (M10-03). Nothing stores a balance.
 *
 * **Sign: debit positive.** A balance is SUM(debit) - SUM(credit), so Cash
 * and expenses come out positive, income and liabilities negative. A screen
 * shows the magnitude with "Dr" or "Cr" beside it (self::drCr()).
 *
 * Counts posted and cancelled vouchers - a cancelled one and its reversal
 * net to zero - and never pending or rejected ones (Voucher::COUNTED).
 * Every amount returned is a two-decimal string.
 */
class LedgerBalanceService
{
    /** Balance of a ledger at the end of a day (all lines up to and including it); null: everything. */
    public function balance(int $ledgerId, CarbonInterface|string|null $asOf = null): string
    {
        $row = $this->lines()
            ->where('voucher_lines.ledger_id', $ledgerId)
            ->when($asOf !== null, fn (Builder $q) => $q->where('voucher_lines.voucher_date', '<=', self::day($asOf)))
            ->selectRaw('COALESCE(SUM(voucher_lines.debit_amount), 0) AS dr, COALESCE(SUM(voucher_lines.credit_amount), 0) AS cr')
            ->toBase()
            ->first();

        return bcsub((string) $row->dr, (string) $row->cr, 2);
    }

    /**
     * What moved on a ledger between two dates, both included.
     *
     * @return array{debit: string, credit: string, net: string}
     */
    public function movement(int $ledgerId, CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        return $this->movements([$ledgerId], $from, $to)[$ledgerId];
    }

    /**
     * A ledger's balance as the financial year opens: every line dated
     * before its 1 April. For an income or expense ledger this is the
     * running total across years until the year-end close (M10-34) posts
     * its closing entry; a report of one year uses movement() for those.
     */
    public function openingForYear(int $ledgerId, FinancialYear $year): string
    {
        return $this->balance($ledgerId, CarbonImmutable::parse($year->starts_on)->subDay());
    }

    /**
     * Balances of many ledgers at once - a trial balance in one query.
     * Ledgers with no lines are absent; null ids: every ledger with lines.
     *
     * @param  list<int>|null  $ledgerIds
     * @return array<int, string> ledger_id => balance (debit positive)
     */
    public function balances(?array $ledgerIds = null, CarbonInterface|string|null $asOf = null): array
    {
        return $this->lines()
            ->when($ledgerIds !== null, fn (Builder $q) => $q->whereIn('voucher_lines.ledger_id', $ledgerIds))
            ->when($asOf !== null, fn (Builder $q) => $q->where('voucher_lines.voucher_date', '<=', self::day($asOf)))
            ->groupBy('voucher_lines.ledger_id')
            ->selectRaw('voucher_lines.ledger_id, SUM(voucher_lines.debit_amount) AS dr, SUM(voucher_lines.credit_amount) AS cr')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->ledger_id => bcsub((string) $r->dr, (string) $r->cr, 2)])
            ->all();
    }

    /**
     * Debits and credits of many ledgers between two dates. Every id asked
     * for is present, zeros included.
     *
     * @param  list<int>|null  $ledgerIds
     * @return array<int, array{debit: string, credit: string, net: string}>
     */
    public function movements(?array $ledgerIds, CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        $rows = $this->lines()
            ->when($ledgerIds !== null, fn (Builder $q) => $q->whereIn('voucher_lines.ledger_id', $ledgerIds))
            ->whereBetween('voucher_lines.voucher_date', [self::day($from), self::day($to)])
            ->groupBy('voucher_lines.ledger_id')
            ->selectRaw('voucher_lines.ledger_id, SUM(voucher_lines.debit_amount) AS dr, SUM(voucher_lines.credit_amount) AS cr')
            ->toBase()
            ->get()
            ->keyBy('ledger_id');

        $out = [];
        foreach ($ledgerIds ?? $rows->keys()->all() as $id) {
            $r = $rows->get($id);
            $dr = bcadd((string) ($r->dr ?? '0'), '0', 2);
            $cr = bcadd((string) ($r->cr ?? '0'), '0', 2);
            $out[(int) $id] = ['debit' => $dr, 'credit' => $cr, 'net' => bcsub($dr, $cr, 2)];
        }

        return $out;
    }

    /**
     * movements() for every calendar month from the month of $from to the
     * month of $to, in one query. Every month and every id asked for is
     * present, zeros included. Pass whole months: a month is counted from
     * the lines inside $from..$to only.
     *
     * @param  list<int>  $ledgerIds
     * @return array<string, array<int, array{debit: string, credit: string, net: string}>> 'Y-m' => ledger id => movement
     */
    public function monthlyMovements(array $ledgerIds, CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        $rows = $ledgerIds === [] ? collect() : $this->lines()
            ->whereIn('voucher_lines.ledger_id', $ledgerIds)
            ->whereBetween('voucher_lines.voucher_date', [self::day($from), self::day($to)])
            ->groupBy('ym', 'voucher_lines.ledger_id')
            ->selectRaw("DATE_FORMAT(voucher_lines.voucher_date, '%Y-%m') AS ym, voucher_lines.ledger_id, SUM(voucher_lines.debit_amount) AS dr, SUM(voucher_lines.credit_amount) AS cr")
            ->toBase()
            ->get()
            ->keyBy(fn ($r) => $r->ym.'|'.(int) $r->ledger_id);

        $out = [];
        $last = CarbonImmutable::parse($to)->format('Y-m');
        for ($month = CarbonImmutable::parse($from)->startOfMonth(); $month->format('Y-m') <= $last; $month = $month->addMonthNoOverflow()) {
            $ym = $month->format('Y-m');
            $out[$ym] = [];
            foreach ($ledgerIds as $id) {
                $r = $rows->get($ym.'|'.$id);
                $dr = bcadd((string) ($r->dr ?? '0'), '0', 2);
                $cr = bcadd((string) ($r->cr ?? '0'), '0', 2);
                $out[$ym][(int) $id] = ['debit' => $dr, 'credit' => $cr, 'net' => bcsub($dr, $cr, 2)];
            }
        }

        return $out;
    }

    /**
     * Many ledgers taken together, day by day between two dates: each day's
     * debits less credits. Days without lines are absent. The same sums as
     * adding up each ledger's statement() rows, in one query.
     *
     * @param  list<int>  $ledgerIds
     * @return array<string, string> 'Y-m-d' => net (debit positive)
     */
    public function dailyNet(array $ledgerIds, CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        if ($ledgerIds === []) {
            return [];
        }

        return $this->lines()
            ->whereIn('voucher_lines.ledger_id', $ledgerIds)
            ->whereBetween('voucher_lines.voucher_date', [self::day($from), self::day($to)])
            ->groupBy('voucher_lines.voucher_date')
            ->selectRaw('voucher_lines.voucher_date AS day, SUM(voucher_lines.debit_amount) AS dr, SUM(voucher_lines.credit_amount) AS cr')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($r) => [(string) $r->day => bcsub((string) $r->dr, (string) $r->cr, 2)])
            ->all();
    }

    /**
     * A ledger's statement: the balance brought forward, every line in the
     * range with a running balance, and the closing balance.
     *
     * @return array{opening: string, closing: string, rows: list<array{date: string, voucher_id: int, number: string, type: string, status: string, narration: ?string, debit: string, credit: string, balance: string}>}
     */
    public function statement(int $ledgerId, CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        $opening = $this->balance($ledgerId, CarbonImmutable::parse($from)->subDay());
        $running = $opening;

        $rows = $this->lines()
            ->where('voucher_lines.ledger_id', $ledgerId)
            ->whereBetween('voucher_lines.voucher_date', [self::day($from), self::day($to)])
            ->orderBy('voucher_lines.voucher_date')
            ->orderBy('voucher_lines.voucher_id')
            ->orderBy('voucher_lines.id')
            ->select([
                'voucher_lines.voucher_date', 'voucher_lines.voucher_id', 'voucher_lines.debit_amount',
                'voucher_lines.credit_amount', 'voucher_lines.narration AS line_narration',
                'vouchers.number', 'vouchers.type', 'vouchers.status', 'vouchers.narration',
            ])
            ->toBase()
            ->get()
            ->map(function ($r) use (&$running) {
                $running = bcadd($running, bcsub((string) $r->debit_amount, (string) $r->credit_amount, 2), 2);

                return [
                    'date' => (string) $r->voucher_date,
                    'voucher_id' => (int) $r->voucher_id,
                    'number' => (string) $r->number,
                    'type' => (string) $r->type,
                    'status' => (string) $r->status,
                    'narration' => $r->line_narration ?? $r->narration,
                    'debit' => bcadd((string) $r->debit_amount, '0', 2),
                    'credit' => bcadd((string) $r->credit_amount, '0', 2),
                    'balance' => $running,
                ];
            })
            ->all();

        return ['opening' => $opening, 'closing' => $running, 'rows' => $rows];
    }

    /**
     * A ledger's statement one page at a time, paged by the database: only
     * the page's lines are read, each with its voucher (eager-loaded), and
     * the running balance starts from one sum of the lines before the page,
     * so a ledger with thousands of lines costs one page.
     *
     * The search (VoucherLineSearch rules: the voucher's number, narration,
     * ledger and party names - Voucher::search() - a line's own narration,
     * or a typed amount on the debit or credit) narrows the lines; the
     * balances, opening and closing stay the ledger's own figures.
     *
     * lines: rows shaped like statement()'s; total: every line of the range.
     *
     * @return array{opening: string, closing: string, total: int, lines: LengthAwarePaginator}
     */
    public function statementPage(
        int $ledgerId,
        CarbonInterface|string $from,
        CarbonInterface|string $to,
        ?string $search = null,
        int $perPage = 100,
        string $pageName = 'page',
    ): array {
        $from = self::day($from);
        $to = self::day($to);
        $companyId = app(AccountsContext::class)->companyId();

        $opening = $this->balance($ledgerId, CarbonImmutable::parse($from)->subDay());

        $period = fn () => $this->lines()
            ->where('voucher_lines.ledger_id', $ledgerId)
            ->whereBetween('voucher_lines.voucher_date', [$from, $to]);

        $sums = $period()
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(voucher_lines.debit_amount), 0) AS dr, COALESCE(SUM(voucher_lines.credit_amount), 0) AS cr')
            ->toBase()
            ->first();
        $closing = bcadd($opening, bcsub((string) $sums->dr, (string) $sums->cr, 2), 2);

        $query = $period()
            ->select('voucher_lines.*')
            ->with('voucher:id,number,type,status,narration')
            ->orderBy('voucher_lines.voucher_date')
            ->orderBy('voucher_lines.voucher_id')
            ->orderBy('voucher_lines.id');

        $term = trim((string) $search);

        if ($term === '') {
            // A page is a run of lines in a row: the sum of every line of
            // the range before its first, once, and then line by line.
            $lines = $query->paginate($perPage, ['*'], $pageName);
            $first = $lines->first();
            $running = $first === null ? '0.00' : (string) $period()
                ->where(fn ($w) => $w
                    ->where('voucher_lines.voucher_date', '<', CarbonImmutable::parse($first->voucher_date)->toDateString())
                    ->orWhere(fn ($same) => $same
                        ->where('voucher_lines.voucher_date', CarbonImmutable::parse($first->voucher_date)->toDateString())
                        ->where(fn ($v) => $v
                            ->where('voucher_lines.voucher_id', '<', $first->voucher_id)
                            ->orWhere(fn ($line) => $line
                                ->where('voucher_lines.voucher_id', $first->voucher_id)
                                ->where('voucher_lines.id', '<', $first->id)))))
                ->selectRaw('COALESCE(SUM(voucher_lines.debit_amount - voucher_lines.credit_amount), 0) AS net')
                ->toBase()
                ->value('net');
            $running = bcadd($opening, $running, 2);

            $lines->through(function (VoucherLine $l) use (&$running) {
                $running = bcadd($running, bcsub((string) $l->debit_amount, (string) $l->credit_amount, 2), 2);

                return self::statementRow($l, $running);
            });
        } else {
            // A search leaves gaps between the lines shown, so each line's
            // balance is the sum of every line of the range up to it, in the
            // statement's order (date, voucher, line).
            $upTo = DB::table('voucher_lines AS l2')
                ->join('vouchers AS v2', 'v2.id', '=', 'l2.voucher_id')
                ->whereColumn('l2.school_id', 'voucher_lines.school_id')
                ->whereColumn('l2.company_id', 'voucher_lines.company_id')
                ->where('l2.ledger_id', $ledgerId)
                ->whereNull('l2.removed_at')
                ->where('v2.company_id', $companyId)
                ->whereIn('v2.status', Voucher::COUNTED)
                ->whereBetween('l2.voucher_date', [$from, $to])
                ->where(fn ($w) => $w
                    ->whereColumn('l2.voucher_date', '<', 'voucher_lines.voucher_date')
                    ->orWhere(fn ($same) => $same
                        ->whereColumn('l2.voucher_date', 'voucher_lines.voucher_date')
                        ->where(fn ($v) => $v
                            ->whereColumn('l2.voucher_id', '<', 'voucher_lines.voucher_id')
                            ->orWhere(fn ($line) => $line
                                ->whereColumn('l2.voucher_id', 'voucher_lines.voucher_id')
                                ->whereColumn('l2.id', '<=', 'voucher_lines.id')))))
                ->selectRaw('COALESCE(SUM(l2.debit_amount - l2.credit_amount), 0)');

            $amount = VoucherLineSearch::amount($term);
            $like = '%'.addcslashes($term, '\\%_').'%';

            $lines = $query
                ->selectSub($upTo, 'running')
                ->where(fn ($w) => $w
                    ->whereIn('voucher_lines.voucher_id', Voucher::query()->search($term)->select('vouchers.id'))
                    ->orWhere('voucher_lines.narration', 'like', $like)
                    ->when($amount !== null, fn ($q) => $q
                        ->orWhere('voucher_lines.debit_amount', $amount)
                        ->orWhere('voucher_lines.credit_amount', $amount)))
                ->paginate($perPage, ['*'], $pageName)
                ->through(fn (VoucherLine $l) => self::statementRow($l, bcadd($opening, (string) $l->running, 2)));
        }

        return ['opening' => $opening, 'closing' => $closing, 'total' => (int) $sums->n, 'lines' => $lines];
    }

    /**
     * One statement line, shaped like statement()'s rows.
     *
     * @return array{date: string, voucher_id: int, number: string, type: string, status: string, narration: ?string, debit: string, credit: string, balance: string}
     */
    private static function statementRow(VoucherLine $l, string $balance): array
    {
        return [
            'date' => CarbonImmutable::parse($l->voucher_date)->toDateString(),
            'voucher_id' => (int) $l->voucher_id,
            'number' => (string) $l->voucher?->number,
            'type' => (string) $l->voucher?->type,
            'status' => (string) $l->voucher?->status,
            'narration' => $l->narration ?? $l->voucher?->narration,
            'debit' => bcadd((string) $l->debit_amount, '0', 2),
            'credit' => bcadd((string) $l->credit_amount, '0', 2),
            'balance' => $balance,
        ];
    }

    /** 'Dr' or 'Cr' for a debit-positive balance; zero reads as 'Dr'. */
    public static function side(string $balance): string
    {
        return bccomp($balance, '0', 2) < 0 ? 'Cr' : 'Dr';
    }

    /**
     * A debit-positive balance the way Tally writes it: "12,500.00 Dr" /
     * "1,20,000.00 Cr" - Indian grouping, no rupee sign, from the string (no
     * float). The one formatter every Accounts screen, PDF and the voucher
     * screen use (M10-64). $blankZero: a zero balance reads as "—".
     */
    public static function drCr(?string $balance, bool $blankZero = false): string
    {
        $balance = bcadd($balance ?? '0', '0', 2);

        if ($blankZero && bccomp($balance, '0', 2) === 0) {
            return '—';
        }

        return self::grouped(ltrim($balance, '-')).' '.self::side($balance);
    }

    /** "120000.50" -> "1,20,000.50", without a float. */
    public static function grouped(string $amount): string
    {
        [$whole, $paise] = array_pad(explode('.', bcadd($amount, '0', 2)), 2, '00');
        $negative = str_starts_with($whole, '-');
        $whole = ltrim($whole, '-');

        if (strlen($whole) > 3) {
            $last = substr($whole, -3);
            $rest = substr($whole, 0, -3);
            $rest = (string) preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $whole = $rest.','.$last;
        }

        return ($negative ? '-' : '').$whole.'.'.$paise;
    }

    /**
     * Counted lines of the current accounts company, joined to their voucher.
     * VoucherLine's own scope pins voucher_lines to the company; the joined
     * vouchers are pinned too, so the join can never reach another company's.
     *
     * @return Builder<VoucherLine>
     */
    private function lines(): Builder
    {
        return VoucherLine::query()
            ->join('vouchers', 'vouchers.id', '=', 'voucher_lines.voucher_id')
            ->where('vouchers.company_id', app(AccountsContext::class)->companyId())
            ->whereIn('vouchers.status', Voucher::COUNTED);
    }

    private static function day(CarbonInterface|string $date): string
    {
        return CarbonImmutable::parse($date)->toDateString();
    }
}
