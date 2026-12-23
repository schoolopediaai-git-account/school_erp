<?php

namespace App\Services\Accounts;

use App\Models\Accounts\Voucher;

/**
 * The search box on the line reports (cash book, bank book, Ledger Vouchers,
 * Group Vouchers) and on the Ledger Vouchers drawer: one rule, so the screen,
 * the Excel file and the PDF narrow the same lines.
 *
 * A line stays when its voucher matches Voucher::scopeSearch() - number,
 * narration, party, any line's narration or ledger name, the voucher total -
 * or when the line itself carries the typed text (a cell of the report row)
 * or, for a typed amount, the typed figure as its own debit or credit.
 *
 * Only the lines are narrowed. The opening and closing balances and the
 * running balance on each line stay the books' own figures: a search picks
 * lines to look at, it does not re-cast the account.
 */
class VoucherLineSearch
{
    /** The typed figure as a two-decimal string, or null when it is not an amount. */
    public static function amount(string $term): ?string
    {
        $term = trim($term);

        return preg_match('/^\d[\d,]*(\.\d{1,2})?$/', $term) === 1 ? bcadd(str_replace(',', '', $term), '0', 2) : null;
    }

    /**
     * The voucher ids, of those given, that the term finds.
     *
     * @param  list<int>  $voucherIds
     * @return array<int, true>
     */
    public function matchingVouchers(array $voucherIds, string $term): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($voucherIds)), 1000) as $chunk) {
            Voucher::query()->whereKey($chunk)->search($term)->pluck('id')
                ->each(function ($id) use (&$found) {
                    $found[(int) $id] = true;
                });
        }

        return $found;
    }

    /**
     * Ledger Vouchers drawer lines (LedgerBalanceService::statement() rows),
     * narrowed to the term. An empty term returns them as they are.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function statementRows(array $rows, ?string $term): array
    {
        $term = trim((string) $term);

        if ($term === '' || $rows === []) {
            return $rows;
        }

        $vouchers = $this->matchingVouchers(array_map(fn (array $r) => (int) $r['voucher_id'], $rows), $term);
        $amount = self::amount($term);
        $needle = mb_strtolower($term);

        return array_values(array_filter($rows, function (array $r) use ($vouchers, $amount, $needle) {
            if (isset($vouchers[(int) $r['voucher_id']])) {
                return true;
            }

            if ($amount !== null && (bccomp((string) $r['debit'], $amount, 2) === 0 || bccomp((string) $r['credit'], $amount, 2) === 0)) {
                return true;
            }

            return str_contains(mb_strtolower((string) $r['number'].' '.(string) ($r['narration'] ?? '')), $needle);
        }));
    }

    /**
     * A line report's table (AccountReportService::table()) with its body -
     * the rows between the opening line and the two totals lines - narrowed
     * to the term. The opening, the period total and the closing stay.
     *
     * @param  array<string, mixed>  $table
     * @return array<string, mixed>
     */
    public function tableRows(array $table, ?string $term): array
    {
        $term = trim((string) $term);

        /** @var list<array<string, mixed>> $all */
        $all = $table['rows'];

        if ($term === '' || count($all) < 3) {
            return $table;
        }

        $body = array_slice($all, 1, -2);
        $vouchers = $this->matchingVouchers(array_values(array_filter(array_map(fn (array $r) => isset($r['voucher_id']) ? (int) $r['voucher_id'] : null, $body))), $term);
        $amount = self::amount($term);
        $needle = mb_strtolower($term);

        // Text is looked for in the words columns (voucher, type, ledger,
        // particulars, narration); a typed amount in the debit and credit
        // columns only - the running balance and Dr/Cr are not an entry's
        // own figures, and the date has its own From-To.
        $moneyAt = [];
        $textAt = [];
        foreach ($table['columns'] as $i => $col) {
            if (in_array($col['label'], [__('Debit'), __('Credit')], true)) {
                $moneyAt[] = $i;
            } elseif (! ($col['money'] ?? false) && ! ($col['balance'] ?? false) && ! in_array($col['label'], [__('Dr/Cr'), __('Date')], true)) {
                $textAt[] = $i;
            }
        }

        $keep = array_filter($body, function (array $r) use ($vouchers, $amount, $needle, $moneyAt, $textAt) {
            if (isset($r['voucher_id']) && isset($vouchers[(int) $r['voucher_id']])) {
                return true;
            }

            foreach ($r['cells'] as $i => $cell) {
                if ($cell === null) {
                    continue;
                }

                if ($amount !== null && in_array($i, $moneyAt, true) && is_numeric($cell) && bccomp((string) $cell, $amount, 2) === 0) {
                    return true;
                }

                if (in_array($i, $textAt, true) && str_contains(mb_strtolower((string) $cell), $needle)) {
                    return true;
                }
            }

            return false;
        });

        $table['rows'] = array_merge([$all[0]], array_values($keep), array_slice($all, -2));

        return $table;
    }
}
