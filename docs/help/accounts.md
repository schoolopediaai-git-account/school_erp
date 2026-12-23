---
module: M10
title: Accounts — vouchers, Day Book, approval and cancellation
roles: [super_admin, admin, principal, accountant, clerk, auditor]
abilities: [accounts.view, accounts.entry, accounts.approve, accounts.journal]
screens:
  - /accounts
  - /accounts/day-book
  - /accounts/voucher
  - /accounts/entry
keywords:
  - accounts
  - voucher
  - receipt
  - payment
  - contra
  - journal
  - day book
  - cash book
  - bank deposit
  - dr cr
  - cancel voucher
  - alter voucher
  - approve
  - reject
  - pending
  - waiting for approval
  - cashier limit
  - approval limit
  - print voucher
  - income
  - expense
  - rte
  - rte claim
  - rte fee income
  - government payment
audience: accountant, principal, auditor
---

# Accounts

The Accounts module follows Tally. Every transaction is a **voucher** —
Receipt, Payment, Contra, Journal, Sales, Purchase, Debit Note, Credit Note —
posted Dr / Cr to ledgers under Tally's groups. Fee receipts, payroll and the
store post their own vouchers; Voucher entry is for everything else.

**Accounts** (the dashboard) shows the closing balance of every Cash-in-Hand
and Bank Accounts ledger today (`12,500.00 Dr`), this month's income and
expenses, vouchers pending approval, and the last ten vouchers. The buttons
**Receipt**, **Payment**, **Contra** and **Journal** open Voucher entry on
that type.

## Voucher entry

**Accounts → Voucher entry** (`/accounts/voucher`) works like Tally's voucher
screen:

| Key | Voucher |
|---|---|
| F4 | Contra — cash deposited in / withdrawn from bank, bank to bank |
| F5 | Payment |
| F6 | Receipt |
| F7 | Journal — no cash or bank: depreciation, provisions, rectification |
| F8 / F9 | Sales / Purchase |
| Ctrl+F8 / Ctrl+F9 | Credit Note / Debit Note |

F2 changes the date, Ctrl+A saves, Alt+2 duplicates, Alt+C creates a ledger
from inside the voucher, Esc goes back. Each line takes a **Narration**; a
Sundry Creditor line asks for **Bill-wise** details (New Ref, Agst Ref,
Advance). Dr must equal Cr before the voucher saves. A Journal needs the
*Post journal entries* permission.

## Money from the government for RTE

When the government pays the school's RTE claim, enter it as a Receipt:

1. **Accounts → Voucher entry**, press **F6** (Receipt).
2. **Received in**: the bank account the money came into.
3. Ledger: **RTE fee income**, with the amount.
4. **RTE claim for session**: pick the academic session this money is for.
   The field shows only on the RTE fee income line, and the voucher does not
   save without it.
5. One bank credit for two sessions? Add a second RTE fee income line and
   split the amount: one line per session.

**Student fees → RTE claims** reads these receipts and shows Received and Still
due for each session. Cancel the receipt and its money comes off that session.
An RTE receipt entered before this field existed has no session: open it with
**Alter**, pick the session and save.

## Why is a voucher "Waiting for approval"?

Two limits are set on **Accounts settings**:

- **Cashier limit** (₹2,000 unless changed). Somebody who may enter vouchers
  but may neither approve nor post Journals (the cashier) cannot post a
  Payment above this.
- **Approval limit** (₹10,000 unless changed). A Payment above this, entered
  by somebody without the *Approve vouchers* permission, is saved with its
  number but **counts in no balance** until it is approved.

Anybody with *Approve vouchers* (principal, accountant) posts directly,
whatever the amount. Receipts and Contras are never held.

## Approve or reject a voucher

1. On **Accounts**, click the **Pending approval** tile — the Day Book opens
   with only those vouchers.
2. Open a voucher and read its Particulars (Dr / Cr) and Narration.
3. Press **Approve** to post it, or **Reject**, type the reason, and press
   **Reject voucher**. A rejected voucher keeps its number and never counts.

## The Day Book

**Accounts → Day Book** lists every voucher between two dates — today by
default. Change **From** and **To**, or filter by **Vch Type**, **Ledger**,
**Status** and **Entered by**. Click a Vch No. to open the voucher: its
Particulars with Dr / Cr amounts, then the Narration.

## Cancel or alter a voucher

Nothing in the books is edited in place or deleted.

- A voucher made on Voucher entry is **altered** there (cancel + new, same
  number, kept in the edit log).
- Any other voucher is **cancelled**: open it in the Day Book, press
  **Cancel voucher** (red), type the reason and confirm. A reversal voucher
  is posted with its own number; the original stays in the Day Book, struck
  through and marked *Cancelled*.
- A voucher posted from Fees, Vendors, Payroll, the Store or the Opening
  Balances is cancelled on that screen; the Day Book says where.

The reversal carries the original's date when that month is still open, so
the month nets to zero. If the month is locked, it is dated today.

## Print a voucher

Open the voucher and press **Print**. The PDF (Receipt Voucher, Payment
Voucher …) has the school's letterhead, the Particulars with Debit and Credit
columns, the amount in words and boxes for *Prepared by*, *Approved by* and
*Receiver*. A cancelled, pending or rejected voucher prints with that stamped
on it.
