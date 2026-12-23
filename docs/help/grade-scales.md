---
module: M11
title: Grade scales — lists of grades, with or without percentages
roles: [super_admin, admin, principal]
abilities: [exams.grades]
screens:
  - /exams/grades
keywords:
  - grade scale
  - grading
  - A1 A2 B1
  - grade point
  - marks to grade
  - percent from
  - total grade
  - new version
audience: office, principal
---

# Grade scales

## What this screen is for

**Exams → Grade scales** keeps the lists of grades the school uses, for
example:

- **A1 – E (8 grades)**: A1 from 91%, A2 from 81% … E from 0;
- **A – C**: A from 62% (31 of 50), B from 32%, C from 0;
- **Words**: Excellent, Good, Needs work (no percentages).

A list is not tied to Scholastic or Co-scholastic. Each subject picks its list
on **Settings → Subjects → Grade scale**.

## Adding grades

The form on the left adds one grade at a time, as in the old ERP:

| Box | What it means |
|---|---|
| Scale | The list it goes in, or **New list…** with a name |
| Grade | What the report card prints: A1, B, Good |
| Percent from | Where the grade starts. *Percent to* is filled in from the next grade |
| Grade point | Where the scheme has one: 10, 9 |
| Description | The words beside it: Outstanding |
| Not passed | A result on this grade has not passed |

- Fill **Percent from** for **every** grade, so marks turn into grades, or leave
  it empty for **every** grade, so the grades are only picked. Some with and some
  without is refused.
- With percentages, the lowest grade starts at **0**, so every total has a grade.
- A percentage is not rounded first: **90.5% is below a grade that starts at 91**.
- **Start from a ready list** gives you a finished list to change.

## Used for the total

One list with percentages is **Used for the total**. It grades the total and
percentage on report cards, and a Number subject that has no list of its own.

## How subjects use it

On **Settings → Subjects** each subject is:

- **Number**: the report card prints the marks; or
- **Grade**: the report card prints a grade. In marks entry the teacher types
  marks (**45**), a grade (**A**) or a percentage (**62%**); **AB** is absent.
  Marks turn into the grade they reach when the list has percentages. A Grade
  subject is not added to the total and does not decide pass or fail.

## Versions

A list keeps every version it has had. The version in force on an exam's
**first day** grades that exam.

- As soon as anyone is graded on a version it becomes **read-only**.
- When the grades change, start a **new version from a date** (Settings on the
  list). Earlier exams keep theirs.
- A version nobody has been graded on can be removed.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "Marks below 62 % get no grade yet…" | The lowest grade does not start at 0 | Add a grade from 0 |
| "Two grades start at the same percentage." | Two rows overlap | Give each its own Percent from |
| "Grades have been given on this version…" | It is in use | Start a new version from a date |
| Marks typed for a Grade subject stay as marks | Its list has no percentages | Fill Percent from on the list, or type the grade |
| No total grade on report cards | No list is used for the total | Switch **Used for the total** on a list with percentages |
| Marks entry says no grade scale applies | The subject has no list | Pick one on Settings → Subjects |
