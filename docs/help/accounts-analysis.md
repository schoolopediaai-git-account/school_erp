---
module: M10
title: Accounts analysis — charts of income, expense, fees and vendors
roles: [super_admin, admin, principal, accountant, auditor]
abilities: [accounts.analysis]
screens:
  - /accounts/analysis
keywords:
  - analysis
  - charts
  - graph
  - dashboard
  - power bi
  - income vs expense
  - surplus
  - deficit
  - where the money went
  - fee collection
  - payment mode
  - fee ageing
  - cash flow
  - salary ratio
  - vendors
  - forecast
  - saved view
audience: accounts, principal
---

# Accounts analysis

**Accounts → Analysis** shows the school's money at a glance: what came in, what went out, and what needs a look. Every figure is read from the posted vouchers, the same way the account reports read them — a chart and its report never disagree.

## The filter bar

The filters at the top apply to every tile and chart:

- **Financial year**, then **From month** and **To month** inside it. The page says the exact dates it is showing under the heading.
- **Compare with last year** — adds the same months of last year beside this year (dotted lines, grey bars).
- **Ledger group** and **Ledger** — narrow income and expense to one group (say, Transport expenses) or one ledger.
- **Cash / bank** — narrow the cash and bank figures to one account.
- **Class** and **Section** — two separate dropdowns; they narrow the fee charts. Pick the class first.

On a phone the filters are folded away; tap **Filters** to open them. The number beside it says how many are in use.

## Click a chart to narrow the page

- Click a **month** on the income/expense, surplus, salary or payment-mode chart: the whole page shows that month.
- Click an **expense group** on "Where the money went": every chart shows only that group, and this chart lists its ledgers. Click a ledger to narrow further.
- Click a **class** on the fee chart: the fee charts show that class.
- Click a **day** on the cash and bank line: its Day Book opens.
- Click a **vendor**: its Ledger Vouchers open for the same dates.
- Click a bar on **fee still owed**: the fee dues list opens on that age.

Each filter in use shows as a chip under the filter bar. Press × on a chip to take it off, or **Clear all**.

**Day Book** (top right) opens the vouchers behind the page: the Ledger Vouchers when one ledger is picked, otherwise the Day Book, for the same dates.

## The tiles

Income, expense, surplus (or deficit), cash + bank at the end of the range, fee collected as a share of fee billed this session, and vendor bills still open. Under each: last year's figure for the same months and the change.

## The charts

1. **Income and expense, month by month** — two lines; last year dotted with Compare on.
2. **Surplus or deficit each month** — bars above or below the zero line; a deficit bar is red and the tooltip gives the figure.
3. **Where the money went** — expense groups, largest first.
4. **Fee billed and collected, class by class** — with the share collected as a line (right axis). Reads the academic session that starts with the financial year.
5. **Fee received, by payment mode** — fee receipts posted to the books, month by month, stacked by mode. A cancelled receipt nets to zero.
6. **Fee still owed — how old** — the same buckets as the Fee dues list.
7. **Cash and bank, day by day** — the closing balance of every day, and the lowest day.
8. **Salary against fee income** — salary bars and salary as a share of fee income.
9. **Spend by head against last year** — there are no budgets yet, so the mark on each bar is last year's spend on the same head for the same months.
10. **Top 10 vendors** — billed, paid and still owed; and **vendor bills still open — how old**, counted from each bill's own date.
11. **The next three months, estimated** — each month at the average income, salary and other expense of the last three complete months, starting from today's cash and bank. A warning shows if cash and bank could go below zero. It is a plain average, not a promise.

There are no pie charts: bars show small differences more clearly.

Every chart has a **PNG** button to download it as an image for a meeting.

## Saved views

Set the filters, type a name under **Saved views** ("Monthly review", "Transport") and press **Save view**. Click a saved view to open it again; × deletes it (the figures are not touched). Saving under a name you already have replaces that view. Your views are yours — nobody else sees them.

## Who can see it

Anyone with **Accounts analysis** (`accounts.analysis`): principal, admin, accountant and auditor by default. Others get "not allowed".
