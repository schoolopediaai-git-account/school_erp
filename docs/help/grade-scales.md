---
module: M11
title: Grade scales — the grades a subject can get, versioned by date
roles: [super_admin, admin, principal]
abilities: [exams.grades]
screens:
  - /exams/grades
keywords:
  - grade scale
  - grading
  - A1 A2 B1
  - grade point
  - co-scholastic grades
  - marks to grade
  - needs improvement
  - new version
  - circular
audience: office, principal
---

# Grade scales

## What this screen is for

**Examination → Grade scales** holds the grades a subject can get. A school
usually has a few scales:

- a **scholastic** scale, where marks are turned into a grade — A1 from 91%,
  A2 from 81%, and so on;
- a **co-scholastic** scale, where the teacher gives the grade directly — A, B, C;
- perhaps a descriptive one for the youngest classes.

Subjects set to **Grade** on Subjects are graded on a scale directly. Subjects
set to **Marks → grade** are marked, and the total is shown as a grade.

## Adding a scale

**Add scale**, then either:

- **start from a template** — your board's are listed first. Templates are the
  common reading of each scheme, **not a verified rule**: check every grade
  against your board's current circular before you use the scale; or
- **start from nothing** — give it a name and choose whether marks are turned
  into a grade or the grade is given directly.

## Grades

Each row is one grade:

| Box | What it means |
|---|---|
| Grade | What the report card prints — A1, B, Good |
| From % | Marks scales only: the grade runs from here up to the next grade |
| Grade point | Where the scheme has one — 10, 9 |
| Remark | The words beside it — Outstanding |
| Not passed | A result on this grade has not passed — *needs improvement* |

- The lowest grade of a marks scale starts at **0**, so every total has a grade.
- A percentage is not rounded first: **90.5% is below a grade that starts at 91**.
- **Reference** is the circular or decision the grades follow. Fill it in.

## Where a scale applies

Tick the **subject categories** and the **classes** it grades. Nothing ticked
means everywhere. When two scales could grade a subject, the more particular one
wins: category and class, then class, then category, then everywhere. A subject shown as
a grade from marks only uses a marks scale.

## Versions

A scale keeps every version it has had. The version in force on an exam's
**first day** grades that exam.

- As soon as anyone is graded on a version it becomes **read-only** (*in use*).
- When the board changes its grades, **Start new version** from the day the
  change applies. It starts as a copy; change its grades and save. Exams from
  that day use it; earlier exams — and their marksheets — keep theirs.
- A version nobody has been graded on can be removed.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "The lowest grade has to start at 0%…" | Some totals would have no grade | Set the bottom grade's *From %* to 0 |
| "Two grades start at the same percentage." | Two rows overlap | Give each its own starting percentage |
| "Grades have been given on this version…" | It is in use | Start a new version from a date |
| "Exams from that day have already been graded…" | The new version would take grades away from the old one | Start it after those exams |
| Marks entry says no grade scale applies | No scale covers that subject and class | Tick its subject category or class on a scale |
