---
module: M04
title: Timetable — generate, publish and read the routine
roles: [super_admin, admin, principal, coordinator, teacher]
abilities: [timetable.view, timetable.generate]
screens:
  - /timetable
  - /timetable/generate
keywords:
  - timetable
  - routine
  - auto generate timetable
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
the generator does the placing.

## Generate — Academics → Timetable → Generate

1. **The check comes first.** The screen says either *Ready — 40 sections,
   1,704 periods a week to place*, or lists what is in the way, for example:
   - "Class VIII — needs 47 periods a week but its bell holds 45"
   - "IX / B — nobody teaches Hindi"
   - "Anita Rao — has 34 periods but a limit of 32 a week"
   - "Computer lab — 160 periods a week need a computer lab; 3 of them hold 135"

   Things that only need knowing ("2 periods a week will be left free",
   "playground nearly full") appear as notes and do not stop a run.
2. **Press Generate.** It fills up on screen, a chunk at a time. A school of
   forty sections takes about ten seconds.
3. **It writes a draft.** Nothing changes for teachers until you publish.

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

## Read what came out

- **Left over** — if some periods could not be placed, they are listed with
  the reason ("its teacher is teaching somewhere else in every free period").
  Those sections keep a free period instead. Give the subject another teacher,
  raise that teacher's limit, or add a room, then generate again.
- **Each section** shows as *VI / A 45/45*: periods placed out of what its
  week holds.
- **See the routine** opens the draft in the timetable screen before you
  publish it.
- **Generate again** replaces the draft. Only one draft is kept.

## Publish

Set **Runs from** and press **Publish this routine**. From that date it is the
routine; whatever was running before is archived, exactly as it ran. A routine
already running cannot be thrown away — publish another one over it.

**Versions** at the bottom lists every routine this session: the draft, the one
running, and the ones replaced. Any of them can be opened and read.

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
| "Fix what is in the way first" | The check found blockers | Read the red list and open Timetable setup |
| "Its teacher is teaching somewhere else in every free period" | That teacher's week is full at the times this section is free | Give the subject another teacher, or raise their weekly limit |
| "No free room of the kind it needs" | Every lab or ground of that kind is taken in those periods | Add a room, or move some periods to another subject slot |
| "Nobody teaches it in this section" | No subject teacher set | Set one on Timetable setup |
| "This draft has no periods in it yet" | Publishing before generating | Press Generate first |
| A section shows 43/45 | Two periods could not be placed | They show as free periods; see the left-over list |
