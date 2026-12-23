---
module: M10
title: Budget, fixed assets, donations and monthly expenses
roles: [super_admin, admin, principal, accountant, clerk, auditor]
abilities: [accounts.reports, accounts.settings, accounts.view, accounts.journal, accounts.entry, accounts.approve]
screens:
  - /accounts/budgets
  - /accounts/fixed-assets
  - /accounts/donations
  - /accounts/recurring
keywords:
  - budget
  - budget vs actual
  - variance
  - over budget
  - fixed asset
  - asset register
  - depreciation
  - wdv
  - slm
  - written down value
  - donation
  - donor
  - 80g
  - pan
  - receipt
  - monthly expense
  - recurring
  - rent
  - reminder
audience: accounts, principal
---

# Budget, fixed assets, donations and monthly expenses

## Budget — Accounts → Budget

**Set budget** (needs *Accounts settings*): one yearly amount for each income and expense
ledger. Leave a box blank for no budget.

- **Copy last year's actuals** fills the boxes with what was actually received and spent last
  financial year, rounded up to the rupee.
- **Copy last year's budget** fills them with last year's budget.
- Copying only fills the boxes — press **Save budget** to keep them. A closed financial year's
  budget cannot change.

**Against actual** (anyone with *Account reports*): every ledger with a budget or a voucher,
grouped as in the chart of accounts, with

- **Actual** — what the books show for the year (or up to the date in *Actuals up to*);
- **Variance** — actual minus budget;
- **Used** — actual as a percentage of the budget.

An expense above its budget is shaded and marked **Over budget**. Income below its budget is
marked **Short of budget**. Pending (unapproved) vouchers do not count.

## Fixed assets — Accounts → Fixed assets

The register lists every asset by its ledger (Furniture, Computers, Lab equipment, Vehicles,
Building, or any ledger you add under *Fixed assets*): cost, depreciation this year,
accumulated depreciation and **written-down value** at 31 March of the chosen year.

**Add asset** (needs *Post journal entries*): tag, name, ledger, place, purchase date, cost,
method and rate. The rate fills in from the ledger's usual rate — Furniture 10%,
Computers 40%, Lab equipment 15%, Vehicles 15%, Building 10% (WDV) — and can be changed.

- Tick **Post a Payment voucher now** to post the purchase (Dr the asset ledger, Cr Cash / Bank)
  at the same time. Leave it unticked when the purchase is already in the books through a
  Purchase bill or the Opening Balances.
- For an asset bought before the Books Beginning date, type the **depreciation charged
  before these books**, so its value starts right.

### How depreciation is worked out

- **WDV (written-down value):** rate % of what the asset is worth at the start of the year
  (cost less all depreciation charged before).
- **SLM (straight line):** rate % of the cost every year, until it is worth nothing.
- **Part year:** in the year it is bought, only the days from the purchase date count —
  *days held ÷ days in the year*. The same in the year it is disposed of (up to the disposal
  date). A whole year held is the whole rate.
- Never below zero; rounded to the paisa.

**Run depreciation** shows each asset's figure first. **Post depreciation** then posts **one
Journal dated 31 March**: Dr Depreciation, Cr each asset ledger. It can be run from
1 March of that year. Running it twice does nothing the second time. To redo it (a wrong
rate), cancel that Journal in the Day Book, correct the asset, and run again.

Once depreciation is charged on an asset, its cost, ledger, method, rate and purchase date are
fixed. Name, tag, place, notes and disposal can still change.

**Disposal:** sold, scrapped or lost — enter the date and what it was sold for. Depreciation
stops on that date. The register does not post the sale itself: book the money through
a **Receipt** voucher to *Scrap sale*, and write off what is left on the asset ledger with a **Journal**.

**Remove** is only for an asset entered by mistake, and is refused once it has depreciation or a
standing purchase voucher.

## Donations — Accounts → Donations

**Record donation** (needs *Enter income and expenses*): donor, PAN, address, date, amount,
the ledger credited, purpose, the account debited (Cash / Bank) and the cheque or UTR number.

- **Ledger (Cr)** — *Donations* for a general gift; a fund such as the **Building fund** when the
  donor earmarks it.
- Every donation gets its own receipt number, a new series each financial year:
  `DON/2026-27/0001`. A Receipt voucher (RV) is posted at the same time.
- **80G receipt:** tick *Give an 80G receipt*, type the donor's PAN and the school's 80G
  registration number. The printed receipt then carries the section 80G statement. For now the
  registration number is typed on each donation (it is saved with that receipt, so a reprint
  matches the original).

**Receipt** prints the donation receipt (PDF). **Cancel** (needs *Approve entries*) reverses the
voucher; the receipt keeps its number and prints "Cancelled".

## Monthly expenses — Accounts → Monthly expenses

Rent, internet, an AMC — a Payment voucher every month. **Add monthly expense**: narration,
expense ledger, paid to, amount, the day of the month it falls due, and the account (Cash / Bank). In a
shorter month it falls on the last day (31 means "last day of the month").

- On the due day, at 8 am, the **bell** reminds everyone who enters expenses — once a day.
- **Post now** posts this month's Payment voucher (Dr the expense ledger, Cr Cash / Bank), dated
  today. The cashier and approval limits apply as on any Payment: above the approval limit it waits for approval.
- Each one posts once a month; the list shows **Due**, **Posted**, **Upcoming** or **Paused**.
- Untick **Active** to pause one without losing it.
