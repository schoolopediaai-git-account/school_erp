---
module: M16
title: Payroll reports — salary register, each person's year, the bank transfer list and the NEFT file
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.view, payroll.pay]
requires: [payroll]
screens:
  - /payroll/reports
  - /payroll/reports/{report}/export
  - /payroll/runs/{run}/bank-file
keywords:
  - payroll reports
  - salary register
  - salary report
  - monthly salary report
  - annual salary
  - yearly salary
  - staff salary statement
  - form 16
  - salary certificate
  - bank transfer list
  - bank file
  - neft
  - neft file
  - bulk upload
  - bulk salary transfer
  - salary to bank
  - ifsc missing
  - account number missing
  - salary excel
  - this month's salary
  - dashboard salary
  - salary register kaise nikale
  - bank file kaise banaye
  - neft file kaise banaye
  - saal bhar ki salary
audience: accounts
---

# Payroll reports

**Staff → Payroll → Payroll reports.** Three reports, each on its own tab, each
with **Download Excel**:

| Tab | What it shows | Chosen by |
|---|---|---|
| **Salary register** | A month's sheet: a row per staff member, a column per salary component, gross, deductions and net pay, with the totals | Month |
| **Staff-wise annual** | Each person's salary month by month for a financial year (April to March): gross earned, each deduction, net pay, and the year's totals | Financial year, and Staff (or Everyone) |
| **Bank transfer list** | Who is paid through the bank for a month: name, bank, account number, IFSC and amount | Month |

Reports read **approved and paid** salary sheets only. A draft can still
change and a reversed sheet never happened, so neither appears. The figures
are the ones on the sheet when it was approved — a name, salary or bank
account changed afterwards does not change an old report.

If no sheet has been approved yet the page says so: build a month on
**Salary sheets** and have it approved first.

## Salary register

1. Open the **Salary register** tab and choose the **Month**.
2. The page shows the month's status (Approved or Paid), the staff count,
   gross, deductions and net pay, then the register 25 rows a page. The
   **Total** row is at the end of the last page.
3. **Download Excel** gives the whole register in one sheet, with the days,
   every component, and the employer's PF and ESI. Amounts are numbers, so a
   column can be totalled in Excel.

On a phone each staff member is a card.

## Staff-wise annual (for Form 16)

1. Open **Staff-wise annual** and choose the **Financial year** (2026-27 is
   April 2026 to March 2027).
2. With **Everyone**, each person is one row with the year's totals. Press
   **Month by month** on a row, or choose them under **Staff**, to see their
   months.
3. **Download Excel** gives every person's months with a total row under
   each — the figures a Form 16 or a salary certificate is filled from.

Staff who have left are still in the **Staff** list, so their year can be
printed after they go.

## Bank transfer list and the NEFT file

<!-- ability: payroll.pay -->

1. Open **Bank transfer list** and choose the **Month**.
2. Check the list. A salary on hold is left out; if part of it is paid now,
   only that part is in the list, marked **Part, rest on hold**. Somebody with
   nothing to pay is left out.
3. If anybody has no account number, no IFSC or an IFSC that is not valid,
   a red **Bank details missing** note names them. Add the details on their
   staff record and open the tab again. (A wrong detail that was already on
   the record when the sheet was approved stays on the sheet — reverse the
   sheet and build the month again.)
4. Once every row is complete, **NEFT file (Excel)** and **NEFT file (CSV)**
   appear. Each row has the beneficiary name, account number, IFSC, amount and
   the narration **Salary Oct 2026**.
5. Upload the file in the bank's corporate net banking (bulk / salary upload).

The NEFT file is a **general layout**. Most banks accept these columns, but
each bank has its own bulk template — if yours asks for a different order or
extra columns (such as the school's debit account), copy these columns into
the bank's sheet.

**Who sees what:** anybody with **Payroll** sees the reports. Account numbers
are shown only in part (XXXX7890) unless the person may **Pay salaries**,
and only they get the NEFT file.

## This month's salary on the dashboard

The dashboard card **This month's salary** shows the latest month that has a
sheet — Draft, Approved or Paid, in words — its net pay and how many staff are
on it, with a link to the sheet. It shows for anybody with Payroll, and can be
switched off per role on **Settings → Permissions** under **Dashboard ·
salaries**.

## When something looks wrong

- **The month is not in the list.** Its sheet is still a draft, or was
  reversed. Open **Salary sheets** and approve it.
- **The NEFT buttons are missing.** Either you may not pay salaries, or the
  red note names someone with missing bank details.
- **A person's year has a month missing.** That month's sheet was not
  approved, or they were not on it (joined later, left earlier, or had no
  salary set).
