<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\CashClosing;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Support\Accounts\ListSearch;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Daily cash closing and the petty cash float (M10-21, plan §5.2 / §5.3).
 *
 * A closing compares what the books say the cash ledger holds at the end of
 * a day with what was counted. A difference is booked at once as a journal,
 * so after the closing the ledger agrees with the drawer:
 *  - shortage (counted less): Dr the shortage ledger, Cr the cash ledger;
 *  - excess (counted more): Dr the cash ledger, Cr the excess ledger.
 * The chart has no cash shortage / excess ledgers yet, so both go to
 * `suspense` (a current liability the accountant clears by a journal once the
 * cause is known). A ledger with system key `cash_shortage` / `cash_excess`
 * is used instead as soon as the chart has one.
 *
 * The petty cash top-up is a transfer from cash or bank of exactly what
 * brings petty cash back to the float set in accounts settings.
 */
class CashClosingService
{
    /** Indian notes and coins a drawer is counted in, largest first. */
    public const DENOMINATIONS = ['500', '200', '100', '50', '20', '10', '5', '2', '1'];

    public function __construct(
        private readonly PostingService $posting,
        private readonly LedgerBalanceService $balances,
        private readonly ChartOfAccountsService $chart,
    ) {}

    /** @return Collection<int, Ledger> the cash-kind ledgers (cash, petty cash, any added) */
    public function cashLedgers(): Collection
    {
        $this->chart->ensureInstalled();

        return Ledger::query()->active()->ofKind(Ledger::CASH)->orderByRaw("system_key = 'cash' DESC")->orderBy('name')->get();
    }

    /** What the books say the ledger holds at the end of the day. */
    public function expected(int $ledgerId, CarbonInterface|string $date): string
    {
        return $this->balances->balance($ledgerId, $date);
    }

    /**
     * Notes and coins => count, as the total in rupees. Unknown keys and
     * negative counts are refused.
     *
     * @param  array<string|int, mixed>  $denominations
     */
    public static function countOf(array $denominations): string
    {
        $total = '0.00';

        foreach ($denominations as $note => $count) {
            if ($count === '' || $count === null) {
                continue;
            }

            if (! in_array((string) $note, self::DENOMINATIONS, true) || ! preg_match('/^\d{1,6}$/', trim((string) $count))) {
                throw DomainRefusal::forField('denominations', __('Enter how many of each note or coin as a whole number.'));
            }

            $total = bcadd($total, bcmul((string) $note, (string) (int) $count, 2), 2);
        }

        return $total;
    }

    /**
     * Close a cash ledger for a day.
     *
     * @param  array<string|int, mixed>|null  $denominations  when counted note by note; the count is then their total
     *
     * @throws DomainRefusal
     */
    public function close(int $ledgerId, CarbonInterface|string $date, string|int|float|null $counted, ?array $denominations = null, ?string $reason = null, ?int $userId = null): CashClosing
    {
        $ledger = Ledger::query()->active()->ofKind(Ledger::CASH)->find($ledgerId);
        if ($ledger === null) {
            throw DomainRefusal::forField('ledger_id', __('Choose a cash or petty cash account.'));
        }

        $day = CarbonImmutable::parse($date)->startOfDay();
        if ($day->isAfter(CarbonImmutable::today())) {
            throw DomainRefusal::forField('closing_date', __('A day can only be closed once it has begun.'));
        }

        $denominations = $denominations !== null ? array_filter($denominations, fn ($c) => $c !== '' && $c !== null) : null;
        if ($denominations) {
            $counted = self::countOf($denominations);
        } elseif ($counted === null || $counted === '') {
            throw DomainRefusal::forField('counted_amount', __('Enter the cash counted.'));
        }

        $counted = PostingService::amount($counted);
        if (bccomp($counted, '0', 2) < 0) {
            throw DomainRefusal::forField('counted_amount', __('The cash counted cannot be less than nothing.'));
        }

        $reason = trim((string) $reason) !== '' ? mb_substr(trim((string) $reason), 0, 300) : null;

        try {
            return DB::transaction(function () use ($ledger, $day, $counted, $denominations, $reason, $userId) {
                if (CashClosing::query()->where('ledger_id', $ledger->id)->whereDate('closing_date', $day)->lockForUpdate()->exists()) {
                    throw DomainRefusal::forField('closing_date', __(':ledger is already closed for :date.', ['ledger' => $ledger->name, 'date' => $day->format('d/m/Y')]));
                }

                $expected = $this->expected($ledger->id, $day);
                $difference = bcsub($counted, $expected, 2);

                if (bccomp($difference, '0', 2) !== 0 && $reason === null) {
                    throw DomainRefusal::forField('reason', __('The count is :amount :way. Say why.', [
                        'amount' => number_format(abs((float) $difference), 2),
                        'way' => bccomp($difference, '0', 2) < 0 ? __('short') : __('over'),
                    ]));
                }

                $closing = CashClosing::create([
                    'ledger_id' => $ledger->id,
                    'closing_date' => $day->toDateString(),
                    'expected_amount' => $expected,
                    'counted_amount' => $counted,
                    'difference_amount' => $difference,
                    'denominations' => $denominations ?: null,
                    'reason' => $reason,
                    'created_by' => $userId ?? auth()->id(),
                ]);

                if (bccomp($difference, '0', 2) !== 0) {
                    $closing->voucher_id = $this->postDifference($closing, $ledger, $difference, $userId)->id;
                    $closing->save();
                }

                return $closing;
            });
        } catch (UniqueConstraintViolationException) {
            // Two people closed the same drawer at the same moment.
            throw DomainRefusal::forField('closing_date', __(':ledger is already closed for :date.', ['ledger' => $ledger->name, 'date' => $day->format('d/m/Y')]));
        }
    }

    /**
     * The ledger a shortage or an excess is booked to: the chart's own when it
     * has one, otherwise suspense.
     */
    public function differenceLedgerId(bool $shortage): int
    {
        $key = $shortage ? 'cash_shortage' : 'cash_excess';

        return (int) (Ledger::query()->active()->where('system_key', $key)->value('id') ?? $this->chart->ledgerId('suspense'));
    }

    /** @return array{ledger: Ledger, balance: string, float: string, top_up: string} */
    public function pettyCash(CarbonInterface|string|null $asOf = null): array
    {
        $ledger = $this->chart->ledger('petty_cash');
        $balance = $this->balances->balance($ledger->id, $asOf ?? CarbonImmutable::today());
        $float = PostingService::amount((string) AccountSetting::current()->petty_cash_float_amount);
        $topUp = bcsub($float, $balance, 2);

        return [
            'ledger' => $ledger,
            'balance' => $balance,
            'float' => $float,
            'top_up' => bccomp($topUp, '0', 2) > 0 ? $topUp : '0.00',
        ];
    }

    /**
     * Bring petty cash back to the float: a transfer of exactly the shortfall
     * as of the date, from the chosen cash or bank ledger. A second click
     * computes the same shortfall and so the same idempotency key - it
     * returns the first transfer rather than topping up twice.
     *
     * @throws DomainRefusal
     */
    public function topUp(int $fromLedgerId, CarbonInterface|string $date, ?int $userId = null): Voucher
    {
        $day = CarbonImmutable::parse($date)->startOfDay();
        $petty = $this->pettyCash($day);

        if ($fromLedgerId === $petty['ledger']->id || ! Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->whereKey($fromLedgerId)->exists()) {
            throw DomainRefusal::forField('from_ledger_id', __('Choose the cash or bank account the money comes from.'));
        }

        if (bccomp($petty['float'], '0', 2) <= 0) {
            throw new DomainRefusal(__('Set the petty cash float in accounts settings first.'));
        }

        if (bccomp($petty['top_up'], '0', 2) <= 0) {
            throw new DomainRefusal(__('Petty cash already holds the float of :amount.', ['amount' => number_format((float) $petty['float'], 2)]));
        }

        return $this->posting->transfer(
            $fromLedgerId,
            $petty['ledger']->id,
            $petty['top_up'],
            $day,
            __('Petty cash topped up to the float of :amount', ['amount' => number_format((float) $petty['float'], 2)]),
            [
                'source_key' => "petty_cash_topup:{$petty['ledger']->id}:{$day->toDateString()}:{$petty['balance']}",
                'source_type' => 'petty_cash_topup',
                'created_by' => $userId ?? auth()->id(),
            ],
        );
    }

    /**
     * The petty cash ledger's statement for a date range; with a search, only
     * the rows whose voucher matches (number, narration, party, a ledger) or
     * whose debit or credit is the typed amount. The balances stay those of
     * the whole statement.
     *
     * @return array{opening: string, closing: string, rows: list<array{date: string, voucher_id: int, number: string, type: string, status: string, narration: ?string, debit: string, credit: string, balance: string}>}
     */
    public function pettyStatement(CarbonInterface|string $from, CarbonInterface|string $to, ?string $search = null): array
    {
        $statement = $this->balances->statement($this->chart->ledger('petty_cash')->id, $from, $to);
        $term = ListSearch::clean($search);

        if ($term === '') {
            return $statement;
        }

        $amount = ListSearch::amount($term);
        $vouchers = ListSearch::matchingVouchers(array_column($statement['rows'], 'voucher_id'), $term);

        $statement['rows'] = array_values(array_filter($statement['rows'], fn (array $row) => isset($vouchers[$row['voucher_id']])
            || ListSearch::textHas($term, $row['number'], $row['narration'])
            || ListSearch::amountIs($amount, $row['debit'], $row['credit'])));

        return $statement;
    }

    /**
     * The closings of a date range, newest first.
     *
     * @return Collection<int, CashClosing>
     */
    public function closings(CarbonInterface|string $from, CarbonInterface|string $to, ?int $ledgerId = null, ?string $search = null): Collection
    {
        $term = ListSearch::clean($search);

        return CashClosing::query()
            ->with(['ledger:id,name', 'voucher:id,number,status', 'creator:id,name'])
            ->whereBetween('closing_date', [CarbonImmutable::parse($from)->toDateString(), CarbonImmutable::parse($to)->toDateString()])
            ->when($ledgerId !== null, fn ($q) => $q->where('ledger_id', $ledgerId))
            // The search box: the ledger, the difference's voucher number, the reason, or a figure.
            ->when($term !== '', function ($q) use ($term) {
                $like = ListSearch::like($term);
                $amount = ListSearch::amount($term);

                $q->where(function ($w) use ($like, $amount) {
                    $w->where('reason', 'like', $like)
                        ->orWhereHas('ledger', fn ($l) => $l->where('name', 'like', $like))
                        ->orWhereHas('voucher', fn ($v) => $v->where('number', 'like', $like));

                    if ($amount !== null) {
                        $w->orWhere('expected_amount', $amount)
                            ->orWhere('counted_amount', $amount)
                            ->orWhere('difference_amount', $amount)
                            ->orWhere('difference_amount', '-'.$amount);
                    }
                });
            })
            ->orderByDesc('closing_date')
            ->orderBy('ledger_id')
            ->get();
    }

    private function postDifference(CashClosing $closing, Ledger $ledger, string $difference, ?int $userId): Voucher
    {
        $shortage = bccomp($difference, '0', 2) < 0;
        $amount = ltrim($difference, '-');
        $other = $this->differenceLedgerId($shortage);

        $lines = $shortage
            ? [['ledger_id' => $other, 'debit' => $amount], ['ledger_id' => $ledger->id, 'credit' => $amount]]
            : [['ledger_id' => $ledger->id, 'debit' => $amount], ['ledger_id' => $other, 'credit' => $amount]];

        return $this->posting->post([
            'type' => Voucher::JOURNAL,
            'voucher_date' => $closing->closing_date->toDateString(),
            'narration' => mb_substr(($shortage ? __('Cash short in :ledger at closing', ['ledger' => $ledger->name]) : __('Cash over in :ledger at closing', ['ledger' => $ledger->name])).': '.$closing->reason, 0, 500),
            'source_key' => "cash_closing:{$closing->id}:difference",
            'source_type' => 'cash_closing',
            'source_id' => $closing->id,
            'created_by' => $userId ?? auth()->id(),
        ], $lines);
    }
}
