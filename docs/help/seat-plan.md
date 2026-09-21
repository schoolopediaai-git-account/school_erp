---
module: M11
title: Seat plan — where every student sits on an exam day
roles: [super_admin, admin, principal]
abilities: [exams.seating]
screens:
  - /exams/seating
keywords:
  - seat plan
  - seating arrangement
  - exam hall
  - invigilator
  - hall ticket seat
  - print seat plan
audience: office, principal
---

# Seat plan

**Examination → Seat plan.** Pick the exam and the day. Everybody sitting a
paper that day is counted — an optional subject only its students. A student
with two papers that day gets one seat.

## 1. Rooms

On **Rooms**, tick the rooms to use, in the order they should fill. Each is laid
out as **rows** (front to back) and **columns** (across); the seats it holds are
worked out beside it. A room's suggested layout comes from its seats on
**Timetable → Rooms**. Name an **invigilator** for each room if you like.

The count at the bottom says whether there are enough seats.

## 2. Seating

Choose how to seat them:

| Choice | What happens |
|---|---|
| **Mixed** | No two students of a class sit side by side or one behind the other. A seat may be left empty to keep that true while there is room. |
| **Class by class** | A class, then the next, in roll order. |

**Seat everybody.** Seats are named by row letter and seat number — **B4** is
the fourth seat of the second row. **Seat again** starts from scratch and
replaces any swaps.

## 3. Changing a seat

On **Seats**, each room is drawn with the front at the top, one colour a class.
Click a seat, then another, to **swap** them — or click an empty seat to move the
student there.

If a room is made smaller, the students in the seats it loses have no seat; the
page says how many. Seat everybody again, or move them by hand.

## 4. Printing

- **Seats → Print** prints each room on its own page, for the hall door.
- Both print under the school's letterhead (Settings → School details).
- **Class-wise → Print** prints where each class sits — room and seats — for
  the notice board and the class teachers.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "… students need seats and the rooms hold …" | Not enough seats | Tick another room, or add rows |
| "Pick the rooms to seat them in." | No room is ticked | Tick at least one |
| "Give each room 1 to 30 rows and columns." | A layout is empty or too big | Fix the numbers |
| No rooms listed | The school has none yet | Add them on Timetable → Rooms |
| "… have no seat — the list changed after seating" | Students joined, or a room shrank | Seat everybody again |
