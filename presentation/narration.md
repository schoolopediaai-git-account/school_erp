# Narration script
Voice: Microsoft Neerja (en-IN neural). One paragraph per slide; the MP3s in `audio/` were generated from this text.

## Slide 01 · cover

Welcome to Schoolopedia School ERP. This is one application for the whole school: admissions to marksheets, attendance to payroll, and it works on a desktop, a tablet, and a phone. In the next few minutes we will look at what is already running on the live server, what is being finished right now, and what is coming next.

## Slide 02 · what we are building

Schoolopedia is a single school management system that replaces a dozen registers, spreadsheets and phone calls. It is built for how an Indian affiliated school actually runs. The board, CBSE or ICSE, is a setting, not a rewrite. Every screen is checked on a phone, a tablet and a desktop before it ships. And the screens and the mobile API share the same rules, so a teacher or parent app can be added later without touching the school's data. Today, more than thirty screens are live, nine modules are in daily-use shape, and twenty-one roles come with page-level permissions.

## Slide 03 · status board

Here is an honest status board. Everything in the first column can be opened on the demo server right now: dashboard, students and admission, classes and subjects, attendance for students and staff, reports, the timetable and its auto-generator, exams and marks entry, the staff directory, leave, notices, and roles and permissions. The middle column is being finished now, including exam schedules, seat plans and the mobile API. The last column is the roadmap, in phase order, starting with fees and accounts.

## Slide 04 · dashboard

This is the dashboard, the first thing the principal sees in the morning. It opens with a one-sentence briefing: how many sections still have to mark attendance, how many families are behind on fees, and what is late on your own to-do list. Four live figures sit below it. The session switch in the header lets an accountant open last year without moving a teacher who is marking today. The bell counts new notices, and dark mode and text size are each person's own choice.

## Slide 05 · students

Students and admission. The register shows every student for the session, with a photograph on every row, and search and filters by name, admission number, class, section and status. The admission form has eight steps and carries every field CBSE and ICSE ask for: APAAR and PEN, board registration, category, CWSN and UDID, RTE, single girl child, parents and guardian, previous school and transfer certificate, medical, transport and concession. Documents go into a private vault with a fifteen-document checklist, and admission numbers are issued by the system in one series, even when two clerks admit at the same time.

## Slide 06 · academics

Classes, sections and subjects are the masters everything else is built on. Set them once a year, and every screen agrees on them. A section belongs to the school and can be run by many classes, with seats per section, so admission only offers the sections that class actually runs. Subjects carry board codes and per-class marks overrides. Optional subjects are recorded per student, academic sessions have a school default, and class teachers and subject teachers are assigned per session.

## Slide 07 · attendance

Attendance is the most used screen in the school, so it is designed to be fast. Everybody starts present; the teacher taps only who is not, and every change saves itself. The day's list shows all forty sections and their state, so the office sees at a glance who has not marked yet. Staff attendance records on-duty status with optional in and out times. Reports include the monthly register, the defaulter list and date ranges, with a CSV export. Holidays are declared once and respected everywhere. And it all works on a phone, which is where a class teacher actually marks it.

## Slide 08 · timetable

The timetable is drafted by the system. Bell timings, rooms, periods per subject and teacher availability go in, and a clash-free draft comes out, which the school then adjusts by hand. The generator checks readiness, places the hardest classes first, and reports every clash, whether it is a teacher, a room or a section. Teacher load shows daily and weekly ceilings and each teacher's week at a glance. Routines are versioned: a changed timetable starts from a date, and the old one is kept, never overwritten.

## Slide 09 · exams

Examination. Exams are set per session with dates, and the schedule refuses a clash. Marks distribution splits each paper into theory, practical and internal, following the board profile. Marks entry is keyboard-first: type a mark, press Enter, and move to the next student. Every row saves by itself, so a teacher can stop and resume. The progress bar shows how many subject lists have been submitted. Next in this module: seat plans, marks lock with a change log, results and board-shaped marksheets.

## Slide 10 · staff

Staff directory and leave. The staff record is shaped to what CBSE and CISCE affiliation inspections ask for: designation and department, TET and CTET, UDISE plus teacher code, in-service training hours, PF, ESI and bank details. The personal file holds nineteen document types with expiry, so police verification and medical fitness are flagged before an inspection notices. Leave types, allocations and balances are per staff per session, with an approval queue that enforces the balance. Every staff member is a login with a role, so a teacher sees teacher screens and nothing else.

## Slide 11 · communication

Notices, roles and permissions. The notice board publishes to everyone or targets a role or a class, with an expiry date; the bell and the dashboard pick it up. Permissions are page-level: tick which pages a role may open, and the menu, the page and the mobile API all obey the same list. School details hold the logo, the affiliation number and the board, which then drives exams and certificates. Master lists, holidays, bell timings and rooms are all editable by the office, without a developer.

## Slide 12 · roadmap

Now, the road ahead, in phase order. Fees come first, because that is where a school's money is: fee structures, discounts and fines, collection and receipts, online payment and UPI with automatic reconciliation, dues and defaulter aging, and accounts with a day book and ledger. Alongside come homework, lesson plans and the year-end promotion. Phase five brings results, marksheets and report cards in the school's own layout, certificates and ID cards, online exams, and board exports. Phase six covers payroll, library, inventory, transport and hostel. Phases seven and eight bring SMS, WhatsApp and push, the parent and student portal, chat, the public website, online admission, and the Android and iOS app.

## Slide 13 · highlights

Why this, and not the old kind of ERP? These features come from a study of a school ERP in daily use. Already built: the timetable auto-generator, the private document vault, page-level permissions, a mobile-ready API, and in-app help on every screen. Scheduled with their modules: UPI with auto-reconciliation, WhatsApp fee reminders, receipts that never change, a report card designer, a field-level audit trail, UDISE plus and APAAR export, and a parent app for every child in the family.

## Slide 14 · further ahead

Looking further ahead. Bus live tracking puts every bus on a map: a parent sees where it is and gets an alert near their stop. An AI teacher assistant answers quick questions, like how to lock marks for a class or who was absent this week, using the school's own help content and records, and only shows what that teacher is allowed to see. A native Android and iOS app for teachers and parents. Smart ID card attendance: a child taps the card at the gate, attendance is marked that second, and the parent gets a notification on their phone. Plus at-risk student alerts and role-wise custom dashboards.

## Slide 15 · under the hood

A few decisions under the hood protect the school's data. Nothing financial is ever overwritten; entries are added, never edited, so every balance can be explained. Receipt and admission numbers are issued centrally, so two counters can never produce the same number. Old records keep their old rules: changing this year's fee or grading scheme never changes last year's receipt or marksheet. Documents are private by default, and Aadhaar and PAN are masked. The board is a profile, not code. And every screen is tested on a phone, a tablet and a desktop before it is called done.

## Slide 16 · demo + CTA

In the live demo we will walk through the dashboard, admit a student, mark attendance on a phone, generate a timetable, enter marks with the keyboard, open a staff file and approve a leave, publish a notice, and change a role's permissions. Ready to bring Schoolopedia to your school? Book a free demo for your office and teachers. Set-up, data migration and training are part of the package. Call or WhatsApp us on nine two five one five, zero six one five nine. Thank you.
