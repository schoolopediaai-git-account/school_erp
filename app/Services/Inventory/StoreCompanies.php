<?php

namespace App\Services\Inventory;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Ledger;
use App\Services\Accounts\StudentCompanyResolver;
use App\Services\Accounts\VendorService;
use App\Support\Context\AccountsContext;

/**
 * Which accounts company a store entry or an order to a shop posts in
 * (multi-company plan §5.5: "Store ki kharid / issue par company chuni
 * jaye").
 *
 * `account_company_id` on stock_entries / purchase_orders holds the company,
 * or null for the default company - so a school with one company writes
 * exactly what it always did. Where it comes from:
 *
 *   Stock in, Stock out, an order    picked on the form (only shown with more
 *                                    than one active company)
 *   goods against an order           the order's
 *   a sale, a handover, a student's  the student's company
 *   return                           (StudentCompanyResolver)
 *   a return to a vendor             the company the vendor's ledger is in
 *   a correction (reversal)          the original's
 *   transfer, write-off, count       the default company
 */
class StoreCompanies
{
    public function __construct(
        private readonly AccountsContext $companies,
        private readonly VendorService $vendors,
    ) {}

    /** Whether to show a company choice at all. */
    public function multi(): bool
    {
        return AccountCompany::query()->active()->count() > 1;
    }

    /** @return array<int, string> active companies, default first, id => name */
    public function options(): array
    {
        return AccountCompany::query()->active()
            ->orderByDesc('is_default')->orderBy('sort_order')->orderBy('id')
            ->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all();
    }

    /**
     * The value to store for a company picked on a form: null for nothing
     * picked or the default company, else the id of an active company.
     *
     * @throws DomainRefusal (field account_company_id)
     */
    public function stored(mixed $companyId): ?int
    {
        if ($companyId === null || $companyId === '' || (int) $companyId === $this->companies->defaultCompanyId()) {
            return null;
        }

        if (! is_numeric($companyId) || ! array_key_exists((int) $companyId, $this->options())) {
            throw DomainRefusal::forField('account_company_id', __('Choose the school whose accounts this goes in.'));
        }

        return (int) $companyId;
    }

    /** The company a stored value means. */
    public function effective(?int $stored): int
    {
        return $stored ?? $this->companies->defaultCompanyId();
    }

    /**
     * Run $fn with the company current - for checks against that company's
     * ledgers (a vendor).
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function within(?int $stored, callable $fn): mixed
    {
        return $this->companies->forCompany($this->effective($stored), $fn);
    }

    /** @return array<int, string> the company's active vendors, id => name */
    public function vendorOptions(?int $stored): array
    {
        return $this->within($stored, fn () => $this->vendors->vendors()->where('is_active', true)->orderBy('name')
            ->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all());
    }

    /** A student's company, as stored (null for the default). */
    public function forStudent(int $studentId): ?int
    {
        $company = app(StudentCompanyResolver::class)->companyIdFor($studentId);

        return $company === $this->companies->defaultCompanyId() ? null : $company;
    }

    /** The company a ledger (a vendor) is in, as stored (null for the default). */
    public function ofLedger(int $ledgerId): ?int
    {
        // scope-exempt: a vendor of any company of this school; the school scope still applies.
        $company = Ledger::query()->withoutGlobalScope('company')->whereKey($ledgerId)->value('company_id');

        return $company === null || (int) $company === $this->companies->defaultCompanyId() ? null : (int) $company;
    }
}
