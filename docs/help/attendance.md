---
module: M05
title: Attendance — students and staff
roles: [super_admin, admin, principal, coordinator, teacher]
abilities: [attendance.mark, attendance.view]
screens:
  - /attendance
  - /attendance/staff
  - /reports/attendance/students
  - /reports/attendance/staff
  - /settings/holidays
keywords:
  - attendance
  - mark attendance
  - absent
  - late
  - half day
  - leave
  - staff attendance
  - monthly register
  - month report
  - attendance calendar
  - yearly attendance
  - month wise attendance
  - holiday
  - declare holiday
  - sunday
audience: office, teacher
---

# Attendance — students and staff

## Mark a section

**Academics → Student attendance.** Choose the **class**, then the **section** (a class
with one section picks it for you), then the **date** — today unless you change
it. The section's list opens underneath.

- **Everybody starts present.** Only touch the ones who are not.
- **Tap a name** to switch it between present and absent. On a computer, click
  the name, or use the keys **P A L H V** on a row and **↑ ↓** to move.
- Under each name is a row of buttons — **P A L H LV** — one tap each. On a
  phone they run the full width of the screen; the reason box opens under
  them for anyone who is not plainly present.
- A reason box appears for anyone not plainly present. It is optional.
- **Find** narrows the list by name or number; **Not present** shows only the
  absentees, to check them before saving. Hidden rows are still saved.
- **There is no Save button.** Every change saves itself a moment after your
  last tap — five quick taps go as one save. The bar at the bottom says
  *Saving…*, then **Saved · 10:42**, and a message confirms it.
- **Everyone present?** An untouched list sends nothing, so on a day with no
  absentees press **Everyone present — save** once.
- If the connection drops, the bar says *Could not save* and keeps your marks;
  it retries by itself, or press **Retry**. The page warns you before you leave
  with anything unsaved.

Saving the same day again **corrects** it — it never counts anybody twice.

No class chosen? The list under the pickers shows every section for the day,
which are marked and which are pending; click one to open it.

## Mark the staff

**Staff → Staff attendance.** Choose the date; everybody on the staff roll that day
is listed. The same buttons, plus **OD — on duty** (exam duty, training).
Somebody on long leave starts on *Leave*. People who left before the date are
not on the list.

**In and out times** are optional. Tap a time box and a clock opens on the
**current time** — for someone walking in now, just press **Set**. Otherwise
tap the hour, then the minute (or drag to it), AM/PM, and Set; **−** and **+**
move a minute. **Same time for everyone in** above the list fills the usual
times into every empty box at once — the one who came late keeps their own.

## Holidays

**Every Sunday is a holiday already** — the calendar shows Sundays in red and
nobody can be marked on one.

For any other closure — a festival, heavy rain, an election — either:

- press **Declare holiday** next to the date on the Students or Staff screen,
  type the reason and confirm, or
- go to **System → Holidays** to add a day or a whole break (Sundays inside
  a break are skipped).

Declared holidays show in red in the calendar, with the reason. **Not a
holiday** on the banner, or **Remove** on the Holidays screen, makes the day a
working day again.

A day somebody was already marked on cannot be made a holiday.

### Who a holiday is for

On **System → Holidays** each holiday has a **Holiday for** choice:

| Choice | Example | Students | Staff |
|---|---|---|---|
| **Students and staff** (the default) | Diwali, 15 August | No attendance | No attendance, never a salary cut, not counted inside a leave |
| **Students only** | PTM day, result day | No attendance | A normal working day — mark the staff as usual |
| **Staff only** | A staff-only day off | A normal school day | No attendance, never a salary cut, not counted inside a leave |

Holidays added before this choice existed count for both. A holiday declared
from the Students or Staff marking screen is for both. Only the holidays that
apply to a register show on it: a students-only PTM day stays open on the
Staff screen. A holiday for one group is refused only when that group was
already marked on the day; declaring the same day for the other group makes it
a holiday for both.

## Reports

Reports are read-only, separate from marking, and **separate for students and
staff**, so a role can be given one without the other. Every report has
**Export to Excel**.

**Reports → Attendance · students**

- **Month** — choose the class and section, and step the month with **‹ ›**.
  Four numbers on top: the average, working days so far, absences, and how
  many are below **75%**. Then three ways to read it:
  - **People** — a card for each student: percentage, a bar, how many days of
    each status, and a strip with one square per day. **Tap a card** to open
    that student's month as a calendar. **Find** by name or number,
    **Below 75%** shows only those under the line, and the order can be by roll
    number, A to Z, or **lowest first**.
  - **Calendar** — the whole section's month. Each day is shaded by the
    share present: green 90% and up, amber 75–89%, red below 75%; Sundays and
    holidays grey. **Tap a day** to see who was absent, late, on half day or on
    leave that day.
  - **Sheet** (computer only) — every student against every day, with a count
    per status and a percentage, anyone below 75% flagged *Low*.
- **Year** — the session **month by month, April to March** (the financial
  year). A bar for each month shows the trend; under it, one row per
  **section** with each month's percentage, shaded the same green / amber /
  red, the year's percentage and absences, and a *Whole school* line.
  **Tap a section** (or choose it at the top) to see its **students** month by
  month the same way; **‹ Every section** goes back. Months still to come
  stay blank. To see another year, switch the session at the top of the page.
  On a phone each row is a card with a strip of twelve months.
- **Below 75%** — every student under the line (60–90% selectable) between two
  dates, lowest first, optionally for one class.
- **Classes** — each section's roll, days marked, absences and average
  between two dates.

**Reports → Attendance · staff**

- **Month** — the same People, Calendar and Sheet views for the staff.
- **Year** — every staff member month by month, April to March, with an
  *All staff* line.

Everything works on a phone without scrolling sideways except the month
sheet, which is why it is only offered on a wider screen.

The percentage counts only the days somebody was actually marked: late counts
as a full day, half day as half, leave and absent as none.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "Holiday — no attendance · Sunday" | Sundays are shut | Nothing to mark |
| "Holiday — no attendance · Holiday: …" | A declared holiday | Mark nothing, or press *Not a holiday* if it was a mistake |
| "…cannot be marked for a day that has not come yet" | A future date | Pick today or earlier |
| "…is outside the 2026-27 session" | The date is before or after the session | Switch session from the header, or pick a date inside it |
| "Attendance has already been taken on …" | You tried to declare a holiday on a marked day | Holidays can only go on days nobody was marked |
| "Check-out is before check-in" | A staff time typo | Correct the times and save again |
