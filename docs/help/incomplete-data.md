---
module: M03
title: Incomplete data — the details student records still lack
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, class_teacher, clerk, receptionist, accountant, librarian]
abilities: [students.incomplete, students.incomplete:edit]
screens:
  - /students/incomplete
  - /students/incomplete/students
keywords:
  - incomplete data
  - missing data
  - missing details
  - blank
  - blood group
  - aadhaar
  - apaar
  - pen
  - udise
  - photo missing
  - roll number missing
  - house
  - fill in
audience: office, principal, class teacher
---

# Incomplete data

**Students → Incomplete data** shows which details are missing from student
records, class by class, for the session you are working in — and lets you
fill them in without opening each record.

## Read the table

- Each **row** is a detail: date of birth, gender, blood group, religion,
  category, Aadhaar, PEN, APAAR ID, father's mobile, mother's mobile, parent
  email, photograph, permanent address + PIN, roll number and house.
- Each **column** is a class. The number is how many students in that class
  do not have that detail. **On roll** at the top is how many students the
  class has, so every number reads against the class size.
- **Total** adds the row up; **Complete** means nobody is missing it.
  **Gaps in all** at the bottom adds up every missing detail of a class.
- Pick a **Class**, and then a **Section**, to count only those students.

Only students **on the roll** are counted: enrolled this session and active.
A student who has left with a TC, is marked inactive, or has been removed
from the register is not counted.

## Fill in a missing detail

1. Click a number. The students missing that detail open, with a box for it
   in each row.
2. Type or pick the value. It saves **on its own** — text when you move to
   the next box (Tab), a list or a date as soon as you pick it. There is no
   Save button.
3. The row turns **green** with **Saved**. It stays on the list until you
   open the page again, so nothing moves while you work down the class.

Use **Detail**, **Class** and **Section** at the top to move to another list
without going back. **Search** finds a student by name or admission number.

The same checks as the admission form apply: Aadhaar is 12 digits, a mobile
number is 10 digits starting with 6–9, a PIN is 6 digits, a date of birth
cannot be in the future. A value that fails stays in its box with the reason
under it, and nothing is saved.

- **Father's / mother's mobile** and **parent email** belong to the family:
  filling them in for one child fills them in for every brother and sister.
  Parent email is saved on the father's record, or the mother's when there is
  no father. A student with no father (or mother) on record shows **Add on
  Parents** instead of a box — a parent is added with their name first.
- **Permanent address + PIN** has two boxes; each saves on its own.
- **Roll no** and **House** are for this session only. A closed session's
  list can be read but not changed.
- **Photograph**: choose an image (up to 4 MB). It is stored as the
  student's photograph straight away.
- **Aadhaar** is shown masked (last four digits) once saved.

## Who can do this

- **View** on *Incomplete data* (Settings → Permissions) shows the page.
  The office, the heads and class teachers have it to begin with.
- **Edit** on *Incomplete data* is needed to fill anything in. Admin and
  principal have it to begin with; give it to a clerk on Settings →
  Permissions.
- A teacher sees only the classes and sections they teach.
- Parents never see this page.

**Export to Excel** (with *Export students to Excel*) downloads the students
on the list with all their details, Aadhaar masked.
