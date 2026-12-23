<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\OpeningBalanceService;
use App\Services\Accounts\PostingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The balances the school brings in on its go-live day (M10-16).
 *
 * Every asset, liability and fund ledger with a debit and a credit box; the
 * running difference shows as the accountant types, and whatever does not
 * balance goes to "Opening balance difference" when posted
 * (OpeningBalanceService). Once posted the journal is shown read-only; to
 * correct it, it is cancelled (a reversal, never an edit) and entered again,
 * starting from the old figures.
 */
class OpeningBalances extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    public string $goLiveOn = '';

    /** @var array<int|string, array{dr: string, cr: string}> ledger_id => typed amounts */
    public array $amounts = [];

    public bool $confirmingCancel = false;

    public string $cancelReason = '';

    public function mount(ChartOfAccountsService $chart): void
    {
        abort_unless(Gate::allows('accounts.opening-balances'), 403);

        $chart->ensureInstalled();

        $settings = AccountSetting::current();
        $this->goLiveOn = $settings->getAttribute('go_live_on')?->toDateString()
            ?? FinancialYearService::bounds(CarbonImmutable::today())[0];

        $this->fillFrom(null);
    }

    /** Empty boxes for every ledger, or the figures of an earlier opening journal. */
    private function fillFrom(?Voucher $voucher): void
    {
        $this->amounts = [];

        foreach ($this->ledgers() as $ledger) {
            $this->amounts[$ledger->id] = ['dr' => '', 'cr' => ''];
        }

        foreach ($voucher?->lines ?? [] as $line) {
            if (! isset($this->amounts[$line->ledger_id])) {
                continue;
            }

            $dr = (string) $line->getAttribute('debit_amount');
            $cr = (string) $line->getAttribute('credit_amount');
            $this->amounts[$line->ledger_id] = [
                'dr' => bccomp($dr, '0', 2) > 0 ? $dr : '',
                'cr' => bccomp($cr, '0', 2) > 0 ? $cr : '',
            ];
        }
    }

    /**
     * The ledgers that carry a balance across years: assets, liabilities and
     * funds (vendors and other parties are among them). Income and expense
     * start every year at nothing; the difference ledger is filled by the
     * journal itself.
     *
     * @return Collection<int, Ledger>
     */
    private function ledgers(): Collection
    {
        return Ledger::query()
            ->with('group')
            ->ofNature(AccountGroup::ASSET, AccountGroup::LIABILITY, AccountGroup::FUND)
            ->where(fn ($q) => $q->whereNull('system_key')->orWhere('system_key', '!=', 'opening_difference'))
            ->active()
            ->orderBy('account_group_id')
            ->orderBy('name')
            ->get();
    }

    private function liveJournal(): ?Voucher
    {
        return Voucher::query()
            ->where('source_type', OpeningBalanceService::SOURCE_TYPE)
            ->where('status', Voucher::POSTED)
            ->with('lines.ledger')
            ->first();
    }

    /** "12,000" or "₹12000.5" as typed -> '12000.50'; '' -> '0.00'; null when not an amount. */
    public static function clean(string $typed): ?string
    {
        $typed = str_replace([',', '₹', ' '], '', trim($typed));

        if ($typed === '') {
            return '0.00';
        }

        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $typed)) {
            return null;
        }

        return bcadd($typed, '0', 2);
    }

    /**
     * Debit and credit totals of what is typed so far; bad boxes count as 0.
     *
     * @return array{dr: string, cr: string, difference: string}
     */
    public function totals(): array
    {
        $dr = '0.00';
        $cr = '0.00';

        foreach ($this->amounts as $row) {
            $dr = bcadd($dr, self::clean((string) ($row['dr'] ?? '')) ?? '0', 2);
            $cr = bcadd($cr, self::clean((string) ($row['cr'] ?? '')) ?? '0', 2);
        }

        return ['dr' => $dr, 'cr' => $cr, 'difference' => bcsub($dr, $cr, 2)];
    }

    public function post(OpeningBalanceService $openings): void
    {
        abort_unless(Gate::allows('accounts.opening-balances:edit'), 403);
        $this->resetValidation();

        $this->validate(
            ['goLiveOn' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::today()->addYear()->toDateString()]],
            [],
            ['goLiveOn' => __('Books Beginning date')],
        );

        $signed = [];
        $bad = false;

        foreach ($this->amounts as $ledgerId => $row) {
            $dr = self::clean((string) ($row['dr'] ?? ''));
            $cr = self::clean((string) ($row['cr'] ?? ''));

            if ($dr === null) {
                $this->addError("amounts.$ledgerId.dr", __('Type an amount in rupees, like 12000 or 12000.50.'));
                $bad = true;
            }
            if ($cr === null) {
                $this->addError("amounts.$ledgerId.cr", __('Type an amount in rupees, like 12000 or 12000.50.'));
                $bad = true;
            }
            if ($dr !== null && $cr !== null && bccomp($dr, '0', 2) > 0 && bccomp($cr, '0', 2) > 0) {
                $this->addError("amounts.$ledgerId.cr", __('A ledger opens with a debit or a credit, not both.'));
                $bad = true;
            }

            if (! $bad && $dr !== null && $cr !== null) {
                $signed[(int) $ledgerId] = bcsub($dr, $cr, 2);
            }
        }

        if ($bad) {
            $this->toastError(__('Some amounts need fixing — they are marked in red.'));

            return;
        }

        try {
            $voucher = $openings->post($this->goLiveOn, $signed, auth()->id());
        } catch (DomainRefusal $e) {
            // A locked month or a closed year is about the go-live date: the
            // journal is dated the day before it.
            if (in_array($e->field, ['voucher_date', 'amounts'], true)) {
                $this->addError($e->field === 'voucher_date' ? 'goLiveOn' : 'amounts', $e->getMessage());
            }
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__('Opening Balances posted as :number.', ['number' => $voucher->number]));
    }

    public function confirmCancel(): void
    {
        abort_unless(Gate::allows('accounts.opening-balances:delete'), 403);
        $this->confirmingCancel = true;
        $this->cancelReason = '';
    }

    /** Reverse the opening journal and put its figures back in the boxes. */
    public function cancelJournal(PostingService $posting): void
    {
        abort_unless(Gate::allows('accounts.opening-balances:delete'), 403);

        $this->validate(['cancelReason' => ['required', 'string', 'max:200']], [], ['cancelReason' => 'reason']);

        $journal = $this->liveJournal();

        if ($journal === null) {
            $this->confirmingCancel = false;

            return;
        }

        try {
            $posting->cancel($journal, $this->cancelReason, auth()->id());
        } catch (DomainRefusal $e) {
            $this->addError('cancelReason', $e->getMessage());

            return;
        }

        $this->confirmingCancel = false;
        $this->goLiveOn = CarbonImmutable::parse($journal->voucher_date)->addDay()->toDateString();
        $this->fillFrom($journal);
        $this->toast(__(':number cancelled. Its figures are back in the boxes — correct them and post again.', ['number' => $journal->number]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $journal = $this->liveJournal();

        return view('livewire.accounts.opening-balances', [
            'journal' => $journal,
            'sections' => $journal ? collect() : $this->ledgers()->groupBy(fn (Ledger $l) => $l->group->name),
            'totals' => $this->totals(),
        ]);
    }
}
