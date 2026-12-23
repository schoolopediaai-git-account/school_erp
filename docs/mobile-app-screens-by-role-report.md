# Mobile app screens by role — check against the built app

**Source:** `Mobile-app-screens-by-role.xlsx` (Desktop), 21 staff role sheets + 1 parent sheet, 55 staff rows (screens, actions inside them, home cards).
**Checked against:** `school_mobile_app/lib/app/destinations.dart`, the screens under `lib/features/`, the server's `AppCatalogue` and `routes/api.php` / `routes/api/reports.php`.
**Date:** 2026-12-13

> **How the Excel was read.** The "Your choice" and "Note" columns are empty on every sheet. The owner's
> answers are written in the **"Today"** column instead (mixed `Yes` / `yes` / `No` / `no`, and three
> cells say "same as …"). This report treats "Today" as the owner's choice.

---

## 1. Summary

| | Count |
|---|---|
| Screens in the Excel (staff app) | 30 screens + 14 home cards |
| Built and working in the app | **27 screens + all 14 cards** |
| Still to build (shown as "Coming soon") | **3: Results (staff), Approve leave, Staff directory** |
| Parent app screens in the Excel | 16 screens + 7 home cards — **all built** |
| Screens in the app that are **not in the Excel** | 2: My attendance (location), Quiz |
| Cells the owner needs to look at again | see §6 |

---

## 2. What is still to build

| # | Screen | App status | Server status | Roles that want it (from the Excel) |
|---|---|---|---|---|
| 1 | **Results** (staff) | Not built — tile shows, tap says task `MA-24` | API ready: `GET /results`, `/results/{setup}/students/{student}`, `/results/cards/{result}` (`exams.results`) | 7 — Administrator, Principal, Director, Vice principal, Coordinator, Head of department, Class teacher |
| 2 | **Approve leave** | Not built — task `MA-20`. Home card "Leave to decide" only lists, no buttons | **Half ready.** `POST /leave/requests/{id}/approve` and `/reject` exist (`leave.approve`). But `GET /leave/requests` shows other people's leave only with `leave.manage`, and the route sits under `leave.apply`. A list for an approver who has only `leave.approve` is needed | 4 — Administrator, Principal, Director, Vice principal |
| 3 | **Staff** (directory) | Not built — task `MA-27` | API ready: `GET /staff`, `GET /staff/{staff}` (`staff.view`) | 8 — Principal, Vice principal, Head of department, Class teacher, Librarian, Accountant, Office clerk, Receptionist |

Order of work suggested by reach: **Staff (8 roles) → Results (7) → Approve leave (4, needs the server list first)**.

Not app work, but pending: **Quiz** is a "Coming soon" module on the server side (Smart class); the app already shows it from `GET /smart-class/modules`.

---

## 3. Build status of every screen in the Excel

### Staff app

| Excel row | Ability | App screen | Status |
|---|---|---|---|
| Attendance: students (+ change) | `attendance.mark` | `attendance_screen`, `class_roll_screen` | Built |
| Attendance: staff (+ change) | `attendance.staff.mark` | `staff_roll_screen` (Students · Staff switch) | Built |
| Timetable | `timetable.view` | `timetable_screen` | Built |
| Notices | `notices.view` | `notices_screen` | Built |
| Students (+ Add student) | `students.view` | `students_screen`, `admit_screen` | Built |
| Appointments (+ write in, confirm/decline/met) | `frontdesk.appointments` | `desk_appointments_screen`, `desk_appointment_screen` | Built |
| Visitors (+ in, out) | `frontdesk.visitors` | `visitors_screen`, `visitor_in_screen` | Built |
| Homework (+ set, change, remove) | `homework.view` | `homework_screen`, `homework_form_screen` | Built |
| Marks (+ type and change) | `exam.marks.register` | `marks_screen`, `mark_sheet_screen` | Built |
| Date sheet | `exams.view` | `date_sheet_screen` | Built |
| **Results** | `exams.results` | — | **Not built (MA-24)** |
| My leave, attach a document | `leave.apply`, `leave.attach` | `leave_screen` | Built |
| **Approve leave** | `leave.approve` | — | **Not built (MA-20)** |
| Leave notes | `attendance.child-leave` | `leave_notes_screen`, `leave_note_screen` | Built |
| **Staff** | `staff.view` | — | **Not built (MA-27)** |
| Gallery | `gallery.view` | `gallery_screen`, player, photo viewer | Built |
| Fee reports (4 reports) | `fees.dues` | Reports → `report_screen` | Built |
| Fee due report | `reports.fees.dues` | Reports | Built |
| Fee defaulter report | `reports.fees.defaulters` | Reports | Built |
| Accounts dashboard | `accounts.view` / `accounts.dashboard` | Reports | Built |
| Staff attendance (view only) | `reports.attendance.staff` | Reports | Built |
| Student class-wise report | `students.incomplete` | Reports | Built |
| Approve waive off and concession | `fees.relief.approve` | `fee_approvals_screen` | Built |
| E-library | `elibrary.view` | Smart class → E-library, PDF / flip book | Built |
| Games | `games.view` | Smart class → Games | Built |
| Chat, Make groups, Send files | `chat.*` | `chat_list_screen`, `chat_screen`, `new_chat_screen`, `group_info_screen` | Built |
| 14 home cards | `dashboard.*` | `dashboard_screen` | Built |

### Parent app

All 16 screens (Attendance, Homework, Notices, Fees, Timetable, Exams, Results, Admit card, Leave notes + attach, Appointments, Library books, Holidays, Gallery, E-library, Games) and all 7 home cards are built. The owner marked every one **Yes**, so nothing changes for parents.

---

## 4. Common screens across roles

### 4.1 Common to every staff role (21 of 21)

Notices · Gallery · Chat · Send files in chat · Welcome card

### 4.2 Common to almost every role

| Screen | Roles | Who is left out |
|---|---|---|
| My leave + attach a document | 20 | Director |
| My list (card), Notice board (card) | 20 | Director / Teacher |
| Quick services (tile grid) | 19 | **Administrator, Teacher** (see §6) |
| E-library, Games | 18 | Administrator, Director, Coordinator |
| Timetable | 15 | Transport, Hostel, Security, Support, Store, Auditor |
| Marks, Date sheet | 14 | Accountant + the 6 non-teaching roles above |
| Students, Homework | 13 | — |

### 4.3 Role groups (roles whose choices are almost the same)

The 21 roles fall into five groups. Inside a group the screens are the same, give or take one or two rows; those differences are listed.

**A. Leadership — Administrator, Principal, Director, Vice principal**
Common: Notices, Timetable, Homework, Marks, Date sheet, **Results**, **Approve leave**, Gallery, Staff attendance (view only), Student class-wise report, Chat, Make chat groups.
- Principal: everything (all 55 rows Yes).
- Fee due, Fee defaulter: Administrator, Principal, Director. Fee reports, Accounts dashboard: Principal, Director.
- Approve waive off and concession: Administrator, Principal, Director (not Vice principal).
- Director is view-only: no marking, no My leave, no Students.

**B. Academic leads — Coordinator, Head of department, Class teacher**
Common: Attendance students (+ change), Timetable, Students, Homework*, Marks (+ type), Date sheet, **Results**, Staff register, Staff attendance (view only), Student class-wise report.
- Coordinator also: Appointments, Visitors; no Homework.
- HOD and Class teacher also: **Staff**, Leave notes. HOD also Add student.

**C. Teaching staff — Teacher, Librarian, Counsellor, Lab assistant, Nurse**
Common: Attendance students (+ change), Timetable, Students, Homework (+ set/change/remove), Marks (+ type), Date sheet, My leave, E-library, Games, Chat.
- Teacher also: Leave notes, Make chat groups.
- Librarian also: Staff register, **Staff**, Staff attendance (view only), Student class-wise report.

**D. Office — Accountant, Office clerk, Receptionist**
Common: Attendance students + staff (+ change), Timetable, Students, **Staff**, Staff attendance (view only), Student class-wise report, My leave, E-library, Games, Chat.
- Accountant: all fee reports + Accounts dashboard; no Homework / Marks / Date sheet.
- Office clerk, Receptionist: Visitors, Homework, Marks, Date sheet. Receptionist also Appointments.

**E. Non-teaching — Transport in-charge, Hostel warden, Security, Support staff, Store keeper, Auditor**
Common: Notices, My leave (+ attach), Gallery, E-library, Games, Chat, Send files.
- Security also: Visitors (+ in / out).
- Auditor also: Accounts dashboard.

---

## 5. Full matrix (owner's choice)

✓ = Yes · · = No · ? = "same as …" (unclear, see §6). "↳" rows are actions inside the screen above.

Role codes: ADM Administrator · PRI Principal · DIR Director · VP Vice principal · CO Coordinator · HOD Head of department · T Teacher · CT Class teacher · LIB Librarian · CNS Counsellor · LAB Lab assistant · ACC Accountant · CLK Office clerk · REC Receptionist · TRN Transport in-charge · HST Hostel warden · NRS Nurse · SEC Security · SUP Support staff · STO Store keeper · AUD Auditor

| # | Screen / action | ADM | PRI | DIR | VP | CO | HOD | T | CT | LIB | CNS | LAB | ACC | CLK | REC | TRN | HST | NRS | SEC | SUP | STO | AUD | Yes count |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 | Attendance: students | · | ? | · | ? | ✓ | ? | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | ✓ | · | · | · | · | 10 |
| 2 | ↳ Change a register already taken | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | ✓ | · | · | · | · | 13 |
| 3 | Attendance: staff | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | ✓ | ✓ | · | · | · | · | · | · | · | 11 |
| 4 | ↳ Change a register already taken | · | ✓ | · | ✓ | · | ✓ | · | ✓ | ✓ | · | · | ✓ | ✓ | ✓ | · | · | · | · | · | · | · | 8 |
| 5 | Timetable | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | ✓ | · | · | · | · | 15 |
| 6 | Notices | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 21 |
| 7 | Students | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | ✓ | · | · | · | · | 13 |
| 8 | ↳ Add student (tile) | · | ✓ | · | · | · | ✓ | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | 2 |
| 9 | Appointments | ✓ | ✓ | · | · | ✓ | · | · | · | · | · | · | · | · | ✓ | · | · | · | · | · | · | · | 4 |
| 10 | ↳ Write in an appointment | ✓ | ✓ | · | · | ✓ | · | · | · | · | · | · | · | · | ✓ | · | · | · | · | · | · | · | 4 |
| 11 | ↳ Confirm, decline or mark as met | ✓ | ✓ | · | · | ✓ | · | · | · | · | · | · | · | · | ✓ | · | · | · | · | · | · | · | 4 |
| 12 | Visitors | · | ✓ | · | ✓ | ✓ | · | · | · | · | · | · | · | ✓ | ✓ | · | · | · | ✓ | · | · | · | 6 |
| 13 | ↳ Visitor in | · | ✓ | · | ✓ | ✓ | · | · | · | · | · | · | · | ✓ | ✓ | · | · | · | ✓ | · | · | · | 6 |
| 14 | ↳ Visitor out | · | ✓ | · | ✓ | ✓ | · | · | · | · | · | · | · | ✓ | ✓ | · | · | · | ✓ | · | · | · | 6 |
| 15 | Homework | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | · | · | · | · | 13 |
| 16 | ↳ Set homework | · | ✓ | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | · | · | · | · | 11 |
| 17 | ↳ Change homework | · | ✓ | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | · | · | · | · | 11 |
| 18 | ↳ Remove homework | · | ✓ | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | · | · | · | · | 11 |
| 19 | Marks | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | · | · | · | · | 14 |
| 20 | ↳ Type and change marks | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | · | · | · | · | 12 |
| 21 | Date sheet | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | · | · | · | · | 14 |
| 22 | Results (coming soon) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | · | · | · | · | · | · | · | · | · | · | · | · | · | 7 |
| 23 | My leave | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 20 |
| 24 | My leave: attach a document | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 20 |
| 25 | Approve leave (coming soon) | ✓ | ✓ | ✓ | ✓ | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | 4 |
| 26 | Leave notes | ✓ | ✓ | · | ✓ | · | ✓ | ✓ | ✓ | · | · | · | · | · | · | · | · | · | · | · | · | · | 6 |
| 27 | Staff (coming soon) | · | ✓ | · | ✓ | · | ✓ | · | ✓ | ✓ | · | · | ✓ | ✓ | ✓ | · | · | · | · | · | · | · | 8 |
| 28 | Gallery | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 21 |
| 29 | Fee reports | · | ✓ | ✓ | · | · | · | · | · | · | · | · | ✓ | · | · | · | · | · | · | · | · | · | 3 |
| 30 | Fee due report | ✓ | ✓ | ✓ | · | · | · | · | · | · | · | · | ✓ | · | · | · | · | · | · | · | · | · | 4 |
| 31 | Fee defaulter report | ✓ | ✓ | ✓ | · | · | · | · | · | · | · | · | ✓ | · | · | · | · | · | · | · | · | · | 4 |
| 32 | Accounts dashboard | · | ✓ | ✓ | · | · | · | · | · | · | · | · | ✓ | · | · | · | · | · | · | · | · | ✓ | 4 |
| 33 | Staff attendance (view only) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | ✓ | ✓ | · | · | · | · | · | · | · | 11 |
| 34 | Student class-wise report | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | ✓ | ✓ | · | · | · | · | · | · | · | 11 |
| 35 | Approve waive off and concession | ✓ | ✓ | ✓ | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | 3 |
| 36 | E-library | · | ✓ | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 18 |
| 37 | Games | · | ✓ | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 18 |
| 38 | Chat | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 21 |
| 39 | Make chat groups | ✓ | ✓ | ✓ | · | · | · | ✓ | ✓ | · | · | · | ✓ | · | · | · | · | · | · | · | · | · | 6 |
| 40 | Send files in chat | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 21 |
| 41 | Welcome | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 21 |
| 42 | Students enrolled | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 20 |
| 43 | Student attendance | ✓ | ✓ | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 18 |
| 44 | Staff attendance | ✓ | ✓ | ✓ | ✓ | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 18 |
| 45 | Quick services | · | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 19 |
| 46 | Registers today | · | ✓ | · | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 17 |
| 47 | Leave notes | ✓ | ✓ | · | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 18 |
| 48 | Appointments | ✓ | ✓ | · | ✓ | ✓ | · | · | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 17 |
| 49 | Leave to decide | ✓ | ✓ | · | ✓ | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 17 |
| 50 | Admissions | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 18 |
| 51 | My periods today | ✓ | ✓ | · | ✓ | · | ✓ | · | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 17 |
| 52 | My list | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 20 |
| 53 | Notice board | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 20 |
| 54 | Coming up | ✓ | ✓ | · | ✓ | ✓ | ✓ | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | 19 |
---

## 6. Points to confirm with the owner before applying

> **Answered 2026-12-13** — see §8 for the decisions applied.

1. **"Your choice" column is empty.** The choices are in "Today". Confirm this is what should be applied.
2. **"Same as …" cells on Attendance: students.** Principal = "same as administrator", Vice principal = "same as principal", Head of department = "same as coordinator". Administrator is **No**, Coordinator is **Yes**. But all three have **"Change a register already taken" = Yes**, which works only when the screen is Yes. Most likely meaning: **Yes** for all three.
3. **Quick services = No for Administrator and Teacher.** That hides the whole tile grid on Home, so the Teacher would reach Homework, Marks, Date sheet, Leave notes etc. only from More. Very likely a slip.
4. **Teacher: Notice board and Coming up cards = No**, while every other teaching role has them Yes.
5. **Cards marked Yes whose screen is No** (the card will not show, as the "How to fill" sheet says):
   - Administrator: Students enrolled, Student attendance, Admissions (Students and Attendance: students are No).
   - Director: Students enrolled (Students is No).
   - "Leave to decide" is Yes for 17 roles but only 4 roles have Approve leave. Showing other staff's leave to Librarian, Nurse, Security, Support staff etc. is probably not wanted.
   - Group E (Transport, Hostel, Security, Support, Store, Auditor) have almost every card Yes while the screens behind them are No. In practice they will see only Welcome, Quick services, My list, Notice board, Coming up.
6. **Marks and Homework for non-teachers.** Librarian, Counsellor, Lab assistant, Nurse, Office clerk and Receptionist get "Type and change marks" and "Set homework". Only Teacher and Class teacher are limited to their own classes; every other role sees **all classes**. So a Nurse or Receptionist would be able to type marks for every class. Confirm this is meant.
7. **Administrator** has Homework and Marks **screens** Yes but every action No (read only), and Students No. Unusual for an administrator — confirm.
8. **Director** has My leave = No (fine if the director is not on the staff list) and Make chat groups = Yes.

## 7. Rows the Excel does not have

The app and Settings → Permissions → Mobile app already have these, but the Excel has no row for them, so the owner has not decided:

| Screen | Ability | Note |
|---|---|---|
| My attendance | `attendance.own` | Own month by phone location (built). Probably all 21 roles. |
| Quiz | `quiz.view` (staff), `quiz.child` (parent) | Smart class module, "Coming soon" on the server. |

A new version of the Excel with these two rows would close the gap.

---

## 8. Final list after the owner's answers (2026-12-13)

Owner's answers applied on top of the Excel:

1. "Today" column is the choice.
2. Attendance: students = **Yes** for Administrator, Principal, Vice principal, Head of department.
3. Quick services = **Yes** for Administrator and Teacher.
4. Approve leave and the "Leave to decide" card: **only the roles / users given the `leave.approve` tick** (today: Administrator, Principal, Director, Vice principal).
5. Librarian, Counsellor, Lab assistant, Nurse, Office clerk, Receptionist: **no** Set / Change / Remove homework and **no** Type and change marks (the screens stay, read only).
6. **My attendance** for every role. **Quiz is not wanted** — to be taken off the app and the Mobile app permissions.

Points not answered (Administrator homework / marks read only, Director without My leave, Teacher without Notice board / Coming up cards) stay as the Excel has them.

Cards show only when their screen is also Yes, so cards whose screen is No are left out below. **Bold** = still to build.

### Administrator
- **Bottom bar:** Attendance: students, Attendance: staff, Timetable, Notices
- **Home tiles / More:** Appointments (write in an appointment; confirm, decline or mark as met), Homework, Marks, Date sheet, **Results**, My leave, My leave: attach a document, **Approve leave**, Leave notes, Gallery, My attendance
- **Reports and approvals:** Fee due report, Fee defaulter report, Staff attendance (view only), Student class-wise report, Approve waive off and concession
- **Chat:** Chat, Make chat groups, Send files in chat
- **Home screen cards:** Welcome, Student attendance, Staff attendance, Quick services, Leave notes, Appointments, Leave to decide, My periods today, My list, Notice board, Coming up

### Principal
- **Bottom bar:** Attendance: students (change a register already taken), Attendance: staff (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students (add student (tile)), Appointments (write in an appointment; confirm, decline or mark as met), Visitors (visitor in; visitor out), Homework (set homework; change homework; remove homework), Marks (type and change marks), Date sheet, **Results**, My leave, My leave: attach a document, **Approve leave**, Leave notes, **Staff**, Gallery, My attendance
- **Reports and approvals:** Fee reports, Fee due report, Fee defaulter report, Accounts dashboard, Staff attendance (view only), Student class-wise report, Approve waive off and concession
- **Smart class:** E-library, Games
- **Chat:** Chat, Make chat groups, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Staff attendance, Quick services, Registers today, Leave notes, Appointments, Leave to decide, Admissions, My periods today, My list, Notice board, Coming up

### Director
- **Bottom bar:** Attendance: staff, Timetable, Notices
- **Home tiles / More:** Homework, Marks, Date sheet, **Results**, **Approve leave**, Gallery, My attendance
- **Reports and approvals:** Fee reports, Fee due report, Fee defaulter report, Accounts dashboard, Staff attendance (view only), Student class-wise report, Approve waive off and concession
- **Chat:** Chat, Make chat groups, Send files in chat
- **Home screen cards:** Welcome, Staff attendance, Quick services, Leave to decide, Notice board

### Vice principal
- **Bottom bar:** Attendance: students (change a register already taken), Attendance: staff (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students, Visitors (visitor in; visitor out), Homework (set homework; change homework; remove homework), Marks (type and change marks), Date sheet, **Results**, My leave, My leave: attach a document, **Approve leave**, Leave notes, **Staff**, Gallery, My attendance
- **Reports and approvals:** Staff attendance (view only), Student class-wise report
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Staff attendance, Quick services, Registers today, Leave notes, Leave to decide, Admissions, My periods today, My list, Notice board, Coming up

### Coordinator
- **Bottom bar:** Attendance: students (change a register already taken), Attendance: staff, Timetable, Notices
- **Home tiles / More:** Students, Appointments (write in an appointment; confirm, decline or mark as met), Visitors (visitor in; visitor out), Marks (type and change marks), Date sheet, **Results**, My leave, My leave: attach a document, Gallery, My attendance
- **Reports and approvals:** Staff attendance (view only), Student class-wise report
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Quick services, Registers today, Appointments, Admissions, My list, Notice board, Coming up

### Head of department
- **Bottom bar:** Attendance: students (change a register already taken), Attendance: staff (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students (add student (tile)), Homework (set homework; change homework; remove homework), Marks (type and change marks), Date sheet, **Results**, My leave, My leave: attach a document, Leave notes, **Staff**, Gallery, My attendance
- **Reports and approvals:** Staff attendance (view only), Student class-wise report
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Staff attendance, Quick services, Registers today, Leave notes, My periods today, My list, Notice board, Coming up

### Teacher
- **Bottom bar:** Attendance: students (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students, Homework (set homework; change homework; remove homework), Marks (type and change marks), Date sheet, My leave, My leave: attach a document, Leave notes, Gallery, My attendance
- **Smart class:** E-library, Games
- **Chat:** Chat, Make chat groups, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Quick services, My list

### Class teacher
- **Bottom bar:** Attendance: students (change a register already taken), Attendance: staff (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students, Homework (set homework; change homework; remove homework), Marks (type and change marks), Date sheet, **Results**, My leave, My leave: attach a document, Leave notes, **Staff**, Gallery, My attendance
- **Reports and approvals:** Staff attendance (view only), Student class-wise report
- **Smart class:** E-library, Games
- **Chat:** Chat, Make chat groups, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Staff attendance, Quick services, Registers today, Leave notes, Admissions, My periods today, My list, Notice board, Coming up

### Librarian
- **Bottom bar:** Attendance: students (change a register already taken), Attendance: staff (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students, Homework, Marks, Date sheet, My leave, My leave: attach a document, **Staff**, Gallery, My attendance
- **Reports and approvals:** Staff attendance (view only), Student class-wise report
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Staff attendance, Quick services, Registers today, Admissions, My periods today, My list, Notice board, Coming up

### Counsellor
- **Bottom bar:** Attendance: students (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students, Homework, Marks, Date sheet, My leave, My leave: attach a document, Gallery, My attendance
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Quick services, Registers today, Admissions, My periods today, My list, Notice board, Coming up

### Lab assistant
- **Bottom bar:** Attendance: students (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students, Homework, Marks, Date sheet, My leave, My leave: attach a document, Gallery, My attendance
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Quick services, Registers today, Admissions, My periods today, My list, Notice board, Coming up

### Accountant
- **Bottom bar:** Attendance: students (change a register already taken), Attendance: staff (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students, My leave, My leave: attach a document, **Staff**, Gallery, My attendance
- **Reports and approvals:** Fee reports, Fee due report, Fee defaulter report, Accounts dashboard, Staff attendance (view only), Student class-wise report
- **Smart class:** E-library, Games
- **Chat:** Chat, Make chat groups, Send files in chat
- **Home screen cards:** Welcome, Quick services, My list, Notice board, Coming up

### Office clerk
- **Bottom bar:** Attendance: students (change a register already taken), Attendance: staff (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students, Visitors (visitor in; visitor out), Homework, Marks, Date sheet, My leave, My leave: attach a document, **Staff**, Gallery, My attendance
- **Reports and approvals:** Staff attendance (view only), Student class-wise report
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Staff attendance, Quick services, Registers today, Admissions, My periods today, My list, Notice board, Coming up

### Receptionist
- **Bottom bar:** Attendance: students (change a register already taken), Attendance: staff (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students, Appointments (write in an appointment; confirm, decline or mark as met), Visitors (visitor in; visitor out), Homework, Marks, Date sheet, My leave, My leave: attach a document, **Staff**, Gallery, My attendance
- **Reports and approvals:** Staff attendance (view only), Student class-wise report
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Staff attendance, Quick services, Registers today, Appointments, Admissions, My periods today, My list, Notice board, Coming up

### Transport in-charge
- **Bottom bar:** Notices
- **Home tiles / More:** My leave, My leave: attach a document, Gallery, My attendance
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Quick services, My list, Notice board, Coming up

### Hostel warden
- **Bottom bar:** Notices
- **Home tiles / More:** My leave, My leave: attach a document, Gallery, My attendance
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Quick services, My list, Notice board, Coming up

### Nurse
- **Bottom bar:** Attendance: students (change a register already taken), Timetable, Notices
- **Home tiles / More:** Students, Homework, Marks, Date sheet, My leave, My leave: attach a document, Gallery, My attendance
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Students enrolled, Student attendance, Quick services, Registers today, Admissions, My periods today, My list, Notice board, Coming up

### Security
- **Bottom bar:** Notices
- **Home tiles / More:** Visitors (visitor in; visitor out), My leave, My leave: attach a document, Gallery, My attendance
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Quick services, My list, Notice board, Coming up

### Support staff
- **Bottom bar:** Notices
- **Home tiles / More:** My leave, My leave: attach a document, Gallery, My attendance
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Quick services, My list, Notice board, Coming up

### Store keeper
- **Bottom bar:** Notices
- **Home tiles / More:** My leave, My leave: attach a document, Gallery, My attendance
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Quick services, My list, Notice board, Coming up

### Auditor
- **Bottom bar:** Notices
- **Home tiles / More:** My leave, My leave: attach a document, Gallery, My attendance
- **Reports and approvals:** Accounts dashboard
- **Smart class:** E-library, Games
- **Chat:** Chat, Send files in chat
- **Home screen cards:** Welcome, Quick services, My list, Notice board, Coming up

---

## 9. Work list for the mobile app (after the owner's answers)

### 9.1 Screens to build (new)

| # | Screen | Roles | Server work |
|---|---|---|---|
| 1 | **Staff** (directory, MA-27) | Principal, Vice principal, Head of department, Class teacher, Librarian, Accountant, Office clerk, Receptionist (8) | None — `GET /staff`, `/staff/{staff}` ready |
| 2 | **Results** (staff, MA-24) | Administrator, Principal, Director, Vice principal, Coordinator, Head of department, Class teacher (7) | None — `GET /results…` ready |
| 3 | **Approve leave** (MA-20) | Whoever holds `leave.approve` — today Administrator, Principal, Director, Vice principal (4) | A pending-leave list for `leave.approve` holders (today the list needs `leave.manage` and sits under `leave.apply`) |

### 9.2 Changes to existing screens and settings

| # | Change |
|---|---|
| 4 | **Quiz removed**: take the Quiz tile off Smart class (staff + parent) and the Quiz rows off Settings → Permissions → Mobile app. |
| 5 | **"Leave to decide" card** follows `leave.approve`: shown only to a user who can approve leave. |
| 6 | **Role defaults** set as §8: the ticks for every role on the Mobile app tab (a migration / update SQL, since live is update-only), including Attendance: students for Administrator, Principal, Vice principal, HOD; Quick services for Administrator and Teacher; My attendance for every role; no homework / marks write for Librarian, Counsellor, Lab assistant, Nurse, Office clerk, Receptionist. |
| 7 | **Read-only Homework and Marks**: check the screens work with the view tick alone (no add / edit buttons, no typing) — needed for Administrator, Director and the six roles in row 6. |
