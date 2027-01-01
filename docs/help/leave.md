---
module: M17
title: Staff leave — applying, approving, and what each person has left
roles: [super_admin, admin, principal, coordinator]
abilities: [leave.manage]
screens:
  - /staff/leave
keywords:
  - leave
  - notification
  - bell
  - casual leave
  - sick leave
  - earned leave
  - leave without pay
  - half day
  - leave balance
  - leave application
audience: office, principal
---

# Staff Leave

One screen for the whole of staff leave, in three tabs: the **applications**
waiting on somebody, **what is left** for each person, and the **kinds of
leave** the school gives.

## The four numbers on top

**Waiting on a decision** · **Away today** · **Approved this month** · **Kinds
of leave**. Away today counts only approved leave covering today.

## 1. Set up the kinds of leave — once a year

Under **Kinds of leave**, add what the school actually gives: casual, sick,
earned, maternity, leave without pay.

- **Days a year** is what each person gets. **Leave it blank for no limit** —
  that is how leave without pay works: as much as is approved, with nothing to
  run out of.
- **Papers after** is the number of days in one go before a medical
  certificate is expected. It is a reminder on the record, not a block.
- **Can be taken as a half day** — untick it for earned or maternity leave,
  which go in whole days.
- **Still given** — untick instead of removing when the school stops offering
  a kind of leave. A kind anybody has ever taken cannot be removed, because
  their record would stop making sense.

## 2. Give everybody the year

Under **Remaining leaves to take**, **Give everybody the year** hands each person on the
roll the days each kind says. It only fills in what is missing, so it is safe
to press twice, and it leaves alone anybody whose figure the office has
already changed.

For one person — somebody who joined in October and gets part of the year —
change the **Give** box on their row and it saves itself.

**Taken** is the sum of their approved applications. Nothing is stored, so
cancelling a leave gives the days back by itself and the figure can never
disagree with the applications behind it.

## 3. Apply

**Apply for leave** (top right) records an application, usually from a paper
slip: who, which kind, the dates, a reason.

- **Only the days the school was open are counted.** A Sunday or a declared
  holiday for staff (a holiday for *Students and staff* or *Staff only*)
  inside the dates is not leave; a students-only holiday such as a PTM day is
  a working day for staff and counts — a Friday-to-Monday leave over a
  Sunday costs three days, not four.
- **A half day is one day only**, and only for a kind that allows it.
- Two leaves cannot cover the same day for one person, whether the other is
  waiting or already approved.
- An application for more days than the person has left is refused, with the
  figure, before anything is written.

## 4. Approve or refuse

Under **Applications**, **Decide** opens a note box with **Approve** and
**Refuse**. The note is kept with the record and the person sees it.

**Approving marks the register.** Every day of the leave that has already
happened is marked as leave on the staff register, and days still to come
start as leave when that day's register is taken — the office does not have
to mark them again. A check-in time already recorded for such a day is kept.

The balance is checked **again** at approval, not only when applying: while an
application waited, those days may have gone to somebody else.

**Take back** cancels an application — waiting or approved. The days go back
to the balance at once. Register marks for days that have already been are
left as they are, because those days really were taken.

## The bell in the top bar

**Somebody applies → the people who can approve are told.** A new application
puts a notice in the bell for the principal, the vice principal and the admin —
never for the person who applied, and never for anybody who cannot decide it.
The count on the bell is what they have not read.

**A decision → the person who asked is told**, with the note the office wrote.
Approved, refused and taken back all say so.

Tapping a notice marks it read and goes straight to the application; **Mark all
read** clears the count without opening any. Each person's notices are their
own — reading one marks it read for that person only.

A notice can only reach somebody who has a login. Staff accounts proper arrive
with the HR module; until then the demo school has one account per kind of
person, all on the same password as the admin:

| Sign in as | Role | Hears about a new application? |
|---|---|---|
| `principal@school.test` | Principal | Yes |
| `viceprincipal@school.test` | Vice principal | Yes |
| `office@school.test` | Administrator | Yes |
| `clerk@school.test` | Office clerk | No — cannot approve |
| `teacher@school.test` | Teacher | No — hears about their own leave |
| `teacher2@school.test` | Teacher | No — hears about their own leave |

## Where else it shows

- **Staff attendance:** somebody with approved leave for the day starts on
  **LV** instead of present, with the kind of leave beside their name.
- **Attendance · staff reports:** those days count as leave in the register
  and in the month and year reports.

## Worth knowing

- Leave is per session. A new session starts everybody at nothing until the
  year is given again; **carries forward** is recorded against a kind of leave
  but carrying the figures over is not automatic yet.
- **Student Leave** is a page of its own, under Academics: parents send the
  requests from the app and the class teacher answers them.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "… has 1 day of Casual leave left, and this asks for 3" | More days asked for than are left | Split it, use another kind, or change the **Give** figure if the allotment is wrong |
| "… already has Sick leave on 14/09 – 16/09" | Two leaves over the same day | Take the other one back first |
| "The school is shut on those days" | Every day in the dates is a Sunday or a holiday | No leave is needed — check the dates |
| "A half day is one day only" | A half day was asked for over a range | Set the same first and last day |
| "Those dates are outside this session" | The leave falls in another session | Switch the session at the top, then apply |
| "Only a waiting application can be approved" | Somebody has already decided it | Refresh the list |
| "People have taken Casual leave" | A kind of leave with applications against it cannot be removed | Untick **Still given** instead |
| The bell shows nothing after an application | Whoever should see it has no login, or does not hold a role that may approve | Check the account's role under **Roles** |
