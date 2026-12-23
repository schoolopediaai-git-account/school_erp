---
module: M04
title: Timetable — make it, check it, start using it
roles: [super_admin, admin, principal, coordinator, teacher]
abilities: [timetable.view, timetable.generate]
screens:
  - /timetable
  - /timetable/generate
keywords:
  - timetable
  - routine
  - auto generate timetable
  - make timetable
  - generate
  - publish
  - class timetable
  - teacher timetable
  - free period
  - clash
audience: office, teacher
---

# Timetable

The routine is built from the setup (see **Timetable setup**): the bell, the
rooms, each subject's periods a week, and who teaches it. Once that is right,
the system puts every period in place.

## Make the timetable — Academics → Timetable → Make timetable

The page shows three steps: **1 Make it → 2 Check it → 3 Start using it**, and
a line saying which timetable is in use now.

1. **The check comes first.** The screen says either *Ready: 40 sections, 1,704
   periods a week*, or **Fix these first** with a list, for example:
   - "Class VIII — Needs 47 periods a week, but the week has only 45."
   - "IX / B — No teacher for Hindi."
   - "Anita Rao — Has 34 periods a week, but the limit is 32."
   - "Computer lab — 160 periods a week need a computer lab, but 3 of them can
     take only 135."

   Things under **Good to know** ("2 periods a week stay free", "playground
   almost full") do not stop it.
2. **Press Make the timetable.** It fills up on screen. A school of forty
   sections takes about ten seconds. Keep the page open until 100%.
3. **You get a new timetable, not in use yet.** Nobody sees it until you start
   using it.

**What it never does:** put a teacher, a room or a class in two places at
once; use a period a teacher is not free for; go past anybody's limit for the
day, the week or periods in a row; split a double across the lunch break; or
put a subject in a room of the wrong kind. The check is on the clock, so a
teacher shared with the pre-primary wing — which runs its own bell — is safe
too.

**What it tries to do:** spread a subject across the week instead of bunching
it, keep Maths in the morning and Art after lunch where you asked, give the
class teacher their section's first period, keep each teacher's day even, and
leave them as few idle gaps as possible.

## Check it

- **Could not fit** — if some periods could not be set, press **Show** to see
  them with the reason ("Its teacher is busy in another class at every free
  time"). Those classes get a free period instead. Give the subject another
  teacher, raise the teacher's limit, or add a room, then press **Make
  again**.
- **Each section** shows as *VI / A 45/45*: periods set out of the week.
- **Open and check** opens the new timetable, class by class, before anyone
  sees it.
- **Make again** makes it again from the start. Only one new timetable is kept.

## Start using it

Pick the **Start date** and press **Start using it**. From that date it is the
timetable; the one before is kept as it ran. **Delete** removes the new one
(it asks first); the timetable in use is not changed.

**All timetables** at the bottom lists every one this session — *New, not in
use*, *In use*, *Waiting to start* and *Old*. Any of them can be opened.

## Read the routine — Academics → Timetable

- **Class** shows one section's week: subject, teacher and room in each
  period, with the bell's times down the side. Breaks are shown in place.
- **Teacher** shows one teacher's week the same way, with the section instead
  of the teacher's name.
- On a phone it opens on today, one day at a time; the week grid is on wider
  screens.
- A period with an amber edge is half of a double.
- **Version** (top right) switches between the routine running, a draft, and
  what ran before.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "Fix the problems first." | The check found problems | Read the red list and open Timetable setup |
| "Its teacher is busy in another class at every free time" | That teacher's week is full at the times this class is free | Give the subject another teacher, or raise their weekly limit |
| "No free room of the right kind" | Every lab or ground of that kind is taken in those periods | Add a room, or give the subject fewer periods |
| "No teacher is set for it in this class" | No subject teacher set | Choose one on Timetable setup |
| "This draft has no periods in it yet" | Starting it before making it | Press Make the timetable first |
| A section shows 43/45 | Two periods could not fit | They show as free periods; see the "could not fit" list |
