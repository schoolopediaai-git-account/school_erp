---
module: M08
title: TC fee adjustments report — dues closed when a student took a TC
roles: [super_admin, admin, principal, accountant]
abilities: [fees.dues]
requires: [collect-fees]
screens:
  - /reports/fees/tc-adjustments
keywords:
  - tc fee adjustment
  - tc fee adjustments report
  - tc taken report
  - fees closed on tc
  - dues closed on tc
  - tc without paying
  - left without paying fees
  - fees after tc
  - adjusted on tc
audience: principal, admin, accountant
---

# TC fee adjustments report

**Reports → TC fee adjustments** lists every student whose dues were closed
because they took a TC without paying. These are the dues ticked on
**Collect fees** and closed with **TC taken**. It is read-only — nothing can
be changed from here. Anybody who can open **Fee dues** can open it.

## See the report

1. Go to **Reports → TC fee adjustments**.
2. **From** and **To** — the days to look at, by the day the dues were
   closed. It opens on the first day of the session up to today.
3. **Class** and **Section** — one class, then one section of it. Pick the
   class first; the section waits for it.
4. **Search** — part of a student's name or admission number.
5. **Show undone** — also list the ones that were undone later on Collect
   fees. They are greyed out, show the day and the reason they were undone,
   and are never added to any total.
6. **Clear filters** puts everything back to the session so far.

## What each column means

- **Fees assigned** — all the fees given to the student for the session.
- **Concession & waived** — what the student was let off before the TC.
- **Paid** — what the student paid before the TC.
- **Adjusted on TC** — the fee closed when the TC was taken.
- **Late fee closed** — the late fee closed with it.
- **Fees after TC** — fees assigned less the fee adjusted on TC.
- **Done by** — who pressed **TC taken**.
- **TC no.** — the number of the issued transfer certificate. **On paper**
  means no TC was issued in the system when the dues were closed.

The tiles at the top and the **Total (all pages)** line count everything the
filters let in, not just the page on screen.

## Download

- **Excel** — every line the filters leave, with a Total at the foot, and a
  **Summary** sheet with the totals and the filters used.
- **PDF** — the list on A4 turned sideways, with the school's name and
  address at the top. A PDF stops at 1,500 lines; for more, use Excel.

## Good to know

- Nothing is posted to Accounts when dues are closed on TC — no money moved.
- To bring the dues back, use **Undo** on the student's Collect fees screen.
- It reads the session chosen at the top of the screen.
