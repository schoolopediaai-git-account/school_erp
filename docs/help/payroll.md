---
module: M16
title: Salary sheets — building the month's salary, approving it, paying it and reversing it
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.view, payroll.prepare, payroll.approve, payroll.pay]
requires: [payslips]
screens:
  - /payroll
  - /payroll/runs/{run}
keywords:
  - payroll
  - salary
  - salary sheet
  - monthly salary
  - generate salary
  - build salary
  - approve salary
  - pay salary
  - salary payment
  - reverse salary
  - wrong salary
  - tds
  - bonus
  - arrear
  - loss of pay
  - lop
  - salary voucher
  - salary in accounts
  - payroll:post-accounts
  - salary kaise banaye
  - mahine ki salary
  - salary approve kaise kare
  - salary pay kaise kare
  - galat salary
  - salary ulti karna
  - hold salary
  - salary hold
  - part payment
  - half salary
  - pay rest
  - held salary
  - salary payable
  - hourly staff
  - guest teacher
  - part-time staff
  - hours worked
  - salary rokna
  - aadhi salary
  - ghante ke hisaab se
audience: accounts
---

# Salary sheets

**Staff → Payroll → Salary sheets.** One sheet per month. It goes
**Draft → Approved → Paid**, and **Reversed** when it was wrong. Once approved
nothing on it can change; a mistake is put right by reversing it and building
the month again.

Before the first sheet, every staff member needs a salary structure
(**Payroll → Salary setup**), and the days to cut need the principal's
decision (**Payroll → Deduction approval**).

## Build a month

<!-- ability: payroll.prepare -->

1. Go to **Staff → Payroll → Salary sheets**.
2. Under **Prepare a month**, choose the **Month**.
3. Read the notes under it, if any:
   - **Awaiting approval** — days the principal has not yet decided. They are
     not cut, and the sheet cannot be approved until they are decided.
     **Decide them** opens Deduction approval (principal only).
   - **No salary set** — staff on the roll with no salary structure. They are
     left off the sheet. **Set their salary** opens Salary setup.
4. Press **Generate October 2026** (the month you chose). The sheet opens.

Who is on the sheet: everybody who joined by the month's last day and had not
left before its first day. Somebody who joined on the 16th is paid from the
16th; somebody who left on the 10th is paid to the 10th. A staff member who
left the month before is not on it at all.

How days are counted is the payroll setting **Days in a month**:

| Setting | Days in the month | Days of somebody who joined or left mid-month |
|---|---|---|
| Calendar days (default) | 28 to 31 | The calendar days they were on the roll |
| Fixed 30 | 30 | 30 less the calendar days they were not on the roll |
| Working days | The month less Sundays and staff holidays | The working days they were on the roll |

Only the days the principal chose to **cut** are cut. A staff member whose
salary structure has *Attendance deduction* off is never cut.

## Check the sheet

Each row shows **Paid days** (out of the month's days, and *On the roll* when
somebody joined or left mid-month), **Cut** (days cut, and any still
*awaiting*), **Gross**, **Deductions** and **Net pay**. The tiles on top add
the sheet up, with the school's own PF and ESI share.

**Details** opens a row: every earning and deduction, and *of ₹…* where an
amount was cut for days not paid.

## TDS, a bonus or an arrear

<!-- ability: payroll.prepare -->

On a draft only:

1. Press **Details & amounts** on the staff member's row.
2. Under **Typed on the sheet**, type the amount for **Income tax (TDS)**, a
   bonus, an arrear — any component the school set up as typed on the sheet.
3. Press **Save amounts**. The row and the totals are worked out again.

A typed amount is for this month only. Zero removes a component the salary
structure does not carry.

## Hours of staff paid by the hour

<!-- ability: payroll.prepare -->

A guest or part-time teacher whose salary is set **by the hour** shows the
hours under *Paid days*. On a draft:

1. Press **Details** on their row.
2. Under **Paid by the hour**, type the **Hours worked** this month (like 42.5).
3. Press **Save hours**. Basic is the hourly rate times the hours; the row
   and the totals are worked out again.

Their days are shown but never cut, and attendance decisions do not hold the
sheet up for them. Building the sheet again keeps the hours.

## Advance instalments

When a staff member has an advance being recovered (**Payroll → Staff
advances**), the sheet cuts its monthly instalment as **Advance recovery** —
never more than their net pay that month; the rest simply comes off later
months. It is not typed. The recovery counts against the advance when the
sheet is **approved**, and is undone if the sheet is reversed. An *Advance
changed* note means an advance was given, skipped or changed after the sheet
was built: build it again before approving.

## Build again

<!-- ability: payroll.prepare -->

When a salary or a deduction decision changes after the sheet was built, press
**Build again** at the top of the draft (or *Build … again* on Salary sheets).
Every row is worked out afresh; amounts typed on it are kept. An *Out of date*
note on the sheet names the staff whose decisions changed.

## Approve

<!-- ability: payroll.approve -->

1. Press **Approve**. The dialog says how many staff and the net pay.
2. Press **Approve** in the dialog.

Each staff member gets a payslip number (PS/2026-27/0001 …, one series for the
financial year). Approval is refused while a day is still awaiting the
principal, while the sheet is out of date, or when somebody's deductions are
more than their salary.

## Pay

<!-- ability: payroll.pay -->

1. On an approved sheet press **Pay salary**. The side panel opens.
2. Choose **Paid from** — the bank account or cash the salaries went out of.
3. Check **Date paid** (today unless changed; not before the month starts and
   not in the future).
4. Press **Record payment of ₹…**.

One payment voucher goes to accounts on that date: salary of teaching and
non-teaching staff and the school's PF and ESI as expense; the bank or cash
credited with the net pay; PF (staff and school), ESI, PT and TDS held as
payable until deposited. **Accounts voucher** on the sheet opens it.

If accounts refused the voucher (the month locked, the year closed) the sheet
is still paid and shows **Not in accounts yet**. Once the month is open, the
administrator runs `php artisan payroll:post-accounts` to post it.

## Hold a salary, or pay part of it

<!-- ability: payroll.pay -->

On a draft or approved sheet (before it is paid):

1. Press **Details** on the row.
2. Under **Hold or pay in part**, type the **Reason** (documents pending, half
   now and half next week).
3. To hold it all, leave **Paid now** empty. To pay part now, type that part —
   it must be less than the net pay.
4. Press **Hold salary**. The row shows *Held* or *Part · ₹… now*.

**Remove hold** takes it off again before payment. A hold survives building
the sheet again.

When the sheet is paid, the bank or cash pays only what goes now; the held
part stays in **Salary payable** in accounts.

### Pay what was held

1. On the paid sheet press **Pay rest** on the row (or **Pay the held ₹…** in
   its details).
2. Choose **Paid from** and the **Date paid** (not before the sheet was paid,
   not in the future).
3. Press **Record payment of ₹…**.

A payment voucher goes to accounts: Salary payable against the bank or cash.
The row then shows *Held · paid* with the date, and the payslip says what was
held and when it was paid. Reversing the sheet cancels this voucher as well.

## Payslips

**Payslips** at the top prints the whole month; **Payslip** on a row prints
one. See *Payslips*.

## Reverse a wrong sheet

<!-- ability: payroll.approve -->

1. On an approved or paid sheet press **Reverse**.
2. Type the **Reason** and press **Reverse sheet**.

A paid sheet's voucher is cancelled in accounts (its reversing entry is
posted). Reversing does not take back money already paid — that is settled
outside the sheet. The month can then be generated again from Salary sheets;
the new sheet starts from the salary structures, without the old typed
amounts.

## Who can do what

| Ability | What it allows |
|---|---|
| `payroll.view` | See the sheets and payslips |
| `payroll.prepare` | Build a sheet, type amounts and hours, build again |
| `payroll.approve` | Approve and reverse |
| `payroll.pay` | Record the payment, hold a salary, pay what was held |
