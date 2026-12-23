---
module: M05
title: Attendance reports — students and staff, by month, by year, below the line
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, class_teacher, clerk, receptionist, librarian, accountant]
abilities: [reports.attendance.students, reports.attendance.staff]
requires: [attendance]
screens:
  - /reports/attendance/students
  - /reports/attendance/students?report=year
  - /reports/attendance/students?report=defaulters
  - /reports/attendance/students?report=summary
  - /reports/attendance/staff
  - /reports/attendance/staff?report=year
keywords:
  - attendance report
  - student attendance report
  - staff attendance report
  - monthly attendance
  - month report
  - year summary
  - yearly attendance
  - attendance percentage
  - below 75
  - low attendance
  - defaulters
  - class summary
  - attendance register
  - export attendance
  - attendance csv
  - attendance excel
  - hajiri report
  - haziri report
  - attendance report dikhao
  - mahine ki attendance
  - saal bhar ki attendance
  - kam attendance wale bachche
  - staff ki hajiri
audience: office, principal, teacher
---

# Attendance reports

The reports are read-only — marking happens on **Academics → Student
attendance** and **Staff → Staff attendance**. They are separate for students
and staff, so a role can be given one without the other:

- **Reports → Attendance · students** — four tabs: **Month report**, **Year
  summary**, **Below 75%** and **Class summary** (on a phone: *Month*, *Year*,
  *Below 75%*, *Classes*).
- **Reports → Attendance · staff** — two tabs: **Month report** and **Year
  summary**.

Somebody who teaches but does not have *See every class* sees only the classes
and sections they teach.

**How the percentage is worked out:** only days somebody was actually marked
count. Late counts as a full day, half day as half, leave and absent as none.
Sundays and declared holidays are left out. Anyone under 75% is flagged
**Low**.

## See one section's month
<!-- ability: reports.attendance.students -->

1. Go to **Reports → Attendance · students**. **Month report** is open.
2. Choose the **Class**, then the **Section**. (A class without sections has no
   Section box.)
3. Step the month with **‹** and **›** beside its name. It opens on the current
   month; **›** stops there.
4. Read the four figures on top: **Average** (over the days marked), **Working
   days** (so far, Sundays and holidays out), **Absences** (days marked absent,
   all told) and **Below 75%** (how many students). Each figure is a link:
   Average and Working days open the Calendar, Absences opens the students who
   were absent, Below 75% opens those under the line.
5. Choose how to look at it — **People**, **Calendar** or **Sheet**:
   - **People** — a card per student: percentage, a bar, a count of each status,
     and a strip with one square per day. **See the month** on a card opens that
     student's month as a calendar. **Find by name or number** narrows the
     cards; **Below 75%** and **Absent** show only those students (the number on
     each button is how many); **Order** is *By roll number*, *A to Z* or
     *Lowest first*.
   - **Calendar** — the section's month, each day shaded by the share present:
     green 90% and up, amber 75–89%, red below 75%; Sundays and holidays grey.
     **Tap a day** to see how many were present and who was absent, late, on
     half day or on leave.
   - **Sheet** — every student against every day, with a count per status and
     the percentage; anyone under 75% marked *Low*. Not offered on a phone —
     People and Calendar read better there.
6. Press **Export to Excel** to download the month (see *Download as a spreadsheet*
   below).

## See the year month by month
<!-- ability: reports.attendance.students -->

1. Go to **Reports → Attendance · students** and choose **Year summary**.
2. The session runs **April to March**. With **Every section** chosen, there is
   one row per section, plus a *Whole school* line.
3. Read the four figures (**Year average**, **Working days**, **Absences**,
   **Below 75%**), then the **Month by month** bars — a bar below 75% is red.
4. In the table, each month's percentage is shaded green / amber / red, then
   the **Year** percentage and **Absent**. Months still to come stay blank. Use
   **Find**, **Below 75%**, **Absent** and **Order** (*Class order*, *A to Z*,
   *Lowest first*) to narrow and sort it.
5. Click a section (or choose its **Class** and **Section** at the top) to see
   its **students** month by month the same way, with a *Whole section* line.
   **‹ Every section** goes back.
6. To see another year, switch the session at the top of the page.
7. **Export to Excel** downloads what is on screen: every section, or the chosen
   section's students.

## Find the students below the line
<!-- ability: reports.attendance.students -->

1. Go to **Reports → Attendance · students** and choose the **Below 75%** tab.
2. Set **From** and **To** — the dates to count between. They start at the
   beginning of the session and today.
3. Optionally choose a **Class** (*All classes* by default), then a **Section**
   of it (*All sections*).
4. Choose the line in **Below**: 60%, 65%, 70%, 75%, 80%, 85% or 90%. The tab's
   name follows it (*Below 80%*).
5. The list shows every student under the line, lowest first, with **Class**,
   **Days marked**, **Absent** and **Attendance**. Click a heading to sort by it;
   click it again to turn the order round.
6. **Export to Excel** downloads the list.

*"Nobody below 75%"* means every student marked in those dates is at or above
the line.

## Compare the sections
<!-- ability: reports.attendance.students -->

1. Go to **Reports → Attendance · students** and choose **Class summary**.
2. Set **From** and **To**.
3. Each section shows **On roll**, **Days marked**, **Absences** and its
   **Attendance** percentage, red when under 75%. *Not marked* means no
   attendance was taken for it in those dates.
4. **Export to Excel** downloads the table.

## See the staff attendance
<!-- ability: reports.attendance.staff -->

1. Go to **Reports → Attendance · staff**.
2. **Month report** — step the month with **‹ ›** and use the same four figures
   and the **People**, **Calendar** and **Sheet** views as for students (Order
   here is *By name*, *A to Z* or *Lowest first*). Staff statuses include
   **OD — on duty**.
3. **Year summary** — every member of staff month by month, April to March, with
   an *All staff* line. **Find**, **Below 75%**, **Absent** and **Order** work as
   above.
4. **Export to Excel** downloads the tab that is open.

## Download as a spreadsheet

**Export to Excel** (top right) downloads the tab that is open, as an Excel file. If the
school has uploaded a print header on Settings → School details, it is at the top:

- **Month report** — one row per student (or staff member): roll, code, name,
  one column per day with the status mark (*-* for a Sunday or holiday, blank
  when not marked), a count of each status, days marked and attendance %.
- **Year summary** — one row per section or person: a percentage for each
  month, then year %, days marked and absent.
- **Below 75%** — admission no, name, class, days marked, absent, attendance %.
- **Class summary** — class, on roll, days marked, absences, attendance %.

The file always has the whole month, year or list for the class, section and
dates chosen. **Find**, **Below 75%** and **Absent** on the screen narrow only
what you see, not the file.

## Things that go wrong

- **"Nobody on this register"** — the class and section chosen have no students
  on the roll that month, or no class is chosen. Choose a class and section
  with students. For staff: nobody was on the staff roll that month.
- **The class you want is not in the list** — you see only the classes you
  teach. Ask the admin for *See every class* on System → Permissions.
- **The Sheet button is missing** — it is not offered on a phone. Turn the
  phone sideways or use a computer, or read People and Calendar.
- **› will not go forward** — the report does not open months that have not
  started.
- **A month or a section shows *Not marked*** — no attendance was saved for it.
  Mark it on the attendance screen.
- **Last year's figures** — switch the session at the top of the page.
- **The report menu is not there** — reports need their own permission
  (*Attendance · students* or *Attendance · staff*), separate from marking.
