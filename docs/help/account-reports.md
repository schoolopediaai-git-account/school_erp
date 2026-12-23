---
module: M10
title: Account reports — Cash Book, Bank Book, Ledger Vouchers and the final accounts
roles: [super_admin, admin, principal, accountant, auditor]
abilities: [accounts.reports]
screens:
  - /accounts/reports
keywords:
  - cash book
  - bank book
  - ledger statement
  - ledger vouchers
  - khaata statement
  - income and expenditure
  - receipts and payments
  - trial balance
  - balance sheet
  - month-wise comparison
  - expense by category
  - account reports excel
  - account reports pdf
---

# Account reports

**Accounts → Account reports** shows nine reports, all read straight from the posted
vouchers. Nothing here changes a voucher.

## Picking the dates

Every report has an explicit **From** and **To** date. The quick buttons fill them in:
**Today**, **This month**, **Last month**, **This FY** (1 April to today) and **Last FY**
(1 April to 31 March of the previous year).

- **Trial Balance** and **Balance Sheet** are read *as of* the To date.
- **Month-wise comparison** always shows April to March of the financial year that holds
  the From date.

## The reports

| Report | What it shows |
|---|---|
| Cash book | Every line on the cash ledgers — all of them together, or one — with the opening balance, a running balance and the closing balance |
| Bank Book | The same for one bank ledger (the first one if you pick none) |
| Ledger Vouchers | Any ledger's vouchers for the dates, Opening Balance, running balance (Dr / Cr) and Closing Balance |
| Income & Expenditure | Tally's layout, expenditure on the left and income on the right. First the direct part (Sales and Direct Incomes against Purchase and Direct Expenses) ending on the gross surplus; then the indirect part, which brings the gross surplus in and ends on the surplus or deficit |
| Receipts & Payments | Opening cash and bank, what came in and went out grouped by the other account, and closing cash and bank. Opening + receipts − payments always equals closing. Transfers between cash and bank are left out, and so is a cancelled entry when its reversal falls in the same dates |
| Trial Balance | Group-wise: each primary group, opening into its sub-groups and ledgers, in a debit and a credit column. A group shows its ledgers' debit balances and credit balances separately, so the two totals are always equal |
| Balance Sheet | Tally's layout: Liabilities (with Capital Account) on the left, assets on the right, each as primary groups. Until the year-end close exists, the net of all income and expense to date shows as one line, "Income & Expenditure A/c" |
| Month-wise comparison | Every income and expense ledger, twelve months side by side, with totals and the surplus per month |
| Expense by category | Expense groups and their ledgers, largest first, with each one's share of the total |
| Group Summary | One group opened: its sub-groups and ledgers with opening balance, debit, credit and closing balance. The group's total is the sum of what is under it |
| Group Vouchers | Every entry on the ledgers under a group, with a running balance |
| Columnar (month by month) | A group or a ledger, one column per month (twelve at most) |
| Outstanding payables | Vendor bills still unpaid, bill by bill, aged 0–30, 31–60, 61–90 and over 90 days from the bill's date. Advances paid ahead stand against the bills; anything else on the ledger shows as "On account" |
| Outstanding receivables | What is owed to the school — Sundry Debtors and the RTE receivable |
| Cash Flow | Cash and bank month by month: opening, what came in and went out under each group, closing |
| Funds Flow | Where the funds came from and where they went over the dates, group by group |
| Ratio Analysis | Salary to fee income, current ratio, working capital, months of expenses the cash and bank would cover, surplus to income, fee income to total income |

Balances show as an amount with **Dr** or **Cr** beside it. A cancelled voucher still
appears in the books, marked "(cancelled)", next to its reversal; together they come to zero.

## Opening the vouchers behind a figure

Click any underlined ledger name to open its **Ledger Vouchers** for the same dates. In
the books, the underlined name in *Particulars* is the account on the other side of the
entry. Click a group name to open its **Group Summary**, and a voucher number to open the
voucher. **Back** (or Esc) climbs back up one step at a time.

The **+** beside a group shows what is under it; **Open every group** (Alt+F1) opens them
all, and the Excel and PDF files then carry them too.

Keys, as in Tally: **Enter** opens the name you are on, **↑ ↓** move between names,
**Esc** goes back, **F2** jumps to the dates, **Alt+F1** opens every group.

## Excel and PDF

**Excel** and **PDF** at the top download the report on screen, with the same dates. The
files carry every line, even when the screen shows a long book a page at a time. Amounts in
Excel are numbers, so you can total a column.

## Who can see it

Anyone with **Account reports** (`accounts.reports`): by default the principal, the
accountant and the auditor. Others get "403 — not allowed" on the screen and on the files.
