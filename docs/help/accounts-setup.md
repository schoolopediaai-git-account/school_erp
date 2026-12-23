---
module: M10
title: Accounts setup — ledgers, opening balances, payment modes and month locks
roles: [super_admin, admin, principal, accountant]
abilities: [accounts.view, accounts.settings, accounts.journal, accounts.lock]
screens:
  - /accounts/ledgers
  - /accounts/opening-balances
  - /accounts/settings
keywords:
  - ledger
  - chart of accounts
  - account group
  - bank account
  - opening balance
  - go-live
  - books beginning
  - sundry creditors
  - tally groups
  - opening balance difference
  - payment mode
  - cash ledger
  - month lock
  - lock month
  - unlock month
  - approval limit
  - cashier limit
  - petty cash
  - cash basis
  - accrual basis
  - financial year
audience: accountant, principal
---

# Accounts setup

Four things are set up once, before the first voucher: the **groups and
ledgers**, the **Opening Balances**, the **Cash / Bank ledger for each payment
mode**, and later, month by month, the **month locks**.

## Groups and ledgers

**Accounts → Ledgers** shows the Chart of Accounts on Tally's 28 predefined
groups — Capital Account, Loans (Liability), Current Liabilities (Duties &
Taxes, Provisions, Sundry Creditors), Suspense A/c, Fixed Assets, Investments,
Current Assets (Bank Accounts, Cash-in-Hand, Deposits, Loans & Advances,
Stock-in-Hand, Sundry Debtors), Sales Accounts, Direct / Indirect Incomes,
Purchase Accounts, Direct / Indirect Expenses — with the school's sub-groups
(Fee income, Staff expenses …) under them. Each ledger shows its **Closing
Balance** as on today, Dr or Cr (`12,500.00 Dr`), worked out from the posted
vouchers.

- **Search** by a ledger's name or code, or pick a **Nature** (Assets,
  Liabilities, Income, Expenses, Capital).
- Click a ledger's name (or **Ledger Vouchers**) to see every voucher in it
  for this financial year, Opening Balance to Closing Balance with the running
  balance.
- **Add ledger** — the name (the group is suggested from it), **Under** which
  group, an optional code, and the type:
  - *Cash* or *Bank* — under Cash-in-Hand or Bank Accounts. For a bank, fill in
    the bank, account number, IFSC and branch.
  - *Party* — a Sundry Creditor or Sundry Debtor, maintained bill-wise.
  - *General* — everything else.
- **Add group** — a sub-group under an existing group, such as "Hostel
  Expenses" under Indirect Expenses. It takes its nature from the parent.
  Tally's 28 groups cannot be renamed, moved or removed.
- **Group check** lists ledgers and groups the school created itself, until
  the accountant confirms each is under the right Tally group, or moves it.
- **Switch off** a ledger not in use. Past vouchers stay in every report; it
  is no longer offered in new vouchers. Predefined ledgers used in automatic
  postings (Cash, fee heads, Late fine, Opening balance difference …) always
  stay on.
- **Remove** (the red button inside Edit) is only for a ledger created by
  mistake. It is refused for a predefined ledger, a ledger with any voucher
  (switch it off instead), and a ledger a payment mode posts to.
- A ledger with vouchers can be renamed and moved to another group of the
  same nature, never to a different nature.

Creating, altering and removing need the **Accounts settings** permission.

## Opening Balances

**Accounts → Ledgers → Opening Balance** (needs *Post journal entries*). Enter
each ledger's balance on the **Books Beginning** date: Cash-in-Hand, each bank,
Fixed Assets, loans, Sundry Creditors, Capital Account.

1. Set **Books Beginning from** — usually 1 April.
2. Type each balance in the **Debit (Dr)** box (cash, bank, assets) or the
   **Credit (Cr)** box (loans, creditors, capital). A ledger takes one or the
   other, not both.
3. The bar at the bottom shows **Total Dr**, **Total Cr** and the
   **Difference** as you type. Any difference goes to *Opening balance
   difference* (Suspense A/c) on posting — clear it later with a Journal once
   traced.
4. **Post Opening Balances.** One Journal carries them all, dated the day
   before Books Beginning, so every report from that day opens with them.

Once posted, the Journal is shown read-only. To correct it, press **Cancel and
re-enter** and give a reason: a reversal Journal is posted (nothing is
deleted), and the figures return to the form to correct and post again. This
is refused while the month before Books Beginning is locked.

## Payment mode → Cash / Bank ledger

**Accounts → Accounts settings.** Every payment mode (Cash, Cheque, UPI,
Card…) posts to one Cash-in-Hand or Bank Accounts ledger. Out of the box, Cash goes to *Cash* and
everything else to the first bank account; a mode with no choice of its own shows
**Default**. Pick another ledger and it is saved straight away; it affects new vouchers
only. To offer a second bank here, create its ledger under Bank Accounts first.

The same card holds the **basis** (cash or accrual — accrual is saved, but posting fees as
they fall due comes in a later release), the **approval limit** (a Payment voucher above it waits
for the principal), the **cashier limit** (a cashier's Payment above it waits for approval)
and the **petty cash float** (imprest).

## Month locks

When a month's books are reviewed, the principal locks it (needs *Lock and unlock months*):
**Accounts settings → Month locks**, then **Lock** beside the month. In a locked month
no voucher can be entered, approved or cancelled; a voucher dated in it is refused with a
message naming the month. **Unlock** opens it again, and who unlocked it, and when, is
recorded. Choose another **financial year** at the top of the card to see its months.

The **Financial years** list shows each year (1 April – 31 March) and whether it is open.
A year is created by itself with its first voucher. A year is closed, and reopened after
audit, on the Year-end page.
