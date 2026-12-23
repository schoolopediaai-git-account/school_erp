# Accounts module — wave 1 contract

What the accounts foundation (M10-02, -03, -12..16, -36, -37) gives every other piece of the
module. Wave-2 work builds **on** these classes; it does not change their signatures. If a
method you need is missing, add a new method in your own file (a new service) rather than
editing these, or ask.

Plan: `docs/design/accounts-module.md`. Decision: **ADR-022** in `PROJECT_PLAN.md` — accounts
are scoped by **financial year** (1 April–31 March, derived from the voucher date), never by
academic session.

---

## 1. Rules that hold everywhere

- **One door.** Every voucher is written by `App\Services\Accounts\PostingService`. Never
  `Voucher::create()` / `VoucherLine::create()` / `DB::table('vouchers')` anywhere else.
- **Append-only.** `VoucherLine` throws `App\Exceptions\LedgerIsAppendOnly` on update and delete.
  `Voucher` throws on delete and on any update except the status columns (`status`,
  `cancelled_at`, `cancelled_by`, `cancel_reason`, `approved_by`, `approved_at`). A mistake is
  `PostingService::cancel()` (reversal voucher), never an edit.
- **Money** is `decimal(12,2)`. In PHP, amounts are **two-decimal strings**; sum with `bcadd`,
  compare with `bccomp`. `PostingService::amount($x)` normalises an int/float/string to `'1234.50'`
  (refuses more than 2 decimals or non-numbers with `DomainRefusal`).
- **Sign convention for balances: debit positive.** `balance = SUM(debit) - SUM(credit)`.
  Cash/bank/expenses/assets come out positive; income/liabilities/funds negative. Show the
  magnitude with `LedgerBalanceService::side($balance)` (`'Dr'`/`'Cr'`).
- **Counted statuses.** Balances count `posted` and `cancelled` vouchers (a cancelled voucher and
  its reversal net to zero). `pending` and `rejected` never count. Use `Voucher::COUNTED`.
- **Companies (2026-11-18).** Accounts keep separate books per company (Tally-style; two merged
  schools in one ERP). Every accounts model also uses `BelongsToCompany`, every table has
  `company_id`, and unique keys are per company. The current company comes from
  `AccountsContext`; outside Accounts screens it is the default company unless the caller wraps
  the work in `forCompany()`. Full contract:
  [`accounts-multi-company-contract.md`](accounts-multi-company-contract.md).
- **Scoping.** Every accounts model uses `BelongsToSchool` (no `BelongsToSession`). A new accounts
  model in `app/Models/Accounts/` must be added to `ACCOUNTS_MODELS` in
  `tests/Feature/Accounts/AccountsScopingTest.php` — the test fails otherwise.
- **Find ledgers by `system_key`, never by name** (the school may rename anything).
- **Refusals** are `App\Exceptions\DomainRefusal` (a sentence for a toast / a 422; `->field` is set
  when it belongs to an input, e.g. `voucher_date`, `lines`, `lines.0.amount`, `reason`).
- **Dropdowns from tables**: expense types = `Ledger::query()->active()->ofNature('expense')`,
  income types = `ofNature('income')`, paid-through = `ofKind('cash','bank')`. No hard-coded lists.

---

## 2. Tables

All tables: `id`, `school_id` FK, InnoDB/utf8mb4, `datetime(3)` for event times. CHECK constraints
are named `chk_*`.

### `financial_years`
| column | type | notes |
|---|---|---|
| name | string(9) | `'2026-27'` |
| starts_on / ends_on | date | always `YYYY-04-01` / `YYYY+1-03-31` |
| status | string(10) | `open` \| `closed` (CHECK) |
| closed_at, closed_by | datetime(3), FK users | |
| unique | (school_id, starts_on) | |

### `account_periods` (month locks)
`financial_year_id` FK, `month_start` date (1st of month), `locked_at`, `locked_by`,
`unlocked_at`, `unlocked_by`. Unique (school_id, month_start). No row or `locked_at = null` = open.

### `account_settings` (one row per school, unique school_id)
`basis` `cash`\|`accrual` (default cash, CHECK) · `approval_limit_amount` 10000.00 ·
`cashier_limit_amount` 2000.00 · `petty_cash_float_amount` 5000.00 · `go_live_on` date null.

### `account_groups` (tree)
`parent_id` FK self null · `name` string(80) · `nature` `asset|liability|income|expense|fund`
(CHECK; copied from the root onto every group) · `system_key` string(60) null (unique per school) ·
`is_system` bool · `sort_order` · `alive` + `deleted_at` (soft delete keeping keys; name unique per
school among live rows).

### `ledgers`
`account_group_id` FK · `name` string(120) (unique per school among live rows) · `code` string(30)
null · `kind` `cash|bank|party|general` (CHECK) · `system_key` string(60) null (unique per school) ·
bank fields `bank_name`, `account_no`, `ifsc` (11), `branch` · `is_active` bool · `alive`,
`deleted_at`. **No balance column.**

### `payment_mode_ledgers`
`lookup_id` FK lookups (type `payment_mode`) · `ledger_id` FK. Unique (school_id, lookup_id).

### `vouchers`
| column | type | notes |
|---|---|---|
| financial_year_id | FK | from the date, never chosen |
| type | string(2) | `RV` receipt · `PV` payment · `CV` contra · `JV` journal · `PU` purchase · `SV` sales (CHECK) |
| number | string(30) | `RV/2026-27/0001`, unique per school |
| voucher_date | date | |
| party_ledger_id | FK ledgers null | vendor / donor |
| narration | string(500) null | |
| total_amount | decimal(12,2) | = debit total = credit total (copy for lists) |
| status | string(10) | `posted` · `pending` · `rejected` · `cancelled` (CHECK) |
| source_key | string(120) null | **idempotency key, unique per school** |
| source_type / source_id | string(40) / bigint null | what caused it (`fee_receipt`, 1234) |
| reversal_of_id | FK vouchers null | set on a reversal |
| cancelled_at / cancelled_by / cancel_reason | | also used for `rejected` |
| created_by, approved_by, approved_at | | |
| timestamps | | |

### `voucher_lines` (append-only)
`voucher_id` FK · `financial_year_id` FK and `voucher_date` (copied from the voucher) ·
`ledger_id` FK · `debit_amount`, `credit_amount` decimal(12,2) (CHECK: one > 0, the other 0, none
negative) · `narration` string(200) null · `sort_order` · `created_at` only.
Indexes: (school_id, ledger_id, voucher_date), (school_id, voucher_date).
No department column (no departments table exists yet).

---

## 3. Models (`App\Models\Accounts\`)

| Model | Relations / helpers |
|---|---|
| `FinancialYear` | `vouchers()`, `periods()`, `isOpen()`; consts `OPEN`, `CLOSED` |
| `AccountPeriod` | `financialYear()`, `isLocked()` |
| `AccountSetting` | `AccountSetting::current(?int $schoolId = null): self` (made with defaults on first read), `isAccrual()`; consts `CASH`, `ACCRUAL` |
| `AccountGroup` | `parent()`, `children()`, `ledgers()`; consts `ASSET LIABILITY INCOME EXPENSE FUND`, `NATURES` |
| `Ledger` | `group()`, `lines()`, `isMoney()`; scopes `active()`, `ofNature(...$natures)`, `ofKind(...$kinds)`; consts `CASH BANK PARTY GENERAL`, `KINDS` |
| `PaymentModeLedger` | `mode()` (Lookup), `ledger()` |
| `Voucher` | `lines()` (ordered), `financialYear()`, `party()`, `reverses()`, `reversal()` (HasOne), `creator()`, `approver()`, `canceller()`, `isReversal()`, `isCancelled()`, scope `counted()`; type consts `RECEIPT PAYMENT CONTRA JOURNAL PURCHASE SALES`, `TYPES`; status consts `POSTED PENDING REJECTED CANCELLED`, `COUNTED` |
| `VoucherLine` | `voucher()`, `ledger()` |

`Ledger` and `AccountGroup` use `SoftDeletesKeepingKeys` + `RecordsActivity`; `Voucher` /
`VoucherLine` do not log through RecordsActivity (they are their own audit trail).

---

## 4. Services (`App\Services\Accounts\`) — resolve with `app(...)` or constructor injection

### `PostingService`
```php
post(array $voucher, array $lines): Voucher
```
`$voucher`: `type` (required), `voucher_date` (required), optional `narration`, `party_ledger_id`,
`source_key`, `source_type`, `source_id`, `status` (`posted` default or `pending`), `created_by`
(default `auth()->id()`).
`$lines`: each `['ledger_id' => int]` **or** `['ledger' => 'system_key']`, plus `debit` **or**
`credit`, optional `narration`. Validates: ≥ 2 lines, every line one-sided and non-negative, Dr total
== Cr total > 0, ledgers exist in this school and are active, FY open, month not locked. Takes the
number in the same DB transaction. **Idempotent**: an existing `source_key` returns that voucher and
writes nothing (also under a race).
```php
$v = app(PostingService::class)->post(
    ['type' => 'JV', 'voucher_date' => '2026-09-30', 'narration' => 'Depreciation'],
    [['ledger' => 'depreciation', 'debit' => '1200.00'], ['ledger' => 'furniture', 'credit' => '1200.00']],
);
```
```php
income(int $incomeLedgerId, string|int|float $amount, int $throughLedgerId, $date, ?string $narration = null, array $extra = []): Voucher   // RV: Dr through, Cr income
expense(int $expenseLedgerId, string|int|float $amount, int $throughLedgerId, $date, ?string $narration = null, array $extra = []): Voucher // PV: Dr expense, Cr through
transfer(int $fromLedgerId, int $toLedgerId, string|int|float $amount, $date, ?string $narration = null, array $extra = []): Voucher       // CV: Dr to, Cr from
```
`$extra` merges into the voucher fields (`source_key`, `party_ledger_id`, `status`, …).
```php
$posting->expense($chart->ledgerId('electricity'), '8400', $chart->ledgerId('bank'), '2026-09-10', 'September bill');
```
```php
cancel(Voucher $voucher, string $reason, ?int $userId = null): Voucher   // returns the reversal
```
Posts a reversal (same type, every line swapped, `reversal_of_id`, `source_key = 'reversal:<id>'`,
own new number) and marks the original `cancelled`. **Reversal date rule:** the original's date
when that month is unlocked and its FY open (the month nets to zero); otherwise **today** (which
must be open). Refuses: empty reason, a reversal, a non-posted voucher. Cancelling twice returns
the same reversal.
```php
approve(Voucher $voucher, ?int $userId = null): Voucher   // pending -> posted (month must be open)
reject(Voucher $voucher, string $reason, ?int $userId = null): Voucher // pending -> rejected
bySourceKey(string $sourceKey): ?Voucher
static amount(mixed $value): string            // '1234.50'
static formatNumber(string $type, string $yearName, int $n): string
static series(string $type): string            // 'ACC-RV'
```
Pending vouchers get their number when created (the number is not re-issued on approval). Who may
post what (cashier limit, approval limit) is checked by the caller with `AccountSetting::current()`
and the abilities — `PostingService` does not check abilities.

### `LedgerBalanceService` (all returns are two-decimal strings, debit positive)
```php
balance(int $ledgerId, $asOf = null): string                       // up to and including $asOf; null = all
movement(int $ledgerId, $from, $to): array{debit, credit, net}     // both dates included
openingForYear(int $ledgerId, FinancialYear $year): string         // balance at the day before 1 April
balances(?array $ledgerIds = null, $asOf = null): array<int,string> // trial balance in one query; ledgers with no lines absent
movements(?array $ledgerIds, $from, $to): array<int, array{debit, credit, net}> // every asked id present
statement(int $ledgerId, $from, $to): array{opening, closing, rows: list<{date, voucher_id, number, type, status, narration, debit, credit, balance}>}
static side(string $balance): string                               // 'Dr' | 'Cr'
```
Note: `openingForYear()` sums all earlier lines for every ledger, income/expense included, until
the year-end close (M10-34) posts closing entries; an income & expenditure report for one year
uses `movements()` for income/expense ledgers.

### `FinancialYearService`
```php
forDate($date, ?int $schoolId = null): FinancialYear   // returns or creates '2026-27'
current(): FinancialYear
static bounds($date): array{0: startsOn, 1: endsOn, 2: name}   // no DB
isMonthLocked($date, ?int $schoolId = null): bool
assertOpen($date, ?int $schoolId = null): FinancialYear        // DomainRefusal (field voucher_date) if locked/closed
lockMonth($date, ?int $userId = null): AccountPeriod
unlockMonth($date, ?int $userId = null): AccountPeriod
close(FinancialYear $year, ?int $userId = null): FinancialYear
reopen(FinancialYear $year): FinancialYear
```

### `ChartOfAccountsService`
```php
static definition(): array            // the ready chart (groups + ledgers with system keys)
install(?int $schoolId = null): void  // idempotent; never undoes a rename
ensureInstalled(?int $schoolId = null): void   // cheap; resolvers call it, so a new school gets its chart lazily
forget(): void                        // tests
ledger(string $systemKey, ?int $schoolId = null): Ledger      // also accepts 'fee_head:<id>'
ledgerId(string $systemKey, ?int $schoolId = null): int
group(string $systemKey, ?int $schoolId = null): AccountGroup
ledgerForFeeHead(int $feeHeadId, ?string $name = null, ?int $schoolId = null): Ledger // made under 'fee_income' on first use
ledgerForPaymentMode(Lookup|string $mode, ?int $schoolId = null): Ledger // mapping, else CASH->'cash', else first active bank ledger ('bank' first)
mapPaymentMode(Lookup|string $mode, int $ledgerId, ?int $schoolId = null): PaymentModeLedger // cash/bank ledgers only
defaultBankLedger(?int $schoolId = null): Ledger
```
Payment mode codes (lookups type `payment_mode`, behaviour in `maps_to`): `CASH`, `CHEQUE`, `DD`,
`BANK`, `UPI`, `CARD`, `ONLINE`.

### `OpeningBalanceService`
```php
post($goLiveOn, array $amounts /* ledger_id => signed, debit positive */, ?int $userId = null): Voucher
```
One JV dated **the day before go-live** (so `openingForYear()` of the go-live year returns the typed
figures; a 1 April go-live creates the previous FY automatically). The difference goes to
`opening_difference`. Sets `account_settings.go_live_on`. Refuses while a posted opening JV exists
(cancel it first, then post again). `source_type = 'opening_balances'`.

---

## 5. system_key list

**Groups:** `income`, `fee_income`, `other_income`, `expenses`, `staff_expenses`,
`running_expenses`, `academic_expenses`, `transport_expenses`, `admin_expenses`, `assets`,
`fixed_assets`, `current_assets`, `cash_in_hand`, `bank_accounts`, `liabilities`,
`current_liabilities`, `vendors` (party ledgers go here), `loans`, `funds`.

**Ledgers:**
- Fee income: `rte_fee_income`, and `fee_head:<id>` (made on demand)
- Other income: `late_fine`, `form_sale`, `uniform_book_sale`, `bank_interest`, `donation`,
  `rent_income`, `scrap_sale`, `discount_received`, `misc_income`
- Staff: `salary_teaching`, `salary_non_teaching`, `employer_pf`, `employer_esi`, `bonus`
- Running: `electricity`, `water`, `phone_internet`, `rent_paid`, `repairs`, `housekeeping`,
  `security`, `stationery`
- Academic: `exam_expenses`, `sports`, `annual_function`, `lab_consumables`
- Transport: `diesel`, `vehicle_repairs`, `vehicle_insurance`
- Admin: `audit_fee`, `bank_charges`, `software_amc`, `advertisement`, `depreciation`,
  `concession_allowed`, `fee_waived`, `rte_claim_short`, `prior_period_expense`
- Fixed assets: `building`, `furniture`, `computers`, `lab_equipment`, `vehicles`
- Current assets: `staff_advance`, `stock`, `rte_receivable`; cash in hand: `cash` (kind cash),
  `petty_cash` (kind cash); bank accounts: `bank` (kind bank, "Bank account"; the demo names it
  "SBI Current A/c")
- Current liabilities: `salary_payable`, `pf_payable`, `esi_payable`, `tds_payable`, `pt_payable`,
  `advance_fee`, `caution_money`, `suspense`
- Loans: `vehicle_loan`, `building_loan`
- Funds: `capital_fund`, `building_fund`, `surplus`, `opening_difference`

New system ledgers: add them to `ChartOfAccountsService::definition()` (append only) — `install()`
picks them up on the next run / lazily for new schools.

---

## 6. Voucher numbering

`{TYPE}/{FY name}/{4-digit seq}` — e.g. `PV/2026-27/0042`. One counter per (school, type, FY) in
`document_sequences` (series `ACC-PV`, `session_key = financial_year_id`), taken with a row lock
inside the posting transaction (ADR-010) — a failed post gives its number back. Reversals take the
next number of their own type. Grows past 9999 without breaking (`/10000`).

---

## 7. Posting from another module (fees, payroll, inventory)

Listen to your module's event; never read accounts tables from your module, never read fee tables
from accounts (ADR-008). In the listener:

```php
$chart = app(ChartOfAccountsService::class);
app(PostingService::class)->income(
    $chart->ledgerForFeeHead($event->feeHeadId, $event->feeHeadName)->id,
    $event->amount,
    $chart->ledgerForPaymentMode($event->modeCode)->id,
    $event->valueDate,
    "Fee receipt {$event->receiptNo}",
    ['source_key' => "fee_receipt:{$event->receiptId}:paid", 'source_type' => 'fee_receipt', 'source_id' => $event->receiptId],
);
```
- `source_key` makes retries safe: format `<module_thing>:<id>:<what>` (≤ 120 chars).
- A receipt with several heads → one `post()` with one Dr line (money ledger) and one Cr line per
  head.
- Undo = `cancel($posting->bySourceKey('fee_receipt:1234:paid'), 'Receipt cancelled')`.
- A `DomainRefusal` (locked month) in a listener must be surfaced, not swallowed: the money moved.

---

## 8. Abilities (M10-36) — `App\Support\Access\Abilities`

| ability | meaning | admin / principal | accountant | clerk | auditor |
|---|---|---|---|---|---|
| `accounts.view` | accounts pages, day book, ledgers (menu page) | ✓ | ✓ | | ✓ |
| `accounts.entry` | income / expense / transfer entry (action) | ✓ | ✓ | ✓ (cashier limit) | |
| `accounts.approve` | approve / reject pending vouchers (action) | ✓ | ✓ | | |
| `accounts.journal` | journal entries, opening balances (action) | ✓ | ✓ | | |
| `accounts.bank` | cheques, bank reconciliation (action) | ✓ | ✓ | | |
| `accounts.lock` | lock / unlock months, close / reopen FY (action) | ✓ | | | |
| `accounts.reports` | account reports (menu page) | ✓ | ✓ | | ✓ |
| `accounts.settings` | accounts settings (menu page) | ✓ | ✓ | | |
| `accounts.analysis` | charts (action) | ✓ | ✓ | | ✓ |
| `accounts.vendors` | vendors (menu page) | ✓ | ✓ | | |

Super admin has everything. New system roles `store_keeper` (BASE only for now) and `auditor`.
Guard each route with `->middleware('can:<ability>')`, `authorize()` in `mount()`, `@can` in Blade.
The licence maps `accounts.*` under the **fees** module (unchanged).

---

## 9. Routes and file ownership

`routes/web.php` requires `routes/accounts.php` inside the authenticated group (after the fee
routes). That file requires each of these if present — **each owned by exactly one agent; do not
edit anyone else's**:

| file | owner | route names |
|---|---|---|
| `routes/accounts/entries.php` | UI agent | `accounts.dashboard`, `accounts.daybook`, `accounts.ledgers`, voucher entry routes |
| `routes/accounts/reports.php` | reports agent | `accounts.reports` (+ `accounts.reports.*`) |
| `routes/accounts/vendors.php` | vendors agent | `accounts.vendors` (+ `accounts.vendors.*`) |
| `routes/accounts/settings.php` | UI agent | `accounts.settings` |

Write routes in those files as full paths and names, e.g.
`Route::get('/accounts/day-book', DayBook::class)->middleware('can:accounts.view')->name('accounts.daybook');`

**Menu** (`App\Support\Navigation\Menu`, Accounts group) already has, all `ready => false`:
`accounts.dashboard` (Accounts, accounts.view), `accounts.daybook` (Day book, accounts.view),
`accounts.reports` (Account reports, accounts.reports), `accounts.vendors` (Vendors,
accounts.vendors), `accounts.ledgers` (Ledgers, accounts.view), `accounts.settings` (Accounts
settings, accounts.settings). A not-ready entry renders as plain text and its route name is never
resolved, so a missing route does not break the layout. The owner flips `ready` once the route
exists (PermissionsTest then checks the route carries `can:<ability>`).

---

## 10. Console and seeding

- `php artisan accounts:install [--demo]` — installs the chart, the settings row and today's FY for
  every school; idempotent. `--demo` renames the default `bank` ledger to "SBI Current A/c" with
  demo bank details.
- `Database\Seeders\AccountsSeeder` (called from `DatabaseSeeder` after `FeeSeeder`) runs it with
  `--demo`.
- Fresh install (migrations only): the chart is installed lazily the first time a resolver
  (`ledger()`, `ledgerForPaymentMode()`, `group()`, …) is called. A screen that lists ledgers
  directly should call `ChartOfAccountsService::ensureInstalled()` in `mount()`.

---

## 11. Tests

Helper trait `Tests\Concerns\SetsUpAccounts`:
```php
use Tests\Concerns\SetsUpAccounts;
uses(SetsUpAccounts::class);
beforeEach(fn () => $this->setUpAccounts());
// $this->school, $this->admin (super admin, signed in), $this->chart, $this->posting,
// $this->balances, $this->ledger('cash'), $this->userWithRole('accountant')
```
Pin the clock when dates matter: `$this->travelTo(Carbon::parse('2026-10-02 10:00:00'));`
(cancellation falls back to *today*).

**Test database — each agent its own.** Feature tests use `RefreshDatabase` against MariaDB.
Never run `--env=testing` (it hits the dev DB). Create your own DB once and pass it as an env var:
```
D:\XAMPP_82\mysql\bin\mysql.exe -uroot -e "CREATE DATABASE IF NOT EXISTS school_erp_test_acc_<x> CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
DB_DATABASE=school_erp_test_acc_<x> php vendor/bin/pest tests/Feature/Accounts/YourTest.php
```
(`school_erp_test_acc_a` is taken by wave 1.) The first run migrates the whole schema (several
minutes). If port 3306 is down, start `D:\XAMPP_82` mysqld — never another XAMPP. Run your own
tests plus the ones you could affect, not the full suite.

Existing accounts tests: `tests/Feature/Accounts/PostingServiceTest.php`,
`tests/Feature/Accounts/AccountsScopingTest.php` (the scoping registry — add new models there).
