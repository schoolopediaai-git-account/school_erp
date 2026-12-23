<?php

namespace App\Console\Commands;

use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\Ledger;
use App\Models\FeeHead;
use App\Models\School;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Illuminate\Console\Command;

/**
 * Lay the ready chart of accounts down (M10-14).
 *
 * Idempotent: a second run adds only what is missing and never undoes a
 * rename. A company also gets its chart without this, the first time anything
 * asks for a ledger - this is for an install that wants it in place up front,
 * and for the demo database.
 *
 * Every accounts company of the school gets its chart, settings and today's
 * year (multi-company contract §4). The fee heads' income ledgers and the
 * --demo bank details go to the default company only - another company makes
 * its fee ledgers on its first receipt.
 */
class InstallAccounts extends Command
{
    protected $signature = 'accounts:install
        {--demo : Name the default bank ledger "SBI Current A/c" with demo bank details}';

    protected $description = 'Install the default chart of accounts, settings and the current financial year';

    public function handle(ChartOfAccountsService $chart, FinancialYearService $years, AccountsContext $companies, SchoolContext $schools): int
    {
        // The ERP's school (SchoolContext): every accounts model is scoped to it.
        $school = $schools->school();

        if (! $school instanceof School) {
            $this->warn('No school yet: nothing to install.');

            return self::SUCCESS;
        }

        $default = $companies->defaultCompanyId();

        foreach (AccountCompany::query()->orderByDesc('is_default')->orderBy('sort_order')->get() as $company) {
            $companies->forCompany($company->id, fn () => $this->installFor($chart, $years, $school, $company, $company->id === $default));
        }

        return self::SUCCESS;
    }

    private function installFor(ChartOfAccountsService $chart, FinancialYearService $years, School $school, AccountCompany $company, bool $isDefault): void
    {
        $chart->install($school->id);
        AccountSetting::current($school->id);
        $years->forDate(today(), $school->id);

        if ($isDefault) {
            // Each fee head's income ledger, so Ledgers lists them before the
            // first receipt posts (they are made on demand anyway).
            // scope-exempt: the school is named in the where().
            foreach (FeeHead::query()->withoutGlobalScopes()->where('school_id', $school->id)->whereNull('deleted_at')->get(['id', 'name']) as $head) {
                $chart->ledgerForFeeHead($head->id, $head->name, $school->id);
            }
        }

        if ($isDefault && $this->option('demo')) {
            $bank = Ledger::query()->where('school_id', $school->id)->where('system_key', 'bank')->first();

            if ($bank !== null && $bank->name === 'Bank account') {
                $bank->fill([
                    'name' => 'SBI Current A/c',
                    'bank_code' => 'SBI',
                    'account_no' => '30001234567',
                    'ifsc' => 'SBIN0001234',
                    'branch' => 'Main Branch',
                ])->save();
            }
        }

        $count = Ledger::query()->where('school_id', $school->id)->count();
        $this->info("{$company->name}: chart of accounts in place ({$count} ledgers).");
    }
}
