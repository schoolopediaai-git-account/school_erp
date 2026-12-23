---
module: M08
title: Concessions and waivers report — who was let off how much
roles: [super_admin, admin, principal, accountant]
abilities: [fees.dues]
requires: [concessions, collect-fees]
screens:
  - /reports/fees/concessions
keywords:
  - concession report
  - concessions and waivers
  - waive off report
  - waiver report
  - waived fees report
  - late fee waived report
  - fine waived report
  - counter concession report
  - discount report
  - relief given
  - who got concession
  - concession given by
  - chhoot ki report
  - chhoot report
  - maafi ki report
  - kis bachche ko concession mila
  - kisko kitni chhoot di
  - kitna fees maaf kiya
  - late fee maaf report
audience: principal, admin, accountant
---

# Concessions and waivers report

**Reports → Concessions and waivers** shows every rupee the school let
students off over a stretch of days: concessions and waived-off fees. It is
read-only — nothing can be changed from here. Anybody who can open
**Fee dues** can open it, the same as the **Fee collection** report.

It shows four kinds of relief:

- **Concession from list** — a concession from the school's own list
  (**Fees → Concessions**), given to a student and approved.
- **Concession at counter** — a concession typed for one student on
  **Collect fees**, as rupees or a percentage, with a reason.
- **Waive off — fee** — fee given up after it fell due: **Waive off** on
  Collect fees, a waiver on the student's ledger, a balance written off, or a
  library fine removed.
- **Waive off — late fee** — a late fee waived on one instalment
  (**Waive fine** on Collect fees). The fee itself stays owed.

Every amount is shown as what was given, so ₹500 waived shows as 500.

## See the report

1. Go to **Reports → Concessions and waivers**.
2. **From** and **To** — the days to look at. It opens on the first day of
   the session up to today (for a session already over, up to its last day).
   A concession from the list counts on the day it was put on the student's
   fees; a waiver on the day it was given.
3. **Class** and **Section** — one class, then one section of it. Pick the
   class first; the section waits for it.
4. **Type** — one of the four kinds above, or **All types**.
5. **Fee head** — only what was given against one fee head, such as
   *Tuition*.
6. **Given by** — only what one person gave. For a concession from the list
   this is the person who granted it to the student; for everything else, the
   person who typed it.
7. **Search** — part of a student's name or admission number.
8. **Show reversed too** — also list entries that were undone later. They are
   struck through, marked **Reversed**, and never added to any total.
9. **Clear filters** puts everything back to the session so far.

## What the figures mean

The tiles at the top count everything the filters let in, not just the page
on screen:

- **Total relief** — all four kinds together, with the number of students
  under it.
- **Concession from list**, **Concession at counter**, **Waive off — fee**,
  **Waive off — late fee** — each kind on its own.
- **Pending approval** — a line under the tiles when concessions from the
  list are still waiting for somebody to approve them. They have taken
  nothing off yet, so they are **not** in any total. **Open Concessions**
  takes you to approve them.

## Entries and By student

Two buttons at the top change the table:

- **Entries** — one line for each concession or waiver: **Date**,
  **Student** (with the admission number), **Class**, **Fee head** (with the
  instalment under it), **Type**, **Amount**, **Reason** and **Given by**.
  For a concession from the list, the reason is the concession's name and why
  the student has it, and **Approved by** shows under the giver.
- **By student** — one line for each student, with what each kind came to
  and a **Total**. The quickest way to answer "which child got how much".

Click a heading with arrows (**Date**, **Student**, **Type**, **Amount**,
**Total**) to sort by it; click again to turn the order round. The
**Total (all pages)** line under the table is the whole range. Click a
student's name to open their fee page.

On a phone each line becomes a card.

## Download

- **Excel** — every line the filters leave (not just this page), with a Total
  at the foot; a **By student** sheet; and a **Summary** sheet with each kind,
  the total, the number of students, the pending count and the filters used.
- **PDF** — the list as the filters leave it, on A4 turned sideways, with the
  school's name and address, the filters and the totals at the top. Good for
  printing or sending to the management. A PDF stops at 1,500 lines; for more,
  narrow the filters or use Excel.

The buttons show only when there is something to download.

## Good to know

- A concession or waiver that was undone (reversed) is left out — the report
  shows what still stands today.
- A late-fee waiver is told apart from a fee waiver by how the system records
  it, so the two are never mixed up.
- When the government pays less than an RTE student's fee, the difference is
  not a concession anybody gave, and it is not shown here (see **RTE claims**).
- It reads the session chosen at the top of the screen. To see last year,
  switch the session.
