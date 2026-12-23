---
module: M16
title: Salary setup — salary components, slabs, templates, each staff member's salary, raises and payroll settings
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.structure]
requires: []
screens:
  - /payroll/setup
  - /payroll/setup?tab=advanced
  - /payroll/setup?tab=advanced&step=2
  - /payroll/setup?tab=settings
keywords:
  - salary setup
  - monthly salary
  - set salary
  - one salary figure
  - ctc
  - ctc break-up
  - salary structure
  - salary component
  - basic
  - da
  - dearness allowance
  - hra
  - house rent allowance
  - allowance
  - deduction
  - pf
  - esi
  - professional tax
  - pt slab
  - tds
  - salary template
  - pay scale
  - increment
  - raise salary
  - salary hike
  - gross salary
  - payroll settings
  - pf ceiling
  - esi limit
  - days in a month
  - salary kaise set kare
  - salary structure kaise banaye
  - basic kaise badle
  - sabki salary badhao
  - increment kaise lagaye
  - template se alag
  - pt slab kaise bhare
  - accounts ledger
  - hourly rate
  - guest teacher
  - part time staff
  - ghante ke hisaab se salary
  - salary ledger
  - ledger kaise chune
audience: accounts, principal
---

# Salary setup

**Staff → Payroll → Salary setup.** This is where each staff member's
monthly salary is set. The monthly salary sheet is worked out from what is set
here.

Most schools pay one figure a month and never break it up. For them, typing
that figure is all there is to do. Breaking a salary into Basic, HRA, PF and
so on (CTC break-up) is optional.

The page has three tabs:

- **Staff salaries** (opens first) — every working staff member with their
  monthly salary. Type it straight into the list.
- **Advanced: CTC break-up** — only if you break salaries into parts. Two
  steps: **Components** (what a salary is made of) and **Templates**
  (ready-made salary shapes).
- **Payroll settings** — how the days of a month are counted, and the PF and
  ESI rates.

A monthly salary can also be typed on the staff form: **Add staff** or **Edit
staff → Monthly salary**. It is the same salary — set it in either place.

**One rule runs through the whole page: a change never rewrites the past.**
A salary, a slab or a setting is saved *from a date*. Months before that date
keep what they were paid on, so an old payslip always prints the same.

Only people with **Set salaries** (`payroll.structure`) can open this page —
by default the admin, the principal and the accountant.

## Set a staff member's monthly salary

<!-- ability: payroll.structure -->

1. Open **Salary setup**. It opens on **Staff salaries**.
2. Find the person: type a name, employee code or mobile in **Search**, or
   choose **Show: No salary yet** to see who still needs one.
3. Type their salary for one month in the **Monthly salary** box on their row.
4. Press **Enter**, or **Save** on that row.

A message says the date it starts from. A first salary starts from the day
the person joined (not before this session started). A change starts from the
first month that is not yet on an approved salary sheet. Months before that
date keep the old salary.

There is no need to set up components first: the usual ones are added by
themselves. The whole amount is paid as Basic. PF is switched on for staff
with a UAN, ESI for staff with an ESI number.

If the figure is wrong (empty, 0, or not a number), the message shows under
that row's box and nothing is saved.

**Edit** on a row opens the full salary drawer. Use it to choose the start
date yourself, pay somebody by the hour, switch PF, ESI or professional tax on
or off, or break the salary into parts. A row marked **Break-up** has a salary
split into parts, so it has no box — change it with **Edit**.

## Start from the gross on staff records

<!-- ability: payroll.structure -->

If staff records already carry a **Gross salary** but have no salary here,
a note at the top of **Staff salaries** says how many.

1. Press **Start from staff gross salary**.

Each of them gets that gross as their monthly salary (all of it as Basic),
from the day they joined or the start of the session, whichever is later. PF
is switched on for those with a UAN, ESI for those with an ESI number.
Pressing it again changes nobody who already has a salary.

## Advanced, step 1: the components

<!-- ability: payroll.structure -->

A component is one line of the payslip — an earning (Basic, DA, HRA) or a
deduction (PF, PT, TDS, a bus fee cut).

1. If the list is empty, press **Add the usual components**: Basic, DA, HRA,
   Conveyance, Special allowance, PF, ESI, Professional tax, TDS and Advance
   recovery.
2. To add your own, press **Add a component** and fill in the drawer:
   - **Name** and **Short name on the payslip**.
   - **Kind**: Earning or Deduction.
   - **Worked out as**: *Fixed rupees*, *Percent of other components* (tick
     what it is a percent of, e.g. Basic), *Percent of gross*, *Slab (by
     gross)* or *Typed each month* (like TDS or a bonus).
   - **Default percent** for a percent component, and an **Upper limit a
     month** if it has one.
   - For an earning: **Cut for days not paid**, **Counts for PF**,
     **Counts for ESI**, **Taxable income**.
   - **Accounts ledger** (optional): see *Ledger* below.
3. Press **Add component**.

**Edit** on a row opens the same drawer to rename or change it. The **↑ ↓**
buttons set the order the payslip shows.

- **Switch off** stops a component on new salaries; old payslips still show it.
- **Remove** deletes a component nothing has used yet. One that a template, a
  salary or a payslip has used is switched off instead.
- Once a template or salary uses a component, its **Kind** and **Worked out
  as** cannot change — the figures saved on it would start meaning something
  else. Switch it off and add a new one.
- PF, ESI and PT are worked out by the system (from **Payroll settings** and the
  PT slab). Their names can change; how they are worked out cannot.

### Ledger: where a component goes in Accounts

When a month's salary is paid, the payment goes into Accounts by itself. The
drawer's **Accounts ledger** picks the ledger each component goes to. The list
is grouped by account group.

- **Empty (Default)** is right for most. An earning goes to *Salary - teaching
  staff* or *Salary - non-teaching staff*, depending on who is paid. A
  deduction goes to *Salary payable*.
- An **earning** can go to any **expense** ledger, for example a separate
  *Hostel warden allowance* ledger.
- A **deduction** can go to a **liability** ledger, for money held for
  somebody else (a staff society or an insurer). It can also go to an
  **income** ledger, for money the school keeps (a uniform or bus recovery).
- **PF, ESI, Professional tax, TDS and Advance recovery** always go to their
  own payable ledger, so they have no picker.
- Only ledgers that are switched on can be chosen. If a component's ledger is
  switched off later, the list shows **Ledger switched off**. Pick another, or
  leave it empty, before the next salary is paid.
- The **Accounts ledger** column of the component list shows each one's choice.

A change applies to salaries paid from then on. Months already paid stay as
they were posted.

### Fill in the PT slab

Professional tax starts with an empty slab, so it cuts ₹0 until filled in.

1. **Edit** on *Professional tax*.
2. Under **Slab**, choose **Applies from**, then fill each band: **Gross from**,
   **Gross up to** (leave the last one empty for "and above") and **Cuts**.
   **Add a band** adds a row.
3. Press **Save slab**.

Bands must not overlap. A slab cannot be saved from a date that an approved
salary sheet already covers — save it from a later date.

## Advanced, step 2: templates

<!-- ability: payroll.structure -->

A template is a ready-made salary shape — "TGT Teacher", "Peon". It saves
typing the same allowances for every teacher.

1. Open **Advanced: CTC break-up**, go to step 2 and press **Add a template**.
2. Give it a **Template name**, tick the components this post is paid, and type
   the usual figure: rupees for a fixed amount, a percent for a percent (leave
   it empty to use the component's default).
3. Press **Add template**.

Basic in a template is only the starting figure for a new staff member — each
person keeps their own Basic. PF, ESI and PT are switched on per person, not
in the template.

### Change a template that staff are on

1. **Edit** the template and change its figures.
2. Under **Change the staff on it too**, choose **Applies from** and press
   **Show who changes**.
3. The list shows each person whose salary changes: gross now, gross after,
   the difference and take-home after, with the total difference a month.
   People with a salary change after that date are **left out** — change
   theirs on its own.
4. Press **Save and change N salaries** and confirm.

Each person keeps their own Basic, their own gross and any figure marked
**Own figure**. **Save for new staff only** saves the template and changes
nobody's salary.

## Break one person's salary into parts

<!-- ability: payroll.structure -->

On **Staff salaries**, the list shows each person's **Monthly salary** and
its **From date**. **Break-up** marks a salary split into parts (and its
template, if any).

1. Press **Edit** on a row.
2. Choose **Applies from** — months from this date are paid on it.
3. Optionally pick a **Template**: its components fill in, keeping the
   person's Basic. Without a template, tick the parts and type them yourself.
4. Change any figure. A figure that differs from the template is marked
   **Own figure** and stays when the template changes later.
5. To work from a gross instead, type **Gross a month** and press **Split into
   the template** — Basic is worked out so the earnings add up to the gross.
6. Tick **PF**, **ESI**, **Professional tax**, and **Cut for days not paid**
   (switch it off for somebody, like the principal, whose salary never follows
   attendance).
7. Check **A full month on this salary** (gross, deductions, take-home) and
   press **Save salary**.

Saving from a new date adds a new salary; the old one stays for the months
before. Saving again on the **same** date replaces that salary — unless an
approved salary sheet has already used it; then save the change from a later
date. **Salary history** at the bottom of the drawer lists every version.

### Paid by the hour

For guest and part-time staff paid for the hours they teach:

1. In the drawer, under **How they are paid**, choose **Pay basis: By the
   hour**. Basic is ticked for you — the hours are paid as Basic, so it must
   stay ticked; its figure does not matter.
2. Type the **Hourly rate** and press **Save salary**.

Each month the hours are typed on the salary sheet, and Basic is the rate times
the hours. Other components, PF, ESI and PT work as for anyone. No day is ever
cut, and no attendance deductions are proposed for this person. The list shows
**₹250 / hour** instead of Basic → Gross, and a **Raise salaries** of Basic
leaves them out: change the hourly rate in their own drawer instead. To go back
to a monthly salary, choose **By the month** from a new date.

## Raise salaries for everybody

<!-- ability: payroll.structure -->

1. On **Staff salaries** press **Raise salaries**.
2. Choose what to **Raise** (an earning paid in fixed rupees, usually Basic),
   **By** *Percent* or *Rupees*, how much, **Applies from**, and optionally
   **Only staff on** one template.
3. Press **Show who changes**, check the list and the total, then press
   **Apply to N staff** and confirm.

A raise by percent is rounded to the whole rupee. DA, HRA and anything that is
a percent of Basic follow by themselves.

## Payroll settings

<!-- ability: payroll.structure -->

1. Open the **Payroll settings** tab.
2. Choose **Applies from**, then set:
   - **Days in a month**: calendar days, always 30, or working days only.
   - **Cut salary for absent, half-day and leave-without-pay days** — only days
     the principal approves are ever cut.
   - **Lates for half a day** — e.g. 3; empty means lates never cut.
   - **PF** staff and school share, and the **PF wage ceiling** (empty = no
     ceiling).
   - **ESI** staff and school share, and the gross up to which ESI applies.
3. Press **Save settings**. **Saved settings** lists every date they changed.

The starting values (calendar days, PF 12% + 12% on wages up to ₹15,000, ESI
0.75% + 3.25% up to ₹21,000 gross) are defaults, not advice — confirm them with
your accountant or CA before the first salary sheet.

## Good to know

- Every change on this page is written to the **Activity log** with what it was
  and what it became.
- A salary sheet already approved never changes because of anything done here.
  A raise saved from a date an approved sheet already covers does not reopen
  that sheet; settle the difference on a later sheet.
