---
module: M04
title: Subjects — what the school teaches, marks or grade, and what it takes to pass
roles: [super_admin, admin, principal, coordinator]
abilities: [subjects.manage, subjects.result]
screens:
  - /settings/subjects
keywords:
  - subject
  - theory
  - practical
  - pass marks
  - pass percentage
  - grade
  - marks to grade
  - grading
  - co-scholastic
  - subject category
  - report card section
  - elective
  - class subject
  - school's own subject
  - moral science
  - no pass mark
  - show in timetable
  - subject modules
  - maximum marks
audience: office, principal
---

# Subjects

## What this screen is for

It holds what the school teaches: whether each subject is examined as
**theory**, **practical** or **both**, whether its result is **marks**, a
**grade**, or **marks converted to a grade**, the **percentage it takes to
pass**, where it shows in the app, and which classes run it.

**What each paper is marked out of is not set here.** Theory, practical and
internal maximum marks are decided by the admin or principal **when an exam is
set up**, because a unit test and the annual exam mark the same subject
differently. See *Where did the marks go?* below.

## Marks, grade, or marks → grade

The **Result** column has the three choices on every row, so a whole board's subjects
can be set in one go:

| Choice | Teachers enter | The report card shows |
|---|---|---|
| **Marks** | Marks | Marks |
| **Grade** | A grade, directly — no marks | The grade |
| **Marks → grade** | Marks | The grade those marks fall in |

- **Only the admin, the principal and the super admin** can change it. Everybody
  else who opens Subjects sees what was chosen, but cannot change it. To let
  another role decide it, tick **Decide marks or grade** for that role on
  **System → Permissions**.
- The scale that turns marks into a grade (A1 for 91–100 and so on) is set up
  with exams. This screen decides which subjects use it.
- A new **co-scholastic** subject starts as *Grade*, a new scholastic one as
  *Marks* — change it if yours is different.
- A **graded** subject has no pass mark. If it had one, the number is kept, so
  switching it back to *Marks* brings the same percentage back.

## Add a subject

**Subjects → Add subject.** Name and code are required; the code is short and
stable (`SCI`, `SOC_SCI`) because reports and imports use it, and it should
survive a rename. The short name is what fits in a marksheet column.

Every choice below is a **list your school manages** under
**Settings → Lists → Subjects**. You can rename any value, including the
built-in ones, add your own, and switch off the ones you do not use. Each value
says **how it works**, so marks, grades and the transfer certificate keep
behaving the same way. For example, *Oral and written* can work as *theory and
practical*, and *Descriptive indicators* can work as a *grade*. A built-in
value keeps its code. A value you added keeps its code once a subject uses it.

**Whose subject** — out of the box, *Prescribed by the board* (CBSE, ICSE) or
the **school's own**: a subject the school teaches by choice, like Moral
Science, GK, Abacus, Robotics, or a third language the board does not ask for.
A value that works as *school's own* stays off the transfer certificate unless
you tick it.

**Examined as** — *theory only*, *practical only*, or *theory and practical*,
plus any you add. Exam setup reads this to know which papers to ask marks for.

**Subject category** — which section of the report card the subject prints
in. Every category prints as its own section, with its name as the heading,
and lists the subjects in it that are ticked for **Report card** under *Show
this subject in*.

- CBSE schools start with *Scholastic* and *Co-scholastic*. ICSE schools also
  get *Group I*, *Group II*, *Group III* and *SUPW and Community Service*. Add
  whatever else your report card prints, such as *Life skills* or *Additional
  subjects*.
- Each category says whether a new subject in it starts as **marks** or as a
  **grade**. The subject can still be changed after.
- **Add a category**, under the field, adds a new category without leaving the
  form: type its name, choose marks or grade, and it is picked for this
  subject.
- **Manage categories** opens the list (Settings → Lists → Subject
  categories).
- These shortcuts, and the **Manage this list** links under the other choices,
  are shown only to people who can manage lists.

**Result as** — *Marks*, *Grade* or *Marks → grade*, plus any result types you
add (admin and principal only). A new subject starts the way its report card
part says.

## Pass marks

One box per subject that is marked: **Pass marks (%)**.

- It is a **percentage** of whatever the exam is marked out of. A unit test out
  of 20 and the annual exam out of 80 both pass at the same 33% — which is why
  it is not a number of marks. CBSE is **33**.
- **Leave it empty** for a subject that is examined but never holds a child back
  — usual for a school's own subject. Empty means *no pass mark*; it is not 0.
- Above 100 is refused: that is a whole class failed by a typo.
- A subject set to *Grade* has no box.

Under the choice, the list shows *33% to pass* or *No pass mark*.

## Where a subject shows up

**Show this subject in** has a tick for each part of the app that lists
subjects:

| Tick | What it does |
|---|---|
| Timetable | The subject gets periods in the weekly timetable |
| Subject-wise attendance | Attendance is taken period by period for it |
| Homework and assignments | Teachers can set work under it |
| Syllabus and lesson plans | Chapters, topics and progress are tracked |
| Study material and library | Notes and books are filed under it |
| Exams and marks entry | It is on the exam schedule and the marks register |
| Report card | It prints on the report card and marksheet |
| Transfer certificate | It is listed under "subjects studied" on a TC |

A new subject starts ticked everywhere; a school's own subject starts **off the
transfer certificate**. **All** and **None** tick or clear the lot.

## Which classes run it

Press **Classes** on the subject's row and tick the classes that teach it. A
ticked class shows *Taught here*.

## Where did the marks go?

Until 13 September 2026 this screen also held each subject's theory, practical
and internal **maximum and pass marks**, and let a class have its own numbers.
That now belongs to **exam setup**, where the admin or principal sets what each
paper is out of for that exam.

Nothing was thrown away. Every subject's pass mark was turned into the
percentage its old numbers implied — *80 + 20, pass 26 + 7* became **33%** — and
the old numbers are kept so exam setup can offer them rather than a school
retyping every paper.

## Removing a subject

A subject that runs in a class **cannot be deleted** — take it off those classes
first. Untick **Active** on a subject you no longer teach.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| No Marks / Grade choice on the list | Your role may manage subjects but not decide their result | Ask the admin or principal, or have *Decide marks or grade* ticked for your role |
| "Pass marks are a percentage — no more than 100." | Nobody could pass | Type the percentage, like 33 |
| "Pass marks start at 1%…" | 0 was typed | Leave the box empty for no pass mark |
| No pass marks box | The subject is set to *Grade* | Switch it to *Marks* or *Marks → grade* |
| "Another subject already uses that code" | Codes are unique | Pick a different code, or edit the existing subject |
| ":name runs in N classes" | You tried to delete a subject in use | Take it off those classes first, or just untick Active |
| Looking for maximum marks | They moved | Set them in exam setup, per exam |
