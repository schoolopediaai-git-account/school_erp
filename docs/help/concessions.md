---
module: M08
title: Concessions — rules, granting them to students, approving and revoking
roles: [super_admin, admin, principal, accountant]
abilities: [fees.concession]
requires: [fee-setup]
screens:
  - /fees/concessions
  - /fees/concessions?tab=rules
keywords:
  - concession
  - fee concession
  - discount
  - fee discount
  - sibling concession
  - staff ward
  - ews
  - rte
  - merit
  - sports quota
  - single girl child
  - financial hardship
  - principal discretion
  - grant concession
  - approve concession
  - revoke concession
  - concession register
  - concession report
  - given up
  - fees mein chhoot
  - concession kaise de
  - discount kaise de
  - fees maaf
  - bhai behen concession
  - concession approve kaise kare
  - kitna concession diya
audience: accounts, principal
---

# Concessions

**Student fees → Concessions.** What the school gives up, to whom, and on whose
approval. A concession is always a flat rupee amount for the year — never a
percentage — and it is spread across the instalments the same way the fee is.

The page has two tabs, at the top right:

- **Rules** — the kinds of concession the school gives (set up once a year).
- **Register** — who has which concession, what is waiting for approval, and
  the total the school gives up this session.

A concession only reduces a fee the student has been assigned on **Student fees →
Fee setup**. Nothing here is typed onto a bill: granting records the decision,
and the fee figures follow.

## Set up a concession rule

<!-- ability: fees.concession:add -->

1. Go to **Student fees → Concessions** and press **Rules** at the top right.
2. Press **New concession**.
3. Fill in **Name** (for example *Sibling concession*) and **Short code** (up
   to 20 characters).
4. Fill in **Amount for the year** in rupees. Optionally set a **Cap** — a
   ceiling per student per year.
5. Choose the **Reason**: Sibling, Staff ward, EWS / RTE, Merit, Sports, Single
   girl child, Financial hardship, or Principal's discretion.
6. Leave **Needs approval before it reduces anybody's bill** ticked if somebody
   must approve each grant; untick it for a concession that applies at once.
7. Under **Comes off which heads**, tick the fee heads it reduces. Tick none
   and it comes off everything, which is what most schools mean.
8. Press **Save**. **Never mind** closes the form without saving.

The rules list shows each rule's **Reason**, **Heads** (*Everything* when none
were ticked), **A year** and **Approval** (*Required* or *Not needed*).

To change a rule, press **Edit** on its row, change it and press **Save**. <!-- step-ability: fees.concession:edit -->

To stop using a rule, press **Retire**. Students who already have it keep it
until it is revoked; it is no longer offered for new grants. <!-- step-ability: fees.concession:delete -->

## Give a student a concession

<!-- ability: fees.concession:add -->

1. Go to **Student fees → Concessions** (it opens on **Register**).
2. Press **Grant a concession**.
3. In **Student**, type the name or admission number and click the student in
   the list. **Change** picks somebody else.
4. Choose the **Concession** (each shows its name and yearly amount).
5. Check **In force from** — the session's first day unless you change it.
6. Write a one-line **Note** saying why this student.
7. Press **Grant**.

If the rule needs approval, the message says *Granted — waiting for approval*
and the student pays the full fee until it is approved. Otherwise it says
*Concession granted and applied.*

## Approve a concession

<!-- ability: fees.concession.approve -->

1. Go to **Student fees → Concessions**, **Register**.
2. Click the **Waiting for approval** figure on top, or choose *Waiting for
   approval* in **Status**.
3. Press **Approve** on the row. It applies at once, including to what has
   already been billed. <!-- step-ability: fees.concession:edit -->

The approver's name is shown under *In force* on the row.

## Take a concession away

<!-- ability: fees.concession:delete -->

1. On **Register**, find the student (use **Search**, or **Status** *In
   force*).
2. Press **Revoke** on the row.
3. Type **Why is this being taken away?** (required) and press **Revoke**.
   **Never mind** closes it.

What the concession had already given is reversed on the student's fee
statement, so the student owes that amount again. The reason stays on the row.

## See the concession register

1. Go to **Student fees → Concessions**, **Register**.
2. The figures on top: **Given up this session** (what the concessions in force
   give up), **Waiting for approval** (*nobody is getting these yet*) and
   **Concessions in force**. Click a figure to list the grants behind it.
3. **By reason** shows what each kind of concession costs the school this
   session, and for how many students.
4. Filter the list with **Search** (student name or number) and **Status**
   (*Waiting for approval*, *In force*, *Revoked*, or *Any status*).
5. Click the **Student**, **Concession**, **Reason**, **From**, **A year** or
   **Status** heading to sort; click again to reverse. The list pages at 25.

## Things that go wrong

- **"… already has the … concession this session."** — the student already has
  this concession (in force or waiting). Revoke it first if it must be given
  again.
- **"That concession was revoked. Grant it again rather than approving it."** —
  press **Grant a concession** again for that student.
- **"Pick a student." / "Pick a concession."** — both are needed before
  **Grant**.
- **"A concession of nothing is not a concession."** — the amount must be ₹1 or
  more.
- **No Approve button** — approving needs its own permission (*Approve a
  concession*), usually the principal's or admin's. Ask them, or have it given
  on **Settings → Permissions**.
- **The concession does not show on the student's bill** — it may be *Waiting*
  approval, or the student has no fee assigned on the heads the rule comes off.
  Check the **Concession** column in **Collect fees**.
- **"Pick an academic session before granting a concession."** — choose the
  session at the top of the page.
