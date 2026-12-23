---
module: M16
title: Payslips — printing one staff member's payslip, or the whole month's
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.view]
requires: []
screens:
  - /payroll/runs/{run}
  - /payroll/payslips/{line}
  - /payroll/runs/{run}/payslips
keywords:
  - payslip
  - pay slip
  - salary slip
  - print payslip
  - payslip pdf
  - all payslips
  - payslip number
  - net pay in words
  - draft payslip
  - reversed payslip
  - salary slip kaise nikale
  - payslip print kaise kare
  - sabki payslip ek saath
  - salary slip print
  - payslip in app
  - app mein payslip
audience: accounts
---

# Payslips

**Staff → Payroll → Salary sheets.** Every month's sheet prints a payslip for
each member of staff on it — one at a time, or the whole month in one PDF
with one payslip to a page.

Printing payslips needs **payroll.view** (Admin, Principal and Accountant by
default). Salary is private: nobody else can open a payslip, and a payslip of
another school is never shown.

**Staff see their own payslips in the mobile app**, under *My payslips*, with
the same figures and PDF. They see only their own, once the month's sheet is
approved. Draft and reversed sheets are not shown there.

## Print one payslip

<!-- ability: payroll.view -->

1. Go to **Staff → Payroll → Salary sheets** and open the month.
2. On the staff member's row, choose **Payslip**.
3. The payslip opens as a PDF in a new tab to print, save or send.

## Print the whole month

<!-- ability: payroll.view -->

1. Open the month's sheet.
2. Choose **Payslips** at the top of the sheet.
3. One PDF opens with every staff member's payslip, one to a page, in order of
   name.

## What a payslip shows

- The school's letterhead, the month, and the **payslip number**
  (for example *PS/2026-27/0001*).
- Name, employee code, designation, department, PF UAN, ESI number and bank.
  Only the **last four digits** of the bank account are printed
  (*XXXXXXXXXX8901*).
- **Days in month**, **Eligible days** (the month from the joining date or up
  to the leaving date), **Loss of pay days** (the cuts the principal approved)
  and **Payable days**.
- **Earnings**: each part of the salary with its **Full month** amount and the
  amount **Earned** after loss of pay.
- **Deductions**: PF, ESI, professional tax, TDS and the rest.
- **Gross**, **Total deductions** and **Net pay**, with the net pay **in
  words** (Indian numbering — lakh, crore).
- The employer's PF and ESI share, as a note: the school pays these over and
  above the salary; they are not deducted from it.

## Draft, approved and reversed sheets

- An **approved** or **paid** sheet prints numbered payslips. The number is
  given when the sheet is approved and never changes.
- A **draft** sheet can be printed to check it before approval, but the
  payslip has **no number** and says **DRAFT – not final** across the page.
  Do not hand a draft payslip to staff.
- A **reversed** sheet keeps its numbers and prints **REVERSED** across the
  page, so an old copy cannot pass for a current one.

## A payslip never changes

A payslip is printed from what the sheet stored when it was made, not from
today's salary setup. A raise, a renamed salary part or a new template later
on does not change an earlier month's payslip — a reprint a year later reads
exactly like the one handed over that month.

If a month's figures were wrong, the sheet is **reversed** and made again;
the payslips of the new sheet carry new numbers.

The staff member's department, PF UAN, ESI number and bank are read from
their staff record at the time of printing, so correct them on the staff
record if they are wrong.
