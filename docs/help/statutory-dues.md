---
module: M16
title: PF, ESI, PT and TDS — what a salary month owes the government, recording the deposit, and the returns
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.view, payroll.pay]
requires: [payroll]
screens:
  - /payroll/statutory
keywords:
  - pf
  - provident fund
  - epf
  - eps
  - ecr
  - ecr file
  - uan
  - esi
  - esic
  - ip number
  - professional tax
  - pt
  - tds
  - income tax
  - challan
  - trrn
  - statutory
  - statutory dues
  - pf deposit
  - pf payable
  - esi payable
  - tds payable
  - pf report
  - esi report
  - pf kaise jama kare
  - pf jama karna
  - esi jama karna
  - tds jama karna
  - sarkar ko jama
  - challan kaise daale
  - pf return
audience: accounts
---

# PF, ESI, PT and TDS

**Staff → Payroll → PF, ESI, PT and TDS.** When a month's salary is paid, the
PF, ESI, professional tax and TDS cut from it — and the school's own PF and
ESI share — are held in accounts as *payable* until they are deposited with
the government. This page shows, for one salary month, how much of each is
due, what has been deposited and what is left; records each deposit; and
gives the returns to file it with.

Only a **paid** salary sheet counts. A sheet that is approved but not paid
owes nothing yet (its returns can already be checked); a reversed sheet drops
out.

## See what is due

1. Go to **Staff → Payroll → PF, ESI, PT and TDS**. It opens on the latest
   month whose salary was paid.
2. Choose another **Month** if needed.

Each of the four cards shows:

| Line | What it is |
|---|---|
| **Due** | What the paid sheet put into that payable. For PF and ESI, *Staff … + school …* splits it into the staff share cut from salary and the school's own share |
| **Deposited** | The deposits recorded for that month, not counting reversed ones |
| **Balance** | Due less deposited. *To deposit* while some is left, *Settled* when it is all deposited |
| **Deposited extra** | Shown instead of Balance when more was deposited than is due — for example when the salary sheet was reversed after its PF was deposited. It says *More than due* in red |

**Other months not settled** lists every earlier month that still has a
balance (or an extra deposit). **Show …** opens that month.

## Record a deposit

<!-- ability: payroll.pay -->

1. On the card (PF, ESI, PT or TDS), press **Record deposit**. A side panel
   opens with the balance already in **Amount deposited**.
2. Check the amount. Choose **Paid from** — the bank account or cash it went
   out of — and the **Date deposited**.
3. Type the **Challan no.** — the challan number, CIN or TRRN the portal gave.
4. Press **Record deposit**.

One payment voucher goes into accounts: the PF (or ESI, PT, TDS) payable goes
down by the amount, and so does the bank or cash account. The card's balance
goes down at once.

A deposit can be part of the balance; record the rest the same way later.

### More than is due

The amount cannot be more than the balance by accident. If it is — interest
or damages paid with a late deposit, or a deposit made before the salary
sheet was paid — the panel shows **More than due: record it anyway**. Tick it
and say why in **Note**; without the tick and the note the deposit is refused.

The date cannot be in the future, or before the first day of the salary
month.

## Reverse a deposit

<!-- ability: payroll.pay -->

A deposit recorded by mistake (wrong month, wrong amount, recorded twice) is
reversed, never edited or deleted:

1. Under **Deposits for …**, press **Reverse** on the deposit.
2. Type the **Reason** and press **Reverse deposit**.

Its voucher is cancelled in accounts and the amount is due again. The deposit
stays in the list, struck through, marked *Reversed* with who, when and why.
Record the correct deposit afresh.

Reversing is for a recording mistake. Money the government refunds is not a
reversal.

## The returns

Under **Returns for …**, choose **PF**, **ESI**, **PT** or **TDS**. Each is
made from the month's approved or paid salary sheet, as the sheet was built —
a later change to a salary or a staff record does not change it.

| Return | Columns |
|---|---|
| **PF** | UAN, name, gross, EPF wages (after the PF wage ceiling), EPS and EDLI wages (up to ₹15,000), the staff 12%, the school's share split into **EPS** (pension, 8.33% of wages up to ₹15,000 — at most ₹1,250) and **EPF** (the rest), NCP days (days cut for loss of pay) |
| **ESI** | IP number, name, paid days, gross, the staff and school shares at the month's ESI rates |
| **PT** | Staff-wise professional tax |
| **TDS** | Staff-wise TDS, with PAN from the staff record |

**Download Excel** saves the return as a spreadsheet.

On PF, **Download ECR file** saves the text file EPFO's portal takes (one
line per member, fields joined by `#~#`). Staff with no UAN are left out and
named under **No UAN** — add the UAN on the staff record and build the month
again before filing.

> **Check before filing.** The EPS split and the ECR layout follow the rules
> as they were known when this was built and still await the accountant/CA
> sign-off. Compare the first ECR file with EPFO's current format (and a file
> the portal accepted) before uploading it.

## Who can do what

| Action | Ability |
|---|---|
| See the page, the returns and the downloads | `payroll.view` |
| Record or reverse a deposit | `payroll.pay` |

## Problems

- **Nothing is due though the salary is approved.** Dues start when the sheet
  is paid. Pay it on the salary sheet first.
- **“Nothing of PF is due for …”** — the month has no paid sheet. Choose the
  right month, or tick *More than due* with a note if it really is an advance
  deposit.
- **“… is more. Tick More than due and say why”** — the amount is over the
  balance. Correct it, or tick and explain.
- **The deposit is refused for a closed year or a locked month.** The voucher
  could not go into accounts, so nothing was recorded. Ask the accountant to
  open the month (Accounts → Year end) or date it in an open month.
- **A staff member is missing from the PF return.** Only staff with PF on the
  sheet appear; check *PF applies* on their salary structure.
