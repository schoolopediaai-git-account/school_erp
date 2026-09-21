---
module: M04
title: Timetable setup — bell, rooms, periods and teachers
roles: [super_admin, admin, principal, coordinator]
abilities: [timetable.setup, timetable.teachers, settings.bell-timings, settings.rooms]
screens:
  - /settings/bell-timings
  - /settings/rooms
  - /timetable/setup
  - /timetable/teachers
keywords:
  - timetable
  - routine
  - bell timing
  - period timing
  - periods per week
  - class teacher
  - subject teacher
  - teacher load
  - free period
  - rooms
  - lab
audience: office
---

# Timetable setup

Before a timetable can be made, the school tells the system four things. Do
them in this order the first time; after that, change any of them whenever
something changes.

## 1. Bell timings — System → Bell timings

The school day, top to bottom: assembly, periods and breaks, each with a start
and end time.

- **Tap a time** to set it on the clock. Rows sort themselves by start time
  when you save, so a row added at the bottom can be for any time of day.
- **+ Period / + Break / + Assembly** adds a row that starts when the last one
  ends.
- **The week** (on the right, or below on a phone): how many periods each day
  runs. A short Saturday uses the same bell and stops early — set it to 5. 0
  shuts the day.
- **Save timing** checks the day first: every row needs a start and an end, a
  row cannot end before it starts, and two rows cannot overlap.

**A second timing** — for a pre-primary wing on a shorter day — is **+ New
timing**. Tick the classes that run on it; every other class follows the
**default**. *Make this the default* and *Remove this timing* are under the
week.

## 2. Rooms — System → Rooms

Classrooms, labs, the library and the grounds. The **kind** matters: a subject
that needs a science lab, the computer lab or the playground asks for that
kind, and the timetable finds one free. A classroom with a section in it says
*Home of VI / A*; one without says *No section yet*.

## 3. Periods and teachers — Academics → Timetable setup

Pick a class (a list on the left; a picker on a phone). Each class shows
whether it is **Ready**, **missing teachers**, **over the week** or **not
planned**.

- **Section** — beside the class name, choose *All sections* (they sit side by
  side) or one section on its own, which is easier to read when a class runs
  three or four.
- **Teachers and rooms** come first, right under the class: for each section,
  the **class teacher** (takes the first period), the **home room**, and the
  **teacher for each subject**. The list shows who teaches the subject, with
  their periods this week out of their limit (*Anita Rao · 28/32*). Every teacher box is searchable — click it
  and type a few letters of the name. Somebody
  new for a subject? Tick **Show every teacher**. On a phone, pick the section
  with the A / B / C buttons.
- **The week it fits** — the class's bell holds, say, 45 periods; the subjects
  below must add up to that. Fewer shows as free periods; more is flagged in
  red.
- **Periods per week** — **− / +** for each subject. **0** keeps the subject on
  the report card but out of the timetable. The rules under each subject (on a
  phone, tap *Change*):
  - **Doubles** — how many of its periods come as two back to back (a
    practical).
  - **Most a day** — Maths with 8 periods in a 6-day week needs 2 on some days.
  - **Room** — its own classroom, or a lab, the library, the playground.
  - **Best time** — any time, morning, or after lunch.
Each subject in **Periods per week** also names its teachers (*A Anita Rao ·
B Farah Khan*) with a **Change** link back up to the table.

Every change saves as you make it; a message confirms it. A teacher can be
class teacher of only one section.

## 4. Teacher load — Staff → Teacher load

Every teacher's week as assigned, highest first: periods against their limit,
the sections and subjects, and the section they are class teacher of.
**Over** shows anyone above their limit; **No periods** shows who is free to
take a subject.

**Tap a teacher** to set:

- **Limits** — periods a day, a week, and in a row.
- **Never free** — tap the periods they cannot teach (office work, another
  campus); tap a day's name to block the whole day.
- **Can teach** — the subjects offered for them first on Timetable setup.
  Giving someone a subject there ticks it here too.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "…starts at 08:30, before the row above it ends" | Two rows of the bell overlap | Change one of the times |
| "This is the school default" | The default timing cannot be removed | Make another timing the default first |
| "Room 201 is already home to VI / A" | A room is home to one section | Give the other section a different room |
| "… is already class teacher of VII / B" | One class teacher, one section | Clear them there first |
| "… is not on Class VI" | The subject is not on that class | Add it on Academics → Subjects |
| A class says *Over by 3* | Its subjects need more periods than its bell holds | Take periods off, or add a period to the day |
