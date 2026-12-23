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

Pick a class from the list on the left (a picker on a phone). Each class says
**✓ Done**, **Not started**, **Too many periods**, or what it still needs
(*2 teachers needed*, *Class teacher needed*). Above the list, **All** shows
every class and **To do** only the classes not done yet. The class you have
open always stays in the list — marked *(open)* when the filter would hide it.

- **This class has 45 periods a week. Given out: 40. Free: 5.** — the subjects
  must add up to the week. Free periods are fine; too many shows in red.
- **Quick start** — **Fill periods for me** shares the week's periods evenly
  between the subjects in one click (it asks first, as it replaces what is
  set). Or pick **Same as class…** and press **Copy**. Then change only what is
  different with **− / +**.
- **Section** — for a class with sections, the A / B / C buttons pick whose
  teachers you are setting. A number on a button is how many teachers it still
  needs.
- **Class teacher** — pick from the list. They take the first period each day.
  If they are already class teacher of another section, the screen asks first.
  **Classroom (optional)** is the room the section sits in.
- **Each subject** — **Periods a week** with **− / +**, and the **Teacher** from
  the list. Under the name: their periods in the week out of their most
  (*28 of 32 periods*). **0** periods keeps a subject on the report card but
  out of the timetable.
- **More options** shows four more columns: **Room** (a lab or the ground),
  **Time of day** (any time, morning, after lunch), **Double periods** (two in
  a row, for a practical) and **Most in one day**.

Every change saves by itself; a message confirms it. Choosing teachers needs
Edit on Class teachers; without it the names are shown, not changed. The full
Class teachers page is still there for marks-only subjects.

## 4. Teacher load — Staff → Teacher load

Every teacher's week as assigned, highest first: periods against their limit,
the sections and subjects, and the section they are class teacher of.
**Over** shows anyone above their limit; **No periods** shows who is free to
take a subject.

**Tap a teacher** to set:

- **Limits** — periods a day, a week, and in a row. A teacher with no limits
  of their own gets the school's, set on System → School details → *Teacher
  limits for the timetable* (7 a day, 32 a week, 4 in a row until changed).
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
