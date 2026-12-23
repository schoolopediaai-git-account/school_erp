---
module: M16
title: Staff advances — giving a salary advance or loan and recovering it from salary
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.view, payroll.pay, payroll.prepare]
requires: [payroll]
screens:
  - /payroll/advances
keywords:
  - advance
  - salary advance
  - staff advance
  - loan
  - staff loan
  - instalment
  - emi
  - advance recovery
  - skip instalment
  - outstanding advance
  - advance report
  - repay advance
  - advance kaise de
  - kisht
  - advance wapas
  - baaki advance
audience: accounts
---

# Staff advances

**Staff → Payroll → Staff advances.** A salary advance or a loan to a staff
member, and the monthly instalment the salary sheet cuts until it is paid
back.

## Give an advance

<!-- ability: payroll.pay -->

1. Press **Give an advance**. The side panel opens.
2. Choose the **Staff member**, the **Date given**, the **Amount** (whole
   rupees) and **Paid from** — the cash or bank account the money went out of.
3. Under **Recovery**, type the **Monthly instalment**, or leave it empty and
   type the **Number of instalments** (the instalment is then rounded up to
   the rupee, so the last one is smaller).
4. Choose the month **Recovery starts**. It cannot be before the month the
   advance is given, nor a month whose salary sheet is already approved.
5. Press **Give advance**.

A payment voucher goes to accounts on that date: **Staff advances** (what the
staff member owes the school) against the cash or bank. If accounts refuse it
(the month is locked, the year closed), nothing is recorded and the message
says why.

## How it is recovered

Every month's salary sheet cuts the instalment as **Advance recovery** — no
more than what is left, and never more than the staff member's net pay that
month. A short month does not double up the next one; the schedule just runs
longer. The cut counts against the advance when the sheet is **approved**;
reversing the sheet gives it back. When nothing is left the advance shows
**Recovered**.

Two advances to the same person are cut together, the older one first.

## The schedule

Press **Schedule** on a row. The side panel shows the balance, the instalment,
and month by month what was cut, what was repaid, and what is planned.

<!-- ability: payroll.prepare -->

- **Skip a month** — choose the month and press **Skip** (a festival month, a
  hardship). **Cut it after all** takes the skip back.
- **Change instalment** — type the new monthly instalment.

Both count from the next sheet built. A month whose sheet is already approved
cannot change. If the month's sheet is a draft, build it again — the sheet
says *Advance changed* until you do.

## Repaid in cash

<!-- ability: payroll.pay -->

When the staff member pays back the rest themselves:

1. Open the **Schedule**.
2. Under **Repaid in cash**, choose **Received into** and the **Date
   received**.
3. Press **Close with ₹… repaid**, then **Record repayment**.

A receipt voucher goes to accounts (cash or bank against Staff advances) and
the advance is closed.

## Cancel a mistaken advance

<!-- ability: payroll.pay -->

Only while nothing of it has been recovered: open the **Schedule**, press
**Cancel advance**, give the reason and confirm. Its voucher is reversed in
accounts. Once an instalment has been cut, close it with a repayment instead.

## Outstanding advances report

The **Outstanding advances** section lists what each person still owes, with
the total — the balance of the Staff advances account. **Download Excel** gives
the same list as a spreadsheet. The payslip also prints the advance still to be
recovered after that month.

## Who can do what

| Ability | What it allows |
|---|---|
| `payroll.view` | See advances, schedules and the report |
| `payroll.pay` | Give, repay in cash, cancel |
| `payroll.prepare` | Skip a month, change the instalment |
