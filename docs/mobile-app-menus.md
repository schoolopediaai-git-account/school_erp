# Mobile app menus — teacher and parent

Which ERP pages belong in the mobile app, and which stay on the web.
Checked against the web menu (`app/Support/Navigation/Menu.php`), the API
(`routes/api.php`, `docs/api.md`) and the Flutter app (`school_mobile_app/lib/features`) on 2026-10-12.

**Rule of thumb:** the app is for *quick daily work and reading* — mark, check, read, reply.
Setup, bulk work, printing, money entry and long forms stay on the web.

Status column:

- **Ready** — API exists and the app already has a screen
- **API ready** — API exists, app screen still to build
- **API needed** — no `/api/v1` endpoint yet

---

## 1. Teacher app

### Bottom bar (5 tabs)

| Tab | What it does | Status |
|---|---|---|
| Home | Today: my periods, attendance still to mark, homework to check, new notices | Ready (`/dashboard`) |
| Attendance | Mark my section's attendance for today; see past days | Ready (`/attendance/section`) |
| Homework | Set homework to a section I teach, with photo; see who has done it | Ready (`/homework`) |
| Notices | Read the notice board | Ready (`/notices`) |
| More | Everything below | — |

### More menu

| Menu | What it does | Status |
|---|---|---|
| My timetable | My periods for the week | Ready (`/timetable/mine`) |
| My students | Students of my class: photo, details, parent's phone (tap to call) | Ready (`/students`) |
| Leave | Apply for leave, my balance, cancel a request | Ready (`/leave/requests`) |
| Payslips | My payslips, download PDF | API ready (`/payslips`) |
| Library | Books I have taken; search books | API ready (`/library/my-issues`, `/library/books`) |
| Late books of my class | Students of my class holding books past the due date | API needed |
| Notifications | All alerts in one list | Ready (`/notifications`) |
| My profile | Name, mobile, photo, password, theme | Ready (`/me/profile`) |

### Extra for principal / admin (shown only if the role has the permission)

| Menu | What it does | Status |
|---|---|---|
| Staff attendance | Mark staff attendance | API ready (`/attendance/staff`) |
| Leave requests | Approve or reject staff leave | API ready (`/leave/requests/{id}/approve`) |
| Staff directory | Staff list, tap to call | Ready (`/staff`) |
| Fee collection today | Read only: today's collection and dues total | API needed |
| Accounts summary | Read only: income, expenses, bank and cash balance | API ready (`/accounts/summary`) |
| Low stock | Read only: store items running out | API ready (`/inventory/stock/low`) |
| Transfer certificates | See TC list, open PDF | API ready (`/transfer-certificates`) |

---

## 2. Parent app

A parent with more than one child picks the child at the top of every screen
(child switcher); every page shows only their own children (`ParentScope`).

### Bottom bar (5 tabs)

| Tab | What it does | Status |
|---|---|---|
| Home | Child's today: present/absent, homework due, new notices, fee due | Ready (`/dashboard`, parent sections) |
| Attendance | Child's month calendar, present % | API ready (`/attendance/calendar`) |
| Homework | Today's and past homework; mark as done | Ready (`/homework`) |
| Notices | Notices sent to me or my child's class | Ready (`/notices`) |
| More | Everything below | — |

### More menu

| Menu | What it does | Status |
|---|---|---|
| My child | Child's profile, photo, class, subjects | Ready (`/students/{id}`) |
| Timetable | Child's class timetable | API ready (`/timetable/section`) |
| Exams | Exam list and date sheet | Ready (`/exams`) |
| Results | Marks and report card PDF | Ready (`/results`) |
| Fees | Dues, paid receipts (download PDF) | API needed |
| Library | Books my child has taken, due dates | API ready (`/library/my-issues`) |
| Leave for child | Send a leave note for the child to the class teacher | API needed |
| Holidays | School holiday list | API needed |
| Notifications | All alerts in one list | Ready (`/notifications`) |
| My profile | Name, mobile, photo, password | Ready (`/me/profile`) |

**Note:** a new parent login gets only *Students, Homework, Notices* and the
parent dashboard by default (`Abilities.php`, `'parent'`). Attendance, timetable,
exams and results show only after the school turns them on in
**Settings → Permissions** for the Parent role. If the app should show them from
day one, add those abilities to the parent default.

---

## 3. Keep on the web only

Not suitable for a phone — too many columns, bulk work, printing, or setup done once a year.

| Area | Pages |
|---|---|
| Setup | Classes, Sections, Subjects, Class teachers, Optional subjects, Timetable setup, Bell timings, Rooms, Academic sessions, Board rules, Master lists, School details |
| Students office | Add/edit student (long form), Incomplete data, Photographs, Promotion, Export to Excel, Parent logins, Character certificates |
| Admissions | Applications, Scan paper forms, Admission settings, Enquiries, Enquiry report |
| Exams setup | Marks distribution, Exam subjects, Grade scales, Seat plan, Admit cards, Marks register, all consolidated sheets, Report layouts / rules / notes, Toolsheets, UDISE+ |
| Printing | Student and staff ID cards, TC printing, report card printing |
| Fees office | Fee setup, Collect fees, Concessions, RTE claims |
| Accounts | All entry pages, vendors, bank, budgets, ledgers, year-end, all reports |
| Payroll | Salary sheets, deductions, advances, PF/ESI/PT/TDS, salary setup |
| Store | Stock in / out, sell to student, returns, stock count, orders, setup |
| Library desk | Give / take back books, members, library setup |
| Front desk | Visitor book, complaints desk |
| Admin | Roles, Permissions, Licence, Activity log, Bot training, Content, Theme for everyone |

---

## 4. Suggested build order

1. **Finish what has API but no screen:** Payslips, Library (teacher); Attendance calendar, Timetable, Library (parent).
2. **New APIs most asked for by parents:** Fees (dues + receipts), Leave note for child, Holidays.
3. **Principal extras:** Fee collection today, then the read-only accounts and store cards.
