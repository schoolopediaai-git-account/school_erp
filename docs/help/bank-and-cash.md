---
module: M10
title: Bank and cash — cash closing, petty cash, cheques and bank reconciliation
roles: [super_admin, admin, principal, accountant]
abilities: [accounts.bank]
screens:
  - /accounts/bank
keywords:
  - cash closing
  - cash count
  - day end
  - shortage
  - excess
  - petty cash
  - float
  - top up
  - cheque
  - cheque register
  - bounce
  - bounced cheque
  - deposit
  - bank reconciliation
  - brs
  - bank statement
  - bank charges
  - bank interest
audience: accounts, principal
---

# Bank and cash

Open **Accounts → Bank and cash**. It has four parts: **Cash closing**,
**Petty cash**, **Cheque register** and **Bank Reconciliation**.

## Cash closing — count the cash at the end of the day

Press **Close the day**.

1. Choose the Cash-in-Hand ledger (*Cash* or *Petty cash*) and the day.
2. Count each note and coin into its box — the total adds itself up. Or type the
   total in **Or the total counted**.
3. The panel shows the balance **as per books**, the amount counted, and
   whether it is **Short**, **Over** or **Matches**.
4. If it is short or over, write the reason, then press **Close the day**.

A shortage or an excess is posted at once as a Journal, so after the closing
the books agree with the cash in hand:

- **Short** — Cr Cash for the missing amount.
- **Over** — Dr Cash for the extra.

The other side goes to **Cash shortage** (Indirect Expenses) or **Cash excess**
(Indirect Incomes). Once the cause is traced — a staff member who owes the
money, say — transfer it with a Journal (for example to a staff advance).

Each account can be closed once a day. The list shows every closing between the
two dates you choose.

## Petty cash — keep it at the float

The **float** is the fixed amount the cashier keeps for small expenses (for example
₹5,000). Set it in **Accounts settings**.

The page shows the petty cash balance (Dr), the float, and the shortfall.
Choose the ledger it comes from (Cash / Bank) and press **Top up** — a Contra
voucher for exactly the shortfall, so petty cash is back at the float. Petty
expenses themselves are Payment vouchers from **Petty cash**.

## Cheques — from the counter to the bank

**Fee cheques appear by themselves.** When a fee is collected by cheque, the cheque
is added to the register as **In hand**, for the amount of the Receipt. Open it
(press its number) to fill in the cheque number and bank if they are missing.

Any other cheque — a donor's cheque, a cheque given to a vendor — is added with
**Add cheque**. Give the Vch No. of the Receipt or Payment it settles (for
example `RV/2026-27/0012`) so that a bounce can reverse it.

On each cheque still open:

- **Deposit** — the date it went into the bank.
- **Cleared** — the date the bank passed it. The bank ledger entry is also
  marked cleared for the Bank Reconciliation.
- **Bounced** — the date and the reason. For a **fee cheque, the fee receipt is
  cancelled**: the fee is due from the parent again and its Receipt voucher is
  reversed. For any other cheque its voucher is reversed.

A cheque issued and then torn up is cancelled from its panel with **Cancel cheque**.
A fee receipt cancelled at the fee counter cancels its cheque too.

Filter the register by the cheque's date, received or issued, and status. *Not yet
cleared* shows every cheque still in hand or deposited.

## Bank Reconciliation — match the bank statement with the books

1. Choose the **Bank ledger** and **Reconcile up to** (the statement's last date).
2. Press **Upload statement** and choose the file from the bank's website (CSV or
   Excel). The page finds the date, description, withdrawal, deposit and balance
   columns by their headings; if your bank calls them something else, choose them
   in **Columns**. A file with one amount column, minus for withdrawals, takes the
   same column for both.
3. Press **Read and match**. Each statement line is matched to an entry in the
   books of the same amount, dated up to 3 days either side. Uploading the same
   statement again skips the lines already read.

What is left shows in two lists:

- **On the statement, not matched** — usually bank charges and interest. Press
  **Post as bank charges** or **Post as bank interest** to enter it in the books
  and match it in one step. If it is really an entry already in the books, press
  **Pick to match** and then **Clear** on that entry.
- **In the books, not cleared** — cheques deposited that the bank has not credited
  yet, and cheques issued that have not been presented. Press **Clear** when the
  bank passes one (the date is the **Clear on** box, or the picked statement line's
  date). **Unclear** under *Cleared in the last 45 days* takes a mark off.

**Auto-match** runs the matching again at any time.

### The Bank Reconciliation Statement (BRS)

At the bottom:

| | |
|---|---|
| Balance as per Company Books | |
| Less: deposits not yet credited by the bank | |
| Add: payments not yet debited by the bank | |
| Add: credits on the statement not in the books | |
| Less: debits on the statement not in the books | |
| **Balance as per Bank** | |

It must equal the **closing balance on the statement**. When the statement had a
balance column, that figure is filled in by itself; otherwise type it. The page
says **Agrees** or how much it differs by. **Download PDF** gives the statement for
the file.

## Who can use it

People with **Bank and cheques** (`accounts.bank`) — the accountant, the
principal and the admin.
