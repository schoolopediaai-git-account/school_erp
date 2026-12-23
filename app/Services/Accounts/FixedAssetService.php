<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\FixedAsset;
use App\Models\Accounts\FixedAssetDepreciation;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\User;
use App\Support\Accounts\ListSearch;
use App\Support\Context\AccountsContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The fixed asset register and its depreciation (M10-33).
 *
 * An asset sits on a fixed-asset ledger (Furniture, Computers...). Once a
 * year the school runs depreciation: this class works the figure out for
 * every asset and posts ONE journal dated 31 March - Dr Depreciation, Cr each
 * asset ledger - and keeps each asset's share in fixed_asset_depreciations.
 *
 * The rule (stated on the screen and in the help):
 *
 *   - WDV (written-down value): rate % of the asset's value at the start of
 *     the year (cost less every depreciation charged before).
 *   - SLM (straight line): rate % of the cost, every year, until the value
 *     reaches zero.
 *   - Pro-rata by days: in the year of purchase from the purchase date, in
 *     the year of disposal up to the disposal date - days held / days in
 *     the year. A whole year held is the whole rate.
 *   - Never below zero; rounded to the paisa.
 *
 * The run is idempotent: the journal's source_key is 'depreciation:<fy id>'
 * (a run after that journal was cancelled takes 'depreciation:<fy id>:2' and
 * so on), and a second click returns the first journal.
 */
class FixedAssetService
{
    /** Default yearly rate (WDV) for the chart's own asset ledgers, by system key. */
    public const DEFAULT_RATES = [
        'furniture' => '10.00',
        'computers' => '40.00',
        'lab_equipment' => '15.00',
        'vehicles' => '15.00',
        'building' => '10.00',
    ];

    public function __construct(
        private readonly PostingService $posting,
        private readonly ChartOfAccountsService $chart,
    ) {}

    /**
     * Ledgers an asset may sit on: active ledgers in the "Fixed assets" group
     * and any group directly under it.
     *
     * @return Collection<int, Ledger>
     */
    public function assetLedgers(): Collection
    {
        $root = $this->chart->group('fixed_assets');
        $groupIds = AccountGroup::query()->where('parent_id', $root->id)->pluck('id')->push($root->id)->all();

        return Ledger::query()->active()->whereIn('account_group_id', $groupIds)->orderBy('name')->get();
    }

    /** The rate a new asset on this ledger starts with, or null when the chart has none. */
    public function defaultRate(int $ledgerId): ?string
    {
        $key = Ledger::query()->whereKey($ledgerId)->value('system_key');

        return $key !== null ? (self::DEFAULT_RATES[$key] ?? null) : null;
    }

    /**
     * Validation rules for the register's form - the screen and any other
     * caller validate against this one list.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'asset_tag' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:150'],
            'ledger_id' => ['required', 'integer'],
            'location' => ['nullable', 'string', 'max:120'],
            'purchased_on' => ['required', 'date_format:Y-m-d'],
            'cost_amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'method' => ['required', 'in:wdv,slm'],
            'rate_percent' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'opening_depreciation' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'disposed_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:purchased_on'],
            'disposal_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'notes' => ['nullable', 'string', 'max:500'],
            'post_purchase' => ['boolean'],
            'through_ledger_id' => ['nullable', 'required_if:post_purchase,true', 'integer'],
        ];
    }

    /**
     * Add an asset, or change one. With post_purchase on a new asset, the
     * purchase is booked too: a payment voucher Dr the asset ledger, Cr the
     * cash or bank it was paid from (waiting for approval above the limit,
     * like any other payment).
     *
     * Once a depreciation journal counts against an asset, what that figure
     * was worked from - cost, ledger, method, rate, purchase date, opening
     * depreciation - is fixed; name, tag, place, notes and disposal stay
     * editable.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function save(array $data, User $user, ?FixedAsset $asset = null): FixedAsset
    {
        $ledgerId = (int) $data['ledger_id'];
        if (! $this->assetLedgers()->contains('id', $ledgerId)) {
            throw DomainRefusal::forField('ledger_id', __('Choose a fixed-asset ledger from the list.'));
        }

        $tag = trim((string) $data['asset_tag']);
        // withTrashed: a removed asset keeps its tag reserved.
        $taken = FixedAsset::withTrashed()->where('asset_tag', $tag)->when($asset, fn ($q) => $q->whereKeyNot($asset->id))->exists();
        if ($taken) {
            throw DomainRefusal::forField('asset_tag', __('The tag :tag is already used by another asset.', ['tag' => $tag]));
        }

        $values = [
            'asset_tag' => $tag,
            'name' => trim((string) $data['name']),
            'ledger_id' => $ledgerId,
            'location' => $this->blank($data['location'] ?? null),
            'purchased_on' => $data['purchased_on'],
            'cost_amount' => PostingService::amount($data['cost_amount']),
            'method' => $data['method'],
            'rate_percent' => PostingService::amount($data['rate_percent']),
            'opening_depreciation' => PostingService::amount($this->blank($data['opening_depreciation'] ?? null) ?? '0'),
            'disposed_on' => $this->blank($data['disposed_on'] ?? null),
            'disposal_amount' => ($d = $this->blank($data['disposal_amount'] ?? null)) !== null ? PostingService::amount($d) : null,
            'notes' => $this->blank($data['notes'] ?? null),
        ];

        if (bccomp($values['opening_depreciation'], $values['cost_amount'], 2) > 0) {
            throw DomainRefusal::forField('opening_depreciation', __('Depreciation charged before cannot be more than the cost.'));
        }
        if ($values['disposed_on'] === null) {
            $values['disposal_amount'] = null;
        }

        if ($asset !== null) {
            $this->assertHistoryKept($asset, $values);
        }

        return DB::transaction(function () use ($asset, $values, $data, $user) {
            if ($asset !== null) {
                $asset->fill($values)->save();

                return $asset;
            }

            $asset = FixedAsset::query()->create($values + ['created_by' => $user->id]);

            if (! empty($data['post_purchase'])) {
                if (! $user->can('accounts.voucher.payment:add')) {
                    throw new DomainRefusal(__('Booking the purchase needs the Payment voucher’s Add permission.'));
                }

                $through = Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->whereKey((int) $data['through_ledger_id'])->first()
                    ?? throw DomainRefusal::forField('through_ledger_id', __('Choose a cash or bank account from the list.'));

                $voucher = $this->posting->expense($asset->ledger_id, $asset->cost_amount, $through->id, $asset->purchased_on->toDateString(), __('Purchase of :name (:tag)', ['name' => $asset->name, 'tag' => $asset->asset_tag]), [
                    'status' => app(EntryService::class)->statusFor(Voucher::PAYMENT, $asset->cost_amount, $user),
                    'created_by' => $user->id,
                    'source_key' => 'fixed_asset:'.$asset->id.':purchase',
                    'source_type' => 'fixed_asset',
                    'source_id' => $asset->id,
                ]);

                $asset->forceFill(['voucher_id' => $voucher->id])->save();
            }

            return $asset;
        });
    }

    /**
     * Remove an asset entered by mistake (soft). Refused once it has history
     * in the books: a counting depreciation or a purchase voucher that still
     * stands - those are undone by cancelling the voucher first.
     *
     * @throws DomainRefusal
     */
    public function remove(FixedAsset $asset): void
    {
        if ($this->countedRows()->where('fixed_asset_id', $asset->id)->exists()) {
            throw new DomainRefusal(__('This asset has depreciation in the books. Record its disposal instead, or cancel that depreciation journal first.'));
        }
        if ($asset->voucher_id !== null && Voucher::query()->whereKey($asset->voucher_id)->whereIn('status', [Voucher::POSTED, Voucher::PENDING])->exists()) {
            throw new DomainRefusal(__('The purchase voucher of this asset still stands. Cancel it in the day book first.'));
        }

        $asset->delete();
    }

    /**
     * Depreciation charged up to (and including) the year before $year:
     * the opening figure plus every counting run of an earlier year.
     * Null $year = everything charged so far.
     */
    public function accumulated(FixedAsset $asset, ?FinancialYear $year = null): string
    {
        $sum = $this->countedRows()
            ->where('fixed_asset_depreciations.fixed_asset_id', $asset->id)
            ->when($year, fn ($q) => $q->whereDate('financial_years.starts_on', '<', $year->starts_on))
            ->sum('fixed_asset_depreciations.amount');

        return bcadd(PostingService::amount($asset->opening_depreciation ?? '0'), (string) $sum, 2);
    }

    /**
     * What a run for $year would charge, asset by asset. Assets already
     * depreciated for the year (by a journal that still counts) are left out.
     *
     * @return list<array{asset: FixedAsset, opening: string, days: int, amount: string}>
     */
    public function preview(FinancialYear $year): array
    {
        $start = CarbonImmutable::parse($year->starts_on);
        $end = CarbonImmutable::parse($year->ends_on);
        $yearDays = (int) $start->diffInDays($end) + 1;

        $done = $this->countedRows()->where('fixed_asset_depreciations.financial_year_id', $year->id)->pluck('fixed_asset_depreciations.fixed_asset_id')->all();

        $assets = FixedAsset::query()
            ->whereDate('purchased_on', '<=', $end->toDateString())
            ->where(fn ($q) => $q->whereNull('disposed_on')->orWhereDate('disposed_on', '>=', $start->toDateString()))
            ->whereNotIn('id', $done)
            ->orderBy('asset_tag')
            ->get();

        $out = [];
        foreach ($assets as $asset) {
            $opening = bcsub($asset->cost_amount, $this->accumulated($asset, $year), 2);
            if (bccomp($opening, '0', 2) <= 0) {
                continue;
            }

            $from = $asset->purchased_on->greaterThan($start) ? CarbonImmutable::parse($asset->purchased_on) : $start;
            $to = $asset->disposed_on !== null && $asset->disposed_on->lessThan($end) ? CarbonImmutable::parse($asset->disposed_on) : $end;
            $days = (int) $from->diffInDays($to) + 1;

            $amount = self::charge($asset->method, $asset->cost_amount, $opening, $asset->rate_percent, $days, $yearDays);
            if (bccomp($amount, '0', 2) <= 0) {
                continue;
            }

            $out[] = ['asset' => $asset, 'opening' => $opening, 'days' => $days, 'amount' => $amount];
        }

        return $out;
    }

    /**
     * One asset's depreciation for a year: rate % of the opening value (WDV)
     * or of the cost (SLM), times days held / days in the year, rounded half
     * up to the paisa, never more than the opening value.
     */
    public static function charge(string $method, string $cost, string $opening, string $rate, int $days, int $yearDays): string
    {
        $base = $method === FixedAsset::SLM ? $cost : $opening;
        $raw = bcdiv(bcmul(bcmul($base, $rate, 6), (string) $days, 6), bcmul('100', (string) $yearDays, 6), 6);
        $amount = bcadd($raw, '0.005', 2);

        return bccomp($amount, $opening, 2) > 0 ? $opening : $amount;
    }

    /**
     * Post the year's depreciation: one journal dated 31 March. Allowed
     * from 1 March of that year (the year's figure is a year's figure).
     *
     * @throws DomainRefusal
     */
    public function run(FinancialYear $year, User $user): Voucher
    {
        if (! $user->can('accounts.assets:edit')) {
            throw new DomainRefusal(__('Running depreciation needs the Fixed assets’ Edit permission.'));
        }

        $end = CarbonImmutable::parse($year->ends_on);
        if (today()->lt($end->startOfMonth())) {
            throw new DomainRefusal(__('Depreciation for :name can be run from :date - it is a whole year’s figure.', [
                'name' => $year->name, 'date' => $end->startOfMonth()->format('d/m/Y'),
            ]));
        }

        return DB::transaction(function () use ($year, $user, $end) {
            // Two runs at once queue here; the second finds the first's journal.
            FixedAsset::query()->lockForUpdate()->get(['id']);

            $existing = Voucher::query()
                ->where('source_type', 'depreciation')
                ->where('source_id', $year->id)
                ->whereIn('status', [Voucher::POSTED, Voucher::PENDING])
                ->first();
            if ($existing !== null) {
                return $existing;
            }

            $plan = $this->preview($year);
            if ($plan === []) {
                throw new DomainRefusal(__('Nothing to depreciate for :name.', ['name' => $year->name]));
            }

            $total = '0.00';
            $byLedger = [];
            foreach ($plan as $row) {
                $total = bcadd($total, $row['amount'], 2);
                $ledgerId = $row['asset']->ledger_id;
                $byLedger[$ledgerId] = bcadd($byLedger[$ledgerId] ?? '0.00', $row['amount'], 2);
            }

            $lines = [['ledger' => 'depreciation', 'debit' => $total]];
            foreach ($byLedger as $ledgerId => $amount) {
                $lines[] = ['ledger_id' => $ledgerId, 'credit' => $amount];
            }

            $runs = Voucher::query()->where('source_type', 'depreciation')->where('source_id', $year->id)->count();

            $voucher = $this->posting->post([
                'type' => Voucher::JOURNAL,
                'voucher_date' => $end->toDateString(),
                'narration' => trans_choice('{1}Depreciation for :name (1 asset)|[2,*]Depreciation for :name (:count assets)', count($plan), ['name' => $year->name, 'count' => count($plan)]),
                'source_key' => 'depreciation:'.$year->id.($runs > 0 ? ':'.($runs + 1) : ''),
                'source_type' => 'depreciation',
                'source_id' => $year->id,
                'created_by' => $user->id,
            ], $lines);

            foreach ($plan as $row) {
                FixedAssetDepreciation::query()->create([
                    'fixed_asset_id' => $row['asset']->id,
                    'financial_year_id' => $year->id,
                    'voucher_id' => $voucher->id,
                    'opening_value' => $row['opening'],
                    'amount' => $row['amount'],
                    'days' => $row['days'],
                ]);
            }

            return $voucher;
        });
    }

    /** The year's depreciation journal that still counts, if it has been run. */
    public function journalFor(FinancialYear $year): ?Voucher
    {
        return Voucher::query()
            ->where('source_type', 'depreciation')
            ->where('source_id', $year->id)
            ->whereIn('status', [Voucher::POSTED, Voucher::PENDING])
            ->first();
    }

    /**
     * The asset register as at the end of $year: per asset its cost,
     * depreciation charged up to the year before, this year's charge,
     * accumulated depreciation and written-down value - and per ledger and
     * in total the same sums.
     *
     * @return array{rows: list<array{asset: FixedAsset, cost: string, before: string, year: string, accumulated: string, wdv: string}>, ledgers: array<int, array{name: string, cost: string, year: string, accumulated: string, wdv: string}>, total: array{cost: string, year: string, accumulated: string, wdv: string}}
     */
    public function register(FinancialYear $year): array
    {
        $assets = FixedAsset::query()->with('ledger:id,name')
            ->whereDate('purchased_on', '<=', $year->ends_on)
            ->orderBy('ledger_id')->orderBy('asset_tag')
            ->get();

        $thisYear = $this->countedRows()
            ->where('fixed_asset_depreciations.financial_year_id', $year->id)
            ->pluck('fixed_asset_depreciations.amount', 'fixed_asset_depreciations.fixed_asset_id');

        $zero = ['cost' => '0.00', 'year' => '0.00', 'accumulated' => '0.00', 'wdv' => '0.00'];
        $rows = [];
        $ledgers = [];
        $total = $zero;

        foreach ($assets as $asset) {
            $before = $this->accumulated($asset, $year);
            $charge = PostingService::amount($thisYear[$asset->id] ?? '0');
            $accumulated = bcadd($before, $charge, 2);
            $row = [
                'asset' => $asset,
                'cost' => $asset->cost_amount,
                'before' => $before,
                'year' => $charge,
                'accumulated' => $accumulated,
                'wdv' => bcsub($asset->cost_amount, $accumulated, 2),
            ];
            $rows[] = $row;

            $ledgers[$asset->ledger_id] ??= ['name' => (string) $asset->ledger?->name] + $zero;
            foreach (['cost', 'year', 'accumulated', 'wdv'] as $k) {
                $ledgers[$asset->ledger_id][$k] = bcadd($ledgers[$asset->ledger_id][$k], $row[$k], 2);
                $total[$k] = bcadd($total[$k], $row[$k], 2);
            }
        }

        return ['rows' => $rows, 'ledgers' => $ledgers, 'total' => $total];
    }

    /**
     * The register rows the search box keeps: the asset's tag, name, place,
     * notes or ledger; its cost or written-down value; or its purchase
     * voucher (number, narration, the ledger it was paid from, the amount -
     * Voucher::scopeSearch). The totals stay those of the whole register.
     *
     * @param  list<array{asset: FixedAsset, cost: string, before: string, year: string, accumulated: string, wdv: string}>  $rows
     * @return list<array{asset: FixedAsset, cost: string, before: string, year: string, accumulated: string, wdv: string}>
     */
    public function matching(array $rows, ?string $search): array
    {
        $term = ListSearch::clean($search);

        if ($term === '') {
            return $rows;
        }

        $amount = ListSearch::amount($term);
        $vouchers = ListSearch::matchingVouchers(array_map(fn (array $r) => $r['asset']->voucher_id, $rows), $term);

        return array_values(array_filter($rows, function (array $r) use ($term, $amount, $vouchers) {
            $a = $r['asset'];

            return ListSearch::textHas($term, $a->asset_tag, $a->name, $a->location, $a->notes, $a->ledger?->name)
                || ListSearch::amountIs($amount, $r['cost'], $r['wdv'])
                || ($a->voucher_id !== null && isset($vouchers[$a->voucher_id]));
        }));
    }

    /**
     * Depreciation rows whose journal is posted - a cancelled or rejected
     * journal's rows no longer count.
     *
     * @return Builder<FixedAssetDepreciation>
     */
    private function countedRows()
    {
        return FixedAssetDepreciation::query()
            ->join('vouchers', 'vouchers.id', '=', 'fixed_asset_depreciations.voucher_id')
            ->where('vouchers.company_id', app(AccountsContext::class)->companyId())
            ->join('financial_years', 'financial_years.id', '=', 'fixed_asset_depreciations.financial_year_id')
            ->where('financial_years.company_id', app(AccountsContext::class)->companyId())
            ->where('vouchers.status', Voucher::POSTED);
    }

    /**
     * Refuse a change to the figures a counting depreciation was worked from.
     *
     * @param  array<string, mixed>  $values
     */
    private function assertHistoryKept(FixedAsset $asset, array $values): void
    {
        $depreciated = $this->countedRows()->where('fixed_asset_depreciations.fixed_asset_id', $asset->id);

        if ((clone $depreciated)->exists()) {
            $changed = $asset->ledger_id !== $values['ledger_id']
                || bccomp($asset->cost_amount, $values['cost_amount'], 2) !== 0
                || $asset->method !== $values['method']
                || bccomp($asset->rate_percent, $values['rate_percent'], 2) !== 0
                || bccomp($asset->opening_depreciation, $values['opening_depreciation'], 2) !== 0
                || $asset->purchased_on->toDateString() !== $values['purchased_on'];

            if ($changed) {
                throw DomainRefusal::forField('cost_amount', __('Depreciation has been charged on this asset, so its cost, ledger, method, rate and purchase date are fixed. Cancel that depreciation journal first to change them.'));
            }

            if ($values['disposed_on'] !== null) {
                $last = (clone $depreciated)->max('financial_years.starts_on');
                if ($last !== null && $values['disposed_on'] < $last) {
                    throw DomainRefusal::forField('disposed_on', __('Depreciation is already charged for a year after this date. Cancel that journal first.'));
                }
            }
        }

        if ($asset->voucher_id !== null
            && ($asset->ledger_id !== $values['ledger_id'] || bccomp($asset->cost_amount, $values['cost_amount'], 2) !== 0)
            && Voucher::query()->whereKey($asset->voucher_id)->whereIn('status', [Voucher::POSTED, Voucher::PENDING])->exists()) {
            throw DomainRefusal::forField('cost_amount', __('The purchase was booked from this register; its cost and ledger follow that voucher. Cancel the voucher to change them.'));
        }
    }

    private function blank(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
