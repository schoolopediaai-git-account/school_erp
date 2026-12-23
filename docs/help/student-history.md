---
module: M03
title: Student history — one student's every year in the school
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, class_teacher, teacher, librarian, accountant, clerk, receptionist]
abilities: [students.history]
screens:
  - /students/history
  - /students/history/{id}/print
keywords:
  - student history
  - history of a student
  - old student
  - previous years
  - past years
  - year by year
  - promotion history
  - which class last year
  - old marksheet
  - previous marksheet
  - old result
  - old fees
  - previous year fees
  - left student
  - tc student record
  - lwtc student record
  - student record all years
  - purana record
  - pichle saal
audience: office, principal, teachers
---

# Student history

**Academics → Student history** shows one student's whole time in the school,
a year at a time: which class they were in, whether they were promoted, their
results, their fees, their attendance and any certificate issued to them.
Nothing can be changed here — it is for reading and printing.

## Find a student

1. Go to **Academics → Student history**.
2. In **Student**, type at least two letters of the name, the admission
   number, or the Parent ID.
3. Students of **every year** are listed — those who took a TC or left
   without a TC too. Each row shows the class and year they were last in.
4. Press the student's row to open their history.

To look at someone else, press **Find another student** at the top.

## What each year shows

The summary at the top gives the date they joined and the class they joined
in, the class they are in now, how many years they have been in the school,
and the fees still due from all years together.

Below it, there is one block for each year, newest first:

- **Heading** — the year, class and section, roll number, and the change from
  the year before (for example *VI → VII*). The label on the right says what
  happened: *Promoted to …*, *Same class again*, *Left with TC …*, *Left
  without TC (LWTC)*, *Passed out* or *Studying*.
- **Results** — every result made for the student that year, with marks,
  percentage, grade and outcome. **Print** opens the report card. <!-- step-ability: exams.results -->
- **Attendance** — the percentage, and how many of the marked days they were
  present and absent.
- **Fees** — billed, carried from the previous year, late fee, concession or
  waived, paid, moved to the next year, and what is still due. Every receipt of
  the year is listed; **Print** prints it again. <!-- step-ability: fees.collect -->
- **Certificates** — any transfer certificate or character certificate issued
  that year. **Print** prints it again. <!-- step-ability: students.tc -->

## Print the whole history

1. Open the student's history.
2. Press **Print** at the top. The history opens as a print page in a new tab.
3. Pick the paper and press **Print**, **Download PDF** or **Download Excel**.

## Things that go wrong

- **"This student is not in your class."** — a teacher sees only students who
  were, in some year, in a class they were class teacher of that year.
- **Nobody matches** — type at least two letters. A student who was removed
  from Students is not listed.
- **I can't see Print beside a result, receipt or certificate** — printing
  each of them needs that page's own permission (Results, Collect fees,
  Transfer certificates, Character certificates).
- **I can't see Student history at all** — it is given on **System →
  Permissions** as *Student history*.
