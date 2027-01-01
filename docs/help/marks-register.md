---
module: M11
title: Marks register — a whole class's marks in every subject, one part at a time
roles: [teacher, class_teacher, head_of_department, vice_principal, principal, admin]
abilities: [exam.marks.register, exam.marks.all, exam.marks.reopen]
screens:
  - /exams/register
  - /exams/register/summary
  - /exams/register/log
keywords:
  - marks register
  - enter marks for the whole class
  - all subjects at once
  - periodic test marks
  - notebook marks
  - subject enrichment
  - co-scholastic grades
  - marks not entered
  - who entered the marks
  - marks log
audience: class teachers, office, exam in-charge
---

# Marks register

**Examination → Marks register.** It holds the same marks as
[Marks entry](marks-entry.md), laid out the other way round. Marks entry
shows one subject with its parts across. The register shows one part of the
result, such as *Periodic Test 1* or *Term 1*, with **every subject across** and
the section's students down. A class teacher can type a whole class from the
subject teachers' award lists on one page.

Whatever you type on one screen shows on the other.

The register has three tabs: **Register**, **Summary** and **Log**.

## 1. Register — typing the marks

Pick the **Exam**, the **Class**, the **Section** and **Marks of** (the part of
the result). The grid opens once all four are chosen. *Loading the marks…* shows
while a new choice opens. Changing the exam keeps the same *Marks of* when the
new exam has a part of that name.

| Column | What it is |
|---|---|
| Roll no · Name · Adm no | The section's students, by roll number. Roll no and name stay in view while you scroll across |
| Attendance | Days present / days marked this session, from the daily attendance register. You don't type it here |
| One column per subject | What the subject is out of in this part — *English out of 10* — or **Grade** for a graded subject |

- **Graded subjects** (Art, Value Education, life skills…) have one grade an
  exam, so they show with the class's **largest** part, such as *Term 1* or
  *Annual exam*. The *Marks of* list says **with grades** next to that part.
- A part marked **worked out** is brought in from earlier tests (set on
  Marks distribution: *from other exams*, *best of*). Each subject opens as
  a group: a box for each test (*PT-1 out of 10*, *PT-2 out of 80*…), that
  test's mark scaled to the part (**→**), **Best of N** (the best N scaled
  marks added) and the part itself. Type in a test's box — it is saved into
  that test, with the test's own rules — and the scaled marks, Best of N and
  the part change as soon as it is saved. Those worked-out columns can't be
  typed. Classes IX–X's **PT** under *All* is set up this way: best 2 of
  PT-1, PT-2 and PT-3.
- A student who doesn't take an optional subject shows **—** in that column.
- **Views**: **All** shows every column. A tab per subject category (for
  example *Scholastic*, *Co-scholastic*, *Life skills*) shows only those
  subjects, and **Subject** narrows the grid to one. Switching views never
  loses what you typed.
- Classes XI–XII: **Stream** narrows the list to one stream.
- **Students**: shown when someone of the section has left. Pick *LWTC* or
  *Transferred* to see their marks. They can't be changed.
- **Attendance**, **Number marks** and **Grade marks** show only those columns.
- **Copy**, **Excel**, **CSV** and **Print / PDF** take what is on the screen:
  the columns shown and the students found. For a PDF, choose *Save as PDF* in
  the print box.

### Periodic test marks, class by class

How a class's PT opens depends on its Exam setup:

| Set up as | Register shows |
|---|---|
| PT as a part with its own marks (often I–VIII) | One box per subject |
| PT **From earlier tests**, best 2 of 3 (often IX–X) | Per subject: PT-1, PT-2 and PT-3 boxes, each scaled, then Best of 2 and PT |
| Theory and Practical only (often XI–XII) | No PT |

### Typing

| To | Do |
|---|---|
| Go to the next student | **Enter** (or ↓). At the last student, Enter goes to the top of the next subject |
| Go back up | ↑ |
| Mark absent | Type **A**. It shows *AB* |
| Give half marks | **32.5** |
| Give a grade | Type it in upper or lower case, as on the scale |
| Clear a mark | Empty the box |
| Copy from Excel | Copy a block, click the first box, paste. It fills down and across |
| Find a student | **Find a student**: name, roll number or admission number |
| See who is left | Tick **Only students with a box empty** |

Every changed row **saves by itself** a moment after you stop typing. The bar
at the bottom says *Waiting… / Saving… / Saved 10:42*. If the internet drops,
your marks stay on screen and **Retry** sends them.

A wrong box turns **red**, says why, and is **not saved** until you fix it.
Examples are *11* in a box out of 10, *7x*, or a grade that isn't on the
scale. The rest of the class still saves.

### Locked subjects

A subject **submitted** on Marks entry shows a lock in its heading, and its
boxes can't be typed in. To change a mark, ask the principal or a head to
**Reopen** that list on Marks entry.

When the whole exam's marks entry is **closed**, or the year is closed, the
register is read-only.

### Who sees what

Teachers see only the subjects and sections they teach, as the office has
set them on *Timetable setup → Subject teachers* — and the class teacher sees
every subject of their own section. Anyone allowed *Enter marks
for every class* sees every subject.

## 2. Summary — who is behind

One line per class and per part of the exam, with a chip for each section:
*A · 3 left* means three students still have at least one box empty in that
part, and *B · done* means every box is filled. Click a chip to see the
students and the subjects they're missing. **Open in register** opens that
section and part.

## 3. Log — who typed what

- **Entries**: every mark and grade in the exam, when it was first entered, who
  typed it last, and when it last changed. Latest first. To see who typed each
  value before that, look at **Changes**.
- **Changes**: every mark or grade changed or cleared after it had a value
  (old → new), and every submit, reopen and close with its reason.

Narrow the log with Class, Section, Part and Subject. Nobody can edit or
delete the log.

## Worth knowing

- **Marks register** is its own permission (System → Permissions). **Edit**
  lets a person type, and without it the register is read-only. A role that
  already had Marks entry was given the register the same way.
- What a box accepts, what locks a subject, and the change log are exactly
  the same as on Marks entry.
- The old ERP accepted anything in a box, such as *ML* or *20/ML*. This one
  takes marks, **A** for absent, or a grade.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| No class in the list | You aren't named as the teacher of any subject in this exam | Ask the office to add you on Timetable setup → Subject teachers |
| *Marks of* is empty | The class's marks distribution isn't set for this exam | The office sets it on Exams → Marks distribution |
| "This box is out of 10." | The number is more than the part allows | Correct it |
| "Type marks like 32 or 32.5, or A for absent." | Letters or symbols in a marks box | Type a number, or A |
| "Type one of A1, A2, …, or AB for absent." | A grade that isn't on the scale | Type a grade from the scale |
| A subject is missing, with a note about grade scales | No grade scale covers that graded subject in this class | The admin sets one up on Examination → Grade scales |
| Lock in a subject's heading | That list was submitted on Marks entry | Ask the principal to Reopen it there |
| "Marks entry for … was closed on …" | The whole exam is closed | Ask the principal to open it again on Marks entry |
