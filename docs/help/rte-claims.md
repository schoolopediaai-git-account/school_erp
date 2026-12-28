---
module: M10
title: RTE claims — what the government owes for RTE students
roles: [super_admin, admin, principal, accountant]
abilities: [fees.rte]
requires: [fee-setup]
screens:
  - /fees/rte-claims
keywords:
  - rte
  - rte claim
  - rte claims
  - rte reimbursement
  - government claim
  - rte receivable
  - rte students
  - 25 percent quota
  - rte fees
  - rte shortfall
  - government rate per child
  - export rte claim
  - rte ka paisa
  - sarkar se kitna lena hai
  - rte claim kaise banaye
  - rte bachchon ki list
  - rte received
  - rte still due
  - rte money received
  - adjust to students
  - rte adjusted part pending
  - mark rte claim submitted
  - rte portal reference
  - rte receipt not linked
  - sarkar ne kitna diya
  - rte paisa bachchon mein baantna
audience: accounts, principal
---

# RTE claims

For a student admitted under RTE the government pays the instalments ticked for
that student on Collect fees, often a year or more later. **Student fees → RTE
claims** shows, for one academic session, every RTE student, how many
instalments are on RTE, their covered fees, the claim on the government and
what the school gives up above the government's rate. The claim builds itself
from the ticks — nothing is typed here.

Marking an instalment as RTE puts **nothing** in Accounts — a claim is not
income yet. When the government actually pays, the accountant enters the money
in **Accounts → Vouchers → Receipt**: Bank (or Cash) on one line, **RTE fee
income** on the other, and on the RTE fee income line picks **RTE claim for
session** — the session the money is for. Only then does it show as income,
and only then does this page count it as **Received**. Nothing is typed twice:
this page reads the receipts from Accounts.

## See the claim

1. Go to **Student fees → RTE claims**. It opens on the current session.
2. Read the figures on top: **RTE students** (with the claim status),
   **Claim on the government**, **Shortfall (school)** and the **Government rate
   per child**. Below them: **Received** (what the government has paid for this
   session), **Still due** (the claim less what is received, never below zero),
   **Students adjusted: X of Y** and **Pending** (students with nothing received
   yet). These four are always the whole session, whatever the filters.
3. The list shows each **Student** (admission number under the name), **Class**,
   **Section**, **Instalments** (how many are on RTE), **Covered fee**,
   **Claim**, **Shortfall** and **Received** (the money adjusted to that student)
   with a tag: **Adjusted** (the whole claim received), **Part** or **Pending**.
   The last line is the **Total (all pages)**.
4. Click a student's name, or their **Instalments** count, to open their
   claim in a side panel: each instalment on RTE with its due date, fee amount,
   claim, shortfall, and when and by whom it was marked. Below, **With the parent** lists the
   instalments the parent still pays, with what is paid and due. Totals are at
   the foot. At the top, **Received from the government** says how much is
   adjusted to the student. **Open in Collect fees** takes you to the student at
   the counter.
   <!-- step-ability: fees.collect -->
5. Press **Export to Excel** (top right) for every row the filters match — all
   pages — to send with the claim. Each row also carries the RTE flag, the
   instalment count, the government rate, **Received**, the
   **Adjusted / Part / Pending** tag and the status.
6. **All sessions**, under the figures, has one line for every session with a
   claim or money received: Claim, Received, Still due and Status. It tells you
   how much the government owes in total, and since which year.

## See the money received

1. Under the figures, the **Claim status** card shows the status and how much
   received money is not yet adjusted to students.
2. Press **Receipts**. A side panel lists the receipts behind **Received**:
   voucher number, date, amount and narration. If you may see Accounts, the
   voucher number opens the voucher to print.
3. If some RTE receipts were entered without a session, the page says
   "₹X of RTE receipts are not linked to a session". They are listed in the
   panel under **Not linked to a session**. Open each in **Accounts → Day
   Book**, press **Alter**, and pick the session under **RTE claim for
   session**.

## Mark the claim submitted

1. Press **Mark submitted** on the **Claim status** card.
   <!-- step-ability: fees.rte:edit -->
2. Fill **Date sent** (the day the claim went to the government; it cannot be
   in the future) and, if the portal gave one, the **Portal reference** (up to
   60 letters).
   <!-- step-ability: fees.rte:edit -->
3. Press **Save**. The status reads "Submitted on 12 Nov 2026 · ref …". Press
   **Mark submitted** again to change the date or the reference.
   <!-- step-ability: fees.rte:edit -->
4. When the whole claim is received (**Still due** is zero), the status shows
   **Received** by itself.

## Adjust to students

The government pays a session as one sum. To see which students it paid for,
share that money among the students.

1. Press **Adjust to students**. The panel shows the money received and not
   yet adjusted, and every student whose claim is still pending, in class →
   section → roll number order.
   <!-- step-ability: fees.rte:edit -->
2. Students are ticked for you from the top until the money runs out. Untick
   and tick others to match the government's letter or sanction list. The line
   "₹A of ₹B will be adjusted" changes as you tick. **Tick as suggested** puts
   the system's ticks back; **Unselect all** clears them.
   <!-- step-ability: fees.rte:edit -->
3. Press **Save**. The money goes to the ticked students in list order, each up
   to their pending claim, until it runs out — the last one may be part
   adjusted. Nothing changes in Accounts.
   <!-- step-ability: fees.rte:edit -->
4. To take one student's adjustment back, open the student (click the name)
   and press **Undo**, then **Undo** again in the box that asks. The money goes
   back to "not yet adjusted".
   <!-- step-ability: fees.rte:edit -->

## Narrow the list

- **Session** — the academic session whose claim to show.
- **Class** — one class (*All classes* for all).
- **Section** — one section of that class. It opens only after a class is
  chosen (*Pick a class first*).
- **Received** — only students who are **Adjusted**, **Part** or
  **Pending**.
- **Clear filters** — appears once a class or a Received option is chosen;
  resets them.
- **Rows a page** — 25, 50 or 100 students on each page.

The filters are kept in the page address, so a filtered claim can be
bookmarked.

## Things that go wrong

- **"No RTE students here"** — nobody on the session's roll is marked RTE.
  Mark the student RTE on their admission record (Students → Edit).
- **An RTE student shows a claim of 0** — no instalment is on RTE for them.
  Open them on Collect fees and press **Govt pays (RTE)** on the instalments
  the government pays.
- **A student's claim is lower than expected** — some instalments are not
  on RTE (new bills are not marked by themselves), or the parent had already
  paid on them.
- **A student says "No longer RTE"** — they were taken off RTE but something
  is still on the claim. Open them on Collect fees and press **Move back to the
  parent**.
- **The RTE fee is not in income** — that is correct. It reaches the books
  only when the accountant enters the government's payment in Accounts.
- **Received stays 0 after the government paid** — the receipt is not in
  Accounts yet, or it was entered on another ledger, or without **RTE claim for
  session**. Check **Receipts** for the "not linked to a session" note.
- **"₹X more is adjusted than received. Undo some adjustments."** — a receipt
  was cancelled or changed in Accounts after the money was adjusted. Open
  students and press **Undo** until the note goes; until then no more money
  can be adjusted.
- **No Mark submitted, Adjust to students or Undo button** — these need the
  *Edit* action of *RTE claims* on **Settings → Permissions**.
- **The shortfall is larger than expected** — the government rate per child
  (set on **System → School details**, card **RTE**) caps each child's claim;
  the rest is the school's.
- **The status stays Draft** — nobody has pressed **Mark submitted** yet.
  Closing a claim the government will not pay in full comes later.
- **The menu item is missing** — the page needs the *RTE claims* permission,
  given on **Settings → Permissions**.
