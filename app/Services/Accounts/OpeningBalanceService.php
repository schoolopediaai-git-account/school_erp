<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\Voucher;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The balances the school brings into the ERP on its go-live day (M10-16).
 *
 * One journal (JV) carries them all. It is dated **the day before go-live**,
 * so that on the go-live day every report already opens with these balances:
 * a 1 April go-live puts the journal on 31 March of the previous financial
 * year (made automatically), and LedgerBalanceService::openingForYear() of
 * the new year returns exactly what was typed. Whatever does not balance goes
 * to "Opening balance difference", for the accountant to clear by journal.
 *
 * One live opening journal per school: to correct it, cancel it and post
 * again.
 */
class OpeningBalanceService
{
    public const SOURCE_TYPE = 'opening_balances';

    public function __construct(
        private readonly PostingService $posting,
        private readonly ChartOfAccountsService $chart,
    ) {}

    /**
     * @param  array<int, string|int|float>  $amounts  ledger_id => signed amount, debit positive
     *
     * @throws DomainRefusal
     */
    public function post(CarbonInterface|string $goLiveOn, array $amounts, ?int $userId = null): Voucher
    {
        $goLive = CarbonImmutable::parse($goLiveOn)->startOfDay();

        $live = Voucher::query()
            ->where('source_type', self::SOURCE_TYPE)
            ->where('status', Voucher::POSTED)
            ->first();

        if ($live) {
            throw new DomainRefusal(__('Opening balances are already posted (:number). Cancel that journal first to post them again.', ['number' => $live->number]));
        }

        $differenceId = $this->chart->ledgerId('opening_difference');
        $lines = [];
        $sum = '0.00';

        foreach ($amounts as $ledgerId => $amount) {
            $amount = PostingService::amount($amount);
            $cmp = bccomp($amount, '0', 2);

            if ($cmp === 0) {
                continue;
            }

            $sum = bcadd($sum, $amount, 2);
            $lines[] = $cmp > 0
                ? ['ledger_id' => (int) $ledgerId, 'debit' => $amount]
                : ['ledger_id' => (int) $ledgerId, 'credit' => ltrim($amount, '-')];
        }

        if ($lines === []) {
            throw DomainRefusal::forField('amounts', __('Enter at least one opening balance.'));
        }

        // The difference balances the journal: debits short means a credit
        // went missing, and the other way round.
        $cmp = bccomp($sum, '0', 2);
        if ($cmp !== 0) {
            $lines[] = $cmp > 0
                ? ['ledger_id' => $differenceId, 'credit' => $sum, 'narration' => __('Difference in opening balances')]
                : ['ledger_id' => $differenceId, 'debit' => ltrim($sum, '-'), 'narration' => __('Difference in opening balances')];
        }

        $attempt = Voucher::query()->where('source_type', self::SOURCE_TYPE)->count() + 1;

        $voucher = $this->posting->post([
            'type' => Voucher::JOURNAL,
            'voucher_date' => $goLive->subDay(),
            'narration' => __('Opening balances as on :date', ['date' => $goLive->format('d/m/Y')]),
            'source_key' => self::SOURCE_TYPE.':'.$attempt,
            'source_type' => self::SOURCE_TYPE,
            'created_by' => $userId ?? auth()->id(),
        ], $lines);

        AccountSetting::current()->fill(['go_live_on' => $goLive->toDateString()])->save();

        return $voucher;
    }
}
