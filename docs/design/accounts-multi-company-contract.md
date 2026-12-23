# Accounts multi-company — contract (wave 1 → wave 2)

Plan: [`accounts-multi-company-plan.md`](accounts-multi-company-plan.md). This file fixes the names every
later piece builds on. Wave 1 (foundation) creates all of it; wave 2 agents use it and do not change
these signatures. If wave 1 had to deviate, it updates this file and says so in §9.

---

## 1. Tables

### `account_companies` (new, `BelongsToSchool`, `SoftDeletesKeepingKeys`)
`id`, `school_id` FK, `name` string(150), `short_name` string(30), `kind_id` FK lookups null (list
type `account_company_kind`: School, Trust, Society, Other — seeded), `is_default` bool, `address`
string(500) null, `phone` string(30) null, `email` string(150) null, `logo_path` string null, `pan`
string(10) null, `registration_no` string(60) null, `reg_12a` string(60) null, `reg_80g` string(60)
null, `books_from` date null, `own_letterhead` bool default false, `receipt_series` string(10)
default `shared` (`shared` | `own`, CHECK), `receipt_prefix` string(10) null, `is_active` bool,
`sort_order`, `alive` + `deleted_at`, timestamps. Unique `(school_id, name, alive)`. Exactly one
`is_default = 1` per school (enforced in `AccountCompanyService`).

### `account_company_user` (new)
`company_id` FK, `user_id` FK, unique pair. Super admin / admin never need rows (they see all).

### `account_company_boards` / `account_company_fee_charts` (new)
`company_id` FK + `lookup_id` FK lookups (board) / `fee_chart_id` FK. Unique on `(school_id,
lookup_id)` / `(school_id, fee_chart_id)` — one board/chart belongs to one company.

### `company_id` on the 22 accounts tables
Every table behind `ACCOUNTS_MODELS` (`tests/Feature/Accounts/AccountsScopingTest.php`): FK
`account_companies`, NOT NULL after backfill to the default company. Every unique key that started
with `school_id` now starts with `company_id` (voucher number + revision, source_key, group/ledger
system_key and name+alive, FY starts_on, period month_start, settings, budgets, asset tag, donation
receipt_no, cash closing day, cheque fee receipt, payment_mode_ledgers lookup). Index
`(company_id, ledger_id, voucher_date)` on `voucher_lines`.

### Other new columns
- `schools.accounts_company_by` string(10) default `board` (`board` | `fee_chart` | `manual`)
- `schools.board_change_rule` string(10) default `forward` (`forward` | `move`) — §5.4 default
- `schools.cashier_scope` string(10) default `all` (`all` | `own`) — §5.6
- `students.account_company_id` FK null — used in `manual` mode
- `users.account_company_id` FK null — the company this user last opened in Accounts
- `staff.account_company_id` FK null + table `staff_company_shares (staff_id, company_id, percent
  decimal(5,2))` — wave 2 payroll agent creates these two (not wave 1)
- `student_company_changes` (wave 2 fees agent): `student_id`, `from_company_id`, `to_company_id`,
  `effective_on`, `rule`, `user_id`, `note`, timestamps

### Ability
`accounts.companies` — Companies setup and every multi-company setting. Granted to admin and
principal only (migration + `Abilities` + Settings › Permissions list).

---

## 2. Models (`App\Models\Accounts\`)

- `AccountCompany` — `users()`, `boards()`, `feeCharts()`, scope `active()`, `isDefault()`,
  `displayName()` (short_name ?: name). School-scoped only (not company-scoped). Registered in
  `ACCOUNTS_MODELS` as school-scoped; the scoping test treats it as the one exception to the
  company scope.
- Every other accounts model: `use BelongsToSchool, BelongsToCompany;` and `company()` relation.

---

## 3. Context

### `App\Support\Context\AccountsContext` (singleton)
```php
companyId(): int                 // never null once a school exists (creates the default company lazily)
company(): AccountCompany
defaultCompanyId(): int
forCompany(int $companyId, callable $fn): mixed   // stack; restores after, also on exception
followUser(): void               // Accounts screens/routes call this: use users.account_company_id if allowed
switchTo(User $user, int $companyId): void        // checks access, saves users.account_company_id
allowedCompanies(?User $user = null): Collection  // super admin/admin: all active; others: pivot rows
canAccess(int $companyId, ?User $user = null): bool
forget(): void
```
Resolution order: top of the `forCompany` stack → (only after `followUser()`) the user's saved
company if still allowed and active → the default company. **Outside Accounts screens nothing calls
`followUser()`, so fees / payroll / store / dashboard / API run on the default company unless they
pass a company explicitly with `forCompany()`.**

### `App\Models\Concerns\BelongsToCompany`
Global scope `company` → `where(<table>.company_id, AccountsContext::companyId())`; `creating` fills
`company_id`. `withoutGlobalScope('company')` needs a `// scope-exempt:` comment.

### `App\Livewire\Accounts\Concerns\UsesAccountsCompany`
Trait for every `App\Livewire\Accounts\*` component: `bootUsesAccountsCompany()` →
`followUser()`. Middleware alias `accounts.company` does the same for `routes/accounts*.php`
controllers (PDF, prints).

---

## 4. Services

- `App\Services\Accounts\AccountCompanyService` — `create(array)`, `update(AccountCompany, array)`,
  `setDefault()`, `deactivate()`; on create installs the chart (`chart: 'school' | 'tally'`).
- `PostingService` — unchanged signatures; writes `company_id` from the context. `cancel()` /
  `alter()` / `approve()` run inside `forCompany($voucher->company_id)`.
- `FinancialYearService`, `AccountSetting::current()`, `ChartOfAccountsService` — unchanged
  signatures, everything per current company; chart caches keyed by company id;
  `install()` / `ensureInstalled()` act on the current company.
- `App\Services\Accounts\StudentCompanyResolver`
  ```php
  companyIdFor(Student|int $student): int   // by schools.accounts_company_by; fallback default company
  companyIdsFor(iterable $studentIds): array<int,int>
  unmappedCount(): int                      // students whose board/chart has no company
  ```
- Posters: `FeePoster`, `LwtcPoster`, `RtePoster` post inside
  `forCompany($resolver->companyIdFor($studentId))`; a cancel/refund of an earlier receipt posts in
  the company of the **original voucher** (`bySourceKey` looked up across companies of this school).
  `PayrollPoster`, `StockPoster` → default company in wave 1 (wave 2 payroll agent splits).
- Artisan `accounts:install`, `PostFeesToAccounts`, `PostPayrollToAccounts`,
  `PostInventoryToAccounts` — same rules.

---

## 5. Raw queries

Every `DB::table` / `join` / `selectRaw` over accounts tables adds
`where('<t>.company_id', $ctx->companyId())`. Wave 1 fixes PostingService, FY, chart, settings,
LedgerBalanceService. Wave 2 reports agent fixes the rest of `app/Services/Accounts`.

---

## 6. Tests

`Tests\Concerns\SetsUpAccounts` gains `$this->company` (default) and `makeCompany(array $attrs =
[]): AccountCompany` + `inCompany(AccountCompany $c, callable $fn)`. `AccountsScopingTest` checks
every model is school **and** company scoped (except `AccountCompany`).

---

## 7. Live

`database/accounts-multi-company-update.sql` — CREATE / ALTER / INSERT only, `IF NOT EXISTS` /
`INSERT IGNORE`, plus `migrations` rows. No DROP of tables, no DELETE of rows (dropping and
re-adding a unique index is allowed).

---

## 8. File ownership (wave 2)

| Agent | Owns |
|---|---|
| Reports | `app/Services/Accounts/*` except Posting/FY/Chart/Settings/LedgerBalance/AccountCompany/StudentCompanyResolver; their tests |
| Fees | `app/Livewire/Fees/*`, fee receipt numbering, fee reports, board-change flow, Fees views; `app/Listeners/Accounts/{Fee,Lwtc,Rte}Poster.php` tweaks |
| Payroll + store | `app/Services/Payroll/*`, staff form, `PayrollPoster`, `StockPoster`, inventory entry company pick |
| Screens | `app/Livewire/Accounts/*`, accounts views, Companies setup, switcher, user form ticks, prints / letterhead, Dashboard filter |

---

## 9. Deviations by wave 1

Wave 1 built everything above. Where it added to or differed from §1–§7:

**Tables**
- `account_companies.chart` string(10) default `school` (`school` | `tally`, CHECK) — added. The chart
  service must know which chart a company was given, because a `tally` company grows piece by piece
  (below). Fixed once the company is made (`AccountCompanyService::update()` ignores it).
- `account_company_boards` / `account_company_fee_charts` carry `school_id` too (the unique key
  `(school_id, lookup_id)` / `(school_id, fee_chart_id)` needs it).
- New unique keys are named `<old name>_co` (e.g. `uq_voucher_number_rev_co`). Where the old school key
  was the only index starting with `school_id`, a plain `idx_<table>_school` is added for school_id's
  foreign key. `voucher_lines` gets `idx_voucher_lines_company_ledger (company_id, ledger_id, voucher_date)`.
- The default company: name = school name, short_name = `schools.code` (else the name), kind School,
  address/phone/email copied from the school.

**'tally' chart (decided in wave 1)**
- A `tally` company gets **all 28 Tally groups** (every `definition()` row whose `tally` is set — the 15
  primary groups and Tally's 13 sub-groups such as Bank Accounts, Cash-in-Hand, Duties & Taxes) and only
  the ledgers in `ChartOfAccountsService::TALLY_ESSENTIALS`: `cash`, `bank`, `suspense`,
  `opening_difference`, `surplus`. `bank` is added to the four in the brief because
  `ledgerForPaymentMode()` lands every non-cash fee in the first bank ledger — without it a UPI receipt
  into a Tally company would be refused.
- Anything else of `definition()` (a school sub-group like `fee_income`, a ledger like `late_fine`) is
  laid down on its own, with the groups above it, the first time `ledger()` / `group()` /
  `systemLedger()` asks for it — new public method `installPiece(string $systemKey, ?int $schoolId)`.
  A ledger the school removed (soft-deleted) is still refused, as before.

**Context**
- `AccountsContext::companyIdOrNull(): ?int` (null only while no school exists — the global scope uses
  it) and `isFollowingUser(): bool` — added.
- Access: a school with **one active company** needs no ticks — everyone who can open Accounts has it
  (otherwise every accountant would lose Accounts the day this ships). With two or more, non-admins
  see only ticked companies.
- `followUser()` resolution: the saved company if still allowed → else the default company if
  allowed → else the first allowed one → else the default company (the screen must then refuse with
  `canAccess()`; wave 2 screens agent).
- `forCompany()` refuses (DomainRefusal) an id that is not one of the current school's companies.
- `User::accountCompanies()` (BelongsToMany) and `User::accountCompanyIds(): list<int>` — added.

**Services**
- `PostingService::bySourceKeyInAnyCompany(string $sourceKey): ?Voucher` — added (oldest match across
  the school's companies). `bySourceKey()` stays current-company. `reject()` also runs in the voucher's
  company.
- `AccountCompanyService::assignBoards(AccountCompany, list<int> $boardLookupIds)` and
  `assignFeeCharts(AccountCompany, list<int> $feeChartIds)` — added (a board/chart moves to this
  company; ones left out are unmapped). `create()` also takes `is_default => true`.
- `StudentCompanyResolver::mode(): string` — added. Board/chart maps are read fresh per call (no
  per-request cache), so a mapping changed earlier in the same request counts at once. A mapping to a
  switched-off company counts as unmapped (→ default). Fee-chart mode reads the student's enrollment in
  the current session, else their latest, through `FeeChartService::studentChartId()`.
- `FeePoster::companyIdForReceipt(int $receiptId, ?int $studentId): int` — added: the posted voucher's
  company, else the student's. **Refunds** (`FeeRefunded` names no receipt) post in the student's
  company of today. Every poster checks `bySourceKeyInAnyCompany()` first, so a replay after a board
  change never posts twice.
- `RecordFeeCheque` (cheque register) follows the receipt's company the same way.
- `LedgerBalanceService` pins the joined `vouchers` to the current company as well.
- `accounts:install` installs chart/settings/today's FY for **every company of the school**; fee-head
  ledgers and the `--demo` bank rename go to the default company only.
- `PostFeesToAccounts` / `PostPayrollToAccounts` / `PostInventoryToAccounts` commands check
  `bySourceKeyInAnyCompany()`.

**Not done in wave 1 (as planned)**: raw `school_id` queries in the other `app/Services/Accounts/*`
services (reports agent). They still return only the current company's rows wherever the query starts
from a company-scoped model, but `DB::table` / joined tables there are not yet pinned.

---

## 10. Wave 2 — payroll + store (what was built)

**Tables**
- `staff.account_company_id` (null = default company; with a split, the primary company) and
  `staff_company_shares (school_id, staff_id, company_id, percent decimal(5,2))`, unique
  `(staff_id, company_id)`, CHECK `percent > 0 AND percent <= 100`. Rows add up to exactly 100.00
  (`StaffCompanyService::save`, refused otherwise); no rows = one company.
- `payroll_line_company_shares (run_id, line_id, company_id, percent)` — the split **frozen per line
  when the sheet is paid** (`PayrollRunService::pay`). Vouchers, held salaries paid later, PF/ESI/PT/TDS
  deposits and reversals all read this snapshot, so changing a person's split later never moves a
  paid month. A sheet wholly in the default company writes no rows (stays exactly as before).
- `payroll_company_payments (source_type payroll_run|payroll_release|statutory, source_id, company_id,
  through_ledger_id, amount, voucher_id)` — the paid-through ledger **per company** when one payment is
  split. One-company payments write no rows; the old single column (`paid_through_ledger_id`,
  `release_through_ledger_id`, `statutory_payments.through_ledger_id`) holds the (first) ledger.
- `stock_entries.account_company_id`, `purchase_orders.account_company_id` (null = default company).

**Rules**
- Rounding (`StaffCompanyService::split`): every amount of a line (each earning and deduction
  component, employer PF, employer ESI) is cut per company to 2 decimals, half up; the **last company
  takes the rest**. A company's net for the line = its earnings − its deductions, so each company's
  voucher balances and the companies add up to the sheet exactly. Held salary is cut the same way,
  capped at each company's net. Company order everywhere: default first, then `sort_order`, then id.
- **Advances**: given, repaid and recovered in the person's **primary company** — the one company, or
  the largest share (tie → the first in company order). The ADVANCE deduction on a sheet goes wholly to
  the primary company of the frozen split. If that makes a company's net for a person negative, `pay()`
  refuses with the person's name ("lower the instalment or change the split").
- **Keys**: one company → the old keys (`payroll_run:<id>:paid`, `payroll_line:<id>:released`,
  `statutory:<id>:paid`), posted in that company (which may be a non-default company). Split →
  `payroll_run:<id>:co<company>:paid`, `payroll_line:<id>:co<company>:released`,
  `statutory:<id>:co<company>:paid`. Reversal tries the old key and every company key of the school, so
  runs posted before multi-company still reverse.
- **Statutory deposits** of a split month are cut in proportion to what each company still owes (or,
  nothing owed, to what each was due); companies with nothing to take are left out.
- **Store**: an entry posts in `account_company_id` (picked on Stock in / Stock out / the order; the
  order's for goods against it; the student's for a sale / handover / student return; the vendor
  ledger's company for a return to a vendor; the original's for a correction; default otherwise). The
  vendor must be a ledger of that company.
- **Ledger in another company** (`App\Support\Accounts\CompanyLedgerMap::inCompany`): same company →
  itself; a chart `system_key` → that key in the target company (`systemLedger`, laid down on first
  use); otherwise the target's ledger with `system_key = 'mapped:<source ledger id>'`, made the first
  time with the same name (" (2)" if taken), kind and code, under the target's group with the system_key
  of the source's nearest system group. A `mapped:` copy maps back to its source. Never by name alone.
  Used for item-category ledgers (StockPoster) and salary-component ledgers (PayrollPoster).
