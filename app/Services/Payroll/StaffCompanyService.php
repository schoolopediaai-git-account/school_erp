<?php

namespace App\Services\Payroll;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Ledger;
use App\Models\Payroll\StaffCompanyShare;
use App\Models\Staff;
use App\Support\Context\AccountsContext;
use App\Support\Payroll\Rupees;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which accounts company a member of staff's salary is booked in
 * (multi-company plan §5.5) - the school decides:
 *
 *   one company  staff.account_company_id (null = the default company), no
 *                share rows
 *   split        staff_company_shares rows, percent per company, adding up
 *                to exactly 100.00; staff.account_company_id then holds the
 *                primary company
 *
 * The primary company is the one company, or the largest share; a tie goes
 * to the company that comes first (the default company, then by sort order,
 * then by id - companyOrder()). Salary advances are given, repaid and
 * recovered there (StaffAdvanceService, PayrollCompanySplit).
 *
 * split() is the one rounding rule: each amount is cut per company to two
 * decimals (half up) and the last company takes what is left, so the parts
 * always add up to the whole.
 */
class StaffCompanyService
{
    public function __construct(private readonly AccountsContext $companies) {}

    /**
     * The school's active companies in the one order everything here uses:
     * the default first, then sort order, then id.
     *
     * @return Collection<int, AccountCompany>
     */
    public function activeCompanies(): Collection
    {
        return AccountCompany::query()->active()
            ->orderByDesc('is_default')->orderBy('sort_order')->orderBy('id')
            ->get();
    }

    /** Whether the school keeps more than one set of books - the only time any company choice is shown. */
    public function multiCompany(): bool
    {
        return AccountCompany::query()->active()->count() > 1;
    }

    /** @return array<int, string> id => name, for a dropdown */
    public function companyOptions(): array
    {
        return $this->activeCompanies()->mapWithKeys(fn (AccountCompany $c) => [$c->id => $c->name])->all();
    }

    /** @return array<int, int> company id => position, for ordering shares */
    public function companyOrder(): array
    {
        $ids = AccountCompany::withTrashed()
            ->orderByDesc('is_default')->orderBy('sort_order')->orderBy('id')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_flip($ids);
    }

    /**
     * Each person's split today, company id => percent, ordered by
     * companyOrder(). Somebody with no share rows: 100.00 in their company,
     * else the default company.
     *
     * @param  list<int>  $staffIds
     * @return array<int, array<int, string>> staff id => (company id => percent)
     */
    public function sharesFor(array $staffIds): array
    {
        if ($staffIds === []) {
            return [];
        }

        $default = $this->companies->defaultCompanyId();
        $order = $this->companyOrder();

        $rows = StaffCompanyShare::query()->whereIn('staff_id', $staffIds)->get()->groupBy('staff_id');
        $own = Staff::withTrashed()->whereIn('id', $staffIds)->pluck('account_company_id', 'id');

        $out = [];
        foreach ($staffIds as $id) {
            $shares = [];
            foreach ($rows[$id] ?? [] as $row) {
                $shares[(int) $row->company_id] = Rupees::money($row->percent);
            }

            if ($shares === []) {
                $company = $own[$id] ?? null;
                $shares = [$company !== null ? (int) $company : $default => '100.00'];
            }

            uksort($shares, fn (int $a, int $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX) ?: $a <=> $b);
            $out[$id] = $shares;
        }

        return $out;
    }

    /** @return array<int, string> company id => percent */
    public function sharesOf(int $staffId): array
    {
        return $this->sharesFor([$staffId])[$staffId];
    }

    /** The company advances post in: the one company, or the largest share (ties: the first). */
    public function primaryCompanyId(int $staffId): int
    {
        return self::primaryOf($this->sharesOf($staffId));
    }

    /** @param  array<int, string>  $shares  ordered company id => percent */
    public static function primaryOf(array $shares): int
    {
        $best = null;
        foreach ($shares as $company => $percent) {
            if ($best === null || Rupees::cmp($percent, $shares[$best]) > 0) {
                $best = $company;
            }
        }

        return (int) $best;
    }

    /**
     * Cut $amount by the shares: each part to two decimals, half up; the last
     * company takes the rest, so the parts add up to $amount exactly.
     *
     * @param  array<int, string>  $shares  ordered company id => percent (adding up to 100)
     * @return array<int, string> company id => two-decimal amount
     */
    public static function split(string $amount, array $shares): array
    {
        $amount = Rupees::money($amount);

        if (count($shares) <= 1) {
            return [(int) array_key_first($shares) => $amount];
        }

        $out = [];
        $left = $amount;
        $last = array_key_last($shares);

        foreach ($shares as $company => $percent) {
            if ($company === $last) {
                $out[$company] = Rupees::money($left);
                break;
            }
            $part = self::roundHalfUp(bcdiv(bcmul($amount, (string) $percent, 6), '100', 6));
            $out[$company] = $part;
            $left = bcsub($left, $part, 2);
        }

        return $out;
    }

    /**
     * Cut $amount in proportion to $weights (company id => non-negative
     * amount), the same way as split(). All weights zero: everything to the
     * first company.
     *
     * @param  array<int, string>  $weights
     * @return array<int, string>
     */
    public static function splitByWeights(string $amount, array $weights): array
    {
        $total = '0.00';
        foreach ($weights as $w) {
            $total = bcadd($total, Rupees::max($w, '0'), 2);
        }

        if (bccomp($total, '0', 2) <= 0) {
            $out = array_fill_keys(array_keys($weights), '0.00');
            $out[(int) array_key_first($weights)] = Rupees::money($amount);

            return $out;
        }

        $out = [];
        $left = Rupees::money($amount);
        $last = array_key_last($weights);

        foreach ($weights as $company => $w) {
            if ($company === $last) {
                $out[$company] = Rupees::money($left);
                break;
            }
            $part = self::roundHalfUp(bcdiv(bcmul(Rupees::money($amount), Rupees::max($w, '0'), 6), $total, 6));
            $out[$company] = $part;
            $left = bcsub($left, $part, 2);
        }

        return $out;
    }

    private static function roundHalfUp(string $value): string
    {
        $neg = str_starts_with($value, '-');
        $abs = ltrim($value, '-');
        $r = bcadd($abs, '0.005', 3);

        return ($neg ? '-' : '').bcadd($r, '0', 2);
    }

    /**
     * Save where a person's salary is booked.
     *
     * @param  'one'|'split'  $mode
     * @param  list<array{company_id: mixed, percent: mixed}>  $rows  for 'split'
     *
     * @throws DomainRefusal with the field at fault (company_id, shares, shares.N.percent)
     */
    public function save(Staff $staff, string $mode, mixed $companyId, array $rows = []): void
    {
        $active = $this->activeCompanies()->keyBy('id');
        $default = $this->companies->defaultCompanyId();

        if ($mode !== 'split') {
            $id = $companyId === null || $companyId === '' ? $default : (int) $companyId;
            if (! $active->has($id)) {
                throw DomainRefusal::forField('company_id', __('Choose the school the salary is booked in.'));
            }

            DB::transaction(function () use ($staff, $id, $default) {
                StaffCompanyShare::query()->where('staff_id', $staff->id)->delete();
                $this->setOwn($staff, $id === $default ? null : $id);
            });

            return;
        }

        $shares = [];
        $total = '0.00';

        foreach (array_values($rows) as $i => $row) {
            $company = $row['company_id'] ?? null;
            $percent = trim(str_replace(['%', ' ', ','], '', (string) ($row['percent'] ?? '')));

            if ($company === null || $company === '' || ! $active->has((int) $company)) {
                throw DomainRefusal::forField("shares.{$i}.company_id", __('Choose a school for every row.'));
            }

            if (isset($shares[(int) $company])) {
                throw DomainRefusal::forField("shares.{$i}.company_id", __(':name is chosen twice.', ['name' => $active[(int) $company]->name]));
            }

            if (! preg_match('/^\d{1,3}(\.\d{1,2})?$/', $percent) || Rupees::cmp($percent, '0') <= 0 || Rupees::cmp($percent, '100') > 0) {
                throw DomainRefusal::forField("shares.{$i}.percent", __('Type a percent more than 0 and up to 100, like 60 or 33.33.'));
            }

            $shares[(int) $company] = Rupees::money($percent);
            $total = bcadd($total, $shares[(int) $company], 2);
        }

        if (count($shares) < 2) {
            throw DomainRefusal::forField('shares', __('A split needs at least two schools. For one school, choose “One school”.'));
        }

        if (bccomp($total, '100.00', 2) !== 0) {
            throw DomainRefusal::forField('shares', __('The percents add up to :total%. They must add up to exactly 100%.', ['total' => $total]));
        }

        $order = $this->companyOrder();
        uksort($shares, fn (int $a, int $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX) ?: $a <=> $b);
        $primary = self::primaryOf($shares);

        DB::transaction(function () use ($staff, $shares, $primary, $default) {
            StaffCompanyShare::query()->where('staff_id', $staff->id)->whereNotIn('company_id', array_keys($shares))->delete();

            foreach ($shares as $company => $percent) {
                StaffCompanyShare::query()->updateOrCreate(
                    ['staff_id' => $staff->id, 'company_id' => $company],
                    ['percent' => $percent],
                );
            }

            $this->setOwn($staff, $primary === $default ? null : $primary);
        });
    }

    /**
     * The form's starting values.
     *
     * @return array{mode: string, company_id: string, shares: list<array{company_id: string, percent: string}>}
     */
    public function formValues(?Staff $staff): array
    {
        $default = (string) $this->companies->defaultCompanyId();

        if ($staff === null) {
            return ['mode' => 'one', 'company_id' => $default, 'shares' => self::blankShares()];
        }

        $rows = StaffCompanyShare::query()->where('staff_id', $staff->id)->get();

        if ($rows->isEmpty()) {
            return ['mode' => 'one', 'company_id' => (string) ($staff->account_company_id ?? $default), 'shares' => self::blankShares()];
        }

        $shares = [];
        foreach ($this->sharesOf((int) $staff->id) as $company => $percent) {
            $shares[] = ['company_id' => (string) $company, 'percent' => rtrim(rtrim($percent, '0'), '.')];
        }

        return ['mode' => 'split', 'company_id' => (string) ($staff->account_company_id ?? $default), 'shares' => $shares];
    }

    /** @return list<array{company_id: string, percent: string}> */
    public static function blankShares(): array
    {
        return [['company_id' => '', 'percent' => ''], ['company_id' => '', 'percent' => '']];
    }

    /**
     * The cash and bank ledgers of one company, id => name - what a payment
     * in that company can be paid from.
     *
     * @return array<int, string>
     */
    public function cashBankLedgers(int $companyId): array
    {
        return $this->companies->forCompany($companyId, fn () => Ledger::query()->active()
            ->ofKind(Ledger::CASH, Ledger::BANK)->orderBy('kind')->orderBy('name')
            ->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all());
    }

    /** A cash or bank ledger of that company, or null. */
    public function cashBankLedger(int $companyId, mixed $ledgerId): ?Ledger
    {
        if (! is_numeric($ledgerId)) {
            return null;
        }

        return $this->companies->forCompany($companyId, fn () => Ledger::query()->active()
            ->ofKind(Ledger::CASH, Ledger::BANK)->find((int) $ledgerId));
    }

    /** A ledger's name, whichever company it is in - for "paid from" labels. */
    public function ledgerName(?int $ledgerId): ?string
    {
        if ($ledgerId === null) {
            return null;
        }

        // scope-exempt: a ledger of any company of this school, for its name only.
        $name = Ledger::withTrashed()->withoutGlobalScope('company')->whereKey($ledgerId)->value('name');

        return $name !== null ? (string) $name : null;
    }

    /** The first bank ledger of a company, as a starting pick. */
    public function firstBankLedgerId(int $companyId): ?int
    {
        $id = $this->companies->forCompany($companyId, fn () => Ledger::query()->active()->ofKind(Ledger::BANK)->orderBy('id')->value('id'));

        return $id !== null ? (int) $id : null;
    }

    /** The company's name for a label. */
    public function companyName(int $companyId): string
    {
        return (string) (AccountCompany::withTrashed()->whereKey($companyId)->value('name') ?? '');
    }

    private function setOwn(Staff $staff, ?int $companyId): void
    {
        if ((int) ($staff->account_company_id ?? 0) !== (int) ($companyId ?? 0)) {
            $staff->account_company_id = $companyId;
            $staff->save();
        }
    }
}
