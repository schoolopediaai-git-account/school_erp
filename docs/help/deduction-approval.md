---
module: M16
title: Deduction approval — which absent and leave days are cut from a salary
roles: [super_admin, admin, principal]
abilities: [payroll.approve_deductions]
requires: [attendance, leave]
screens:
  - /payroll/deductions
keywords:
  - deduction
  - salary deduction
  - salary cut
  - loss of pay
  - lop
  - absent salary
  - half day salary
  - leave without pay
  - lwp
  - late marks
  - waive
  - forgive
  - convert to leave
  - approve deductions
audience: principal
---

# Deduction approval

**Staff → Payroll → Deduction approval.** Nothing is cut from a salary because
of attendance or leave until the principal approves it here. The salary sheet
only cuts the days marked **Cut**; a day still **Waiting** shows on the sheet
as awaiting, and the sheet cannot be approved while one is left.

## What is proposed

For each staff member enrolled that month (from the joining date, up to the
relieving date):

| On the register or in the leave book | Proposed cut |
|---|---|
| **Absent**, with no approved leave | 1 day |
| **Leave** on the register, with no approved leave behind it | 1 day |
| **Half day**, with no approved leave | ½ day |
| Approved leave of an **unpaid** kind (leave without pay) | 1 day, or ½ for a half day |
| Approved **paid** leave beyond the year's balance | The part beyond it |
| Every 3 **lates** (only when the payroll setting *Lates per half day* is filled in) | ½ day, on the 3rd late |

Present, Late (unless the setting above is on), On duty and paid leave within
the balance are never cut. **Sundays and staff holidays are never cut.** A
holiday for students only (a PTM day) is a working day for staff.

Nothing is proposed when the payroll setting *Attendance deduction* is off, or
for a staff member whose salary structure has it off. A day nobody marked is
not proposed — it is a missing register page, not an absence.

## Decide the month

<!-- ability: payroll.approve_deductions -->

1. Choose the month with the arrows (‹ September 2026 ›).
2. Press **Refresh proposals**. The register and the leave book are read again;
   new days appear as **Waiting**.
3. For each day choose one:
   - **✔ Cut** — the day is cut from the salary.
   - **✘ Forgive** — write why (for example *unwell, application given later*).
     The reason is required and stays on the record.
   - **⇄ Make it leave** — pick a paid kind of leave (each shows what is left).
     An approved leave is written for that day, the balance goes down and the
     register says leave. Only for an absent day or a half day.
4. Or press **Approve all** to cut every waiting day at once. The dialog says
   how many days and roughly how much. With a person chosen under **Person**,
   only that person's days are approved.

**Est. amount** is a guide: the day's share of the earned gross by the payroll
setting *Days in a month*. The salary sheet works out the real amount. *No
salary set* means the person has no salary structure yet.

Every decision records who made it, when and why, and goes to the activity log.

## When the register changes later

Press **Refresh proposals** again after attendance or leave changes. A day
whose register is unchanged keeps its decision. A day that changed (absent
corrected to present, a leave cancelled) has its old row set aside — it stays on
the record — and, if it is still a cut, comes back as **Waiting**. Build the
salary sheet again afterwards.

A day made leave keeps that decision while the leave stands. To undo it,
cancel the leave on the **Staff Leave** screen and refresh: the day comes back for a
decision.

## Once the salary is approved

When the month's salary sheet is approved or paid, its decisions are frozen —
they are what the salary was paid on. The screen says so and the buttons go.
To change one, the sheet has to be reversed first.

## When something is refused

| Message | Why | What to do |
|---|---|---|
| "Say why the day is forgiven" | Forgive needs a reason | Type the reason |
| "… has no Casual leave left" | Not enough balance to make the day leave | Choose another kind, or cut or forgive |
| "… is unpaid" | Leave without pay would still cut the salary | Choose a paid kind |
| "Only an absent day or a half day can be made leave" | The day is already leave (LWP, over balance) | Change that leave on the Leave screen |
| "The register for this day changed after it was proposed" | Attendance changed | Press Refresh proposals and decide the new row |
| "The salary for … is already approved" | The month is frozen | Reverse the salary sheet first |
