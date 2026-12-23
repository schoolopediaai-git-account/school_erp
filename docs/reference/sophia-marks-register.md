# Marks Register of the Sophia / Schoolopedia ERP — a study

**What this is.** A read of the *Examination → Marks Register* screens in the
existing Schoolopedia (Infix-derived) ERP, made by logging into the demo
instance (`demo.schoolopedia.co.in`) as admin and walking the three menu
entries: **Marks Register**, **Marks Register Log** and **Marks Entry
Summary**. Screens are described as they behave, with the route each one calls,
so this is the requirement source for our own Marks register
(`/exams/register`).

**Date read:** 2026-09-30. **Instance:** demo only (the sandbox). Session read:
2025-2026, which has real marks. One cell was posted with wrong values to see
what the save endpoint refuses, and put back.

**What came out of it:** Examination → Marks register in this project
(`MarkRegisterService`, `App\Livewire\Exams\MarksRegister*`), described in
[docs/help/marks-register.md](../help/marks-register.md). §6 lists where ours
deliberately differs.

---

## 1. The shape of the thing

```
Exam (term)        "Term I", "Term II", "Half Yearly Examination", "Annual Examination", "Pre-Board", "All"
  └─ Exam title    "Periodic Test 1 · 10", "Subject Enrich 1 · 5", "Notebook · 5", "Term 1 · 80"   (per class)
       └─ one box  a student × a subject
```

An **exam title** is what this project calls a *part* of the marks distribution
(`exam_components`): the same list the old *Exam Setup* page shows. Titles are
per class: VI–VIII have four (Periodic Test, Subject Enrich, Notebook, Term),
I–V three, IX–X five under the exam *All* (PT, MA, Port., SE, Annual Exam),
XI–XII two (Theory, Practical/IA) under Half Yearly and Annual. Nursery–HKG
have none.

The register is **one exam title at a time, every subject across**: rows are
the section's students, columns are the subjects. That is the opposite cut from
our Marks entry, which is one subject at a time with the parts across.

## 2. Marks Register — `/exam-marks-register-show`

### 2.1 Select criteria

| Field | Required | Filled by |
|---|---|---|
| Academic Year | yes | page load |
| Exam | yes | `GET academic-year-get-examtype?id=<year>` |
| Class | yes | `GET academic-year-get-class?id=<year>` |
| Section | yes | `GET ajaxSectionStudent?id=<class>` |
| Exam Title | yes | `POST get-exam-title-list` (exam, class, year) |
| Subject | no | `POST get-exam-subject-list` (class, section, year) — shown once a title is chosen |
| Stream | no | fixed list (Sci-Bio, Sci-Maths…) |

**Search** posts the form to `POST /exam-marks-register`. Without a section the
form comes straight back; without a title the page falls through to another
screen. So in practice all five are needed.

### 2.2 The grid

Heading **Student List**, then one table:

| Roll No | Admission Id | Class / Section | Name | Attendance | English (80) | Hindi (80) | … | Art Education (Grade) | … |

- One column per subject of the class. A marked subject's heading carries what
  the title is out of — `English (10)` for Periodic Test 1, `English (80)` for
  Term 1. A subject marked differently shows its own number (XI: Physics (70)
  beside English Core (80); practical: English IA (20), Physics (30)).
- **Graded subjects appear only with the main title** (Term 1, Annual Exam,
  Theory), headed `(Grade)`. Periodic Test, Subject Enrich and Notebook show
  the marked subjects alone.
- Class / Section shows the stream for XI–XII: `XI / Science (Sci-Maths)`.
- A student who does not take a subject (XI options) still has an empty box.
- Choosing a **Subject** narrows the table to that one column.
- The table is a DataTable: a quick search box, and copy / Excel / CSV / PDF /
  print buttons over the visible columns.

### 2.3 The view buttons

Above the table: **All · Attendance · Number Marks · Grade Marks · Life Skills ·
Attitude**. Each re-posts the search with `return_type` and keeps only some
columns:

| Button | Columns |
|---|---|
| All | Attendance + every subject |
| Attendance | Attendance only |
| Number Marks | the marked subjects |
| Grade Marks | the graded co-scholastic subjects (Art, PE, Value Education, GK…) |
| Life Skills | Thinking Skills, Social Sensitivity & Leadership, Emotional Skills…, Extra-Curricular Activities |
| Attitude | Management And School, Teachers, Classmates, Environment |

These are the subject *groups* of the report card — what we keep as the
school's **subject categories** (`subject_kind`).

### 2.4 Typing and saving

- Every box is a plain text input. **Each box saves by itself the moment it
  changes** — `POST exam-marks-register-update` with `obtained_marks`,
  `studentid`, `subjectid`, `exam_term_id`, `exam_id` — and a toast says
  *Marks entry done successfully*. Graded boxes save on every key-up.
- **Nothing is checked.** `11` in a box out of 10, `xyz`, `-3` and blank were
  all answered `{"status":true}` and stored. Values found in real data:
  numbers, `AB`, `ML` (medical leave), and mixed text such as `20/ML`.
- A graded box takes a letter (A, B, C) — or, in classes whose co-scholastic
  subjects are marked and printed as a grade, a number (29, 45).
- There is no submit, no lock and no "complete" state.
- **Attendance** is one free-text box a student (`336/434` — days present /
  working days), not tied to the exam: `POST student-attendance-update`
  (`studentid`, `attendance`). It is typed by hand; it prints on the report
  card.

### 2.5 Class IX–X periodic tests

The title **PT** has its own table: per subject, *PT-1* (out of 10), *PT-2*
(out of 80) and *PT-3* (out of 10), each with its mark scaled to 5 beside it,
then **Best of Two** (the two best scaled marks added) and **PT** (half of
that, rounded up). Typing any of the three posts all three to
`exam-marks-register-update-pt`, which answers with the recalculated figures.
The best-of-two rule is written into the page for these two classes.

## 3. Marks Register Log — `/exam-marks-log`

The same criteria form, posting to `exam-marks-log-show`. One row for **every
save of a box**, oldest first:

| # | Roll No | Admission Id | Class / Section | Name | Subject | Marks | Exam Term | Exam Type | Created By | Created At | Updated By | Updated At |

A mark typed `1` and corrected to `10` a second later is two rows. DataTable
with the same export buttons.

## 4. Marks Entry Summary — `/exam-marks-register-summary`

No criteria; the whole session on one page:

| Sl | Exam Title | Class | Total Mark | Exam – Total Students – Section (marks not entered count) |

One row per exam × class. Inside the last column, a line per exam title:
*Periodic Test 2 — Total: 124 — A (42) · B (42) · C (40)*. The number in
brackets is that section's students **with marks not entered**; it is a link
(`exam-marks-register-summary-details/<student ids>/<exam>/<title>`) to a plain
list of those students: Sl, Name, Admission No., Roll, Class, Section.

## 5. What the school uses it for

- The class teacher (or the office) opens one section and one title and types
  the whole class across every subject from the teachers' award lists.
- The summary is how the exam in-charge chases sections that are behind.
- The log answers "who changed this mark".

## 6. Where ours differs, on purpose

| Old ERP | Ours | Why |
|---|---|---|
| A box saves itself, one request a box | A changed **row** saves a moment after typing stops | ADR-007; forty boxes typed down a column are one request, not forty |
| Nothing is checked | A mark above the part's "out of", or text that is not a mark, turns red and is not saved; absent is `A` / `AB` | A wrong mark never reaches a report card |
| `ML`, `20/ML` typed into a marks box | Not accepted | The result engine has no medical-leave rule yet; a note in a marks box cannot be added up |
| Anyone with the page types any subject | A teacher gets the subjects they teach; heads and the office (*Enter marks for every class*) get all | Same rule as Marks entry |
| No lock | A subject list submitted on Marks entry is shown locked in the register | One lock, whichever screen typed the marks |
| Attendance typed by hand as text | Shown from the daily attendance register (present / working days), not typed | The register already knows it |
| Graded subjects show with the main title | The same: they show with the class's largest part | One grade a student an exam, as the report card prints it |
| IX–X PT table with best-of-two written into the page | The same table (owner, 2026-10-26): per subject a box per test, its mark scaled to the part, Best of N and the part, worked out afresh on every save. But the periodic tests are their own exams (PT-1, PT-2, PT-3), a box saves into its test, and "best 2" is the part's own setting on Marks distribution — nothing in the code names IX, X or PT | Board rules are data, not code (ADR-019) |
| Log = every save | Log = every box with who entered it and when, plus the change log (old → new) | The first value of a box is an entry, not a change (M11-07) |
| Summary lists who has marks missing | The same, and says which subjects are missing | Saves opening the register to find out |
| Academic Year in the form | The session picked in the top bar | One session at a time everywhere |

## 7. Read again, 2026-12-04 (live form + the code of the old ERP)

Added to ours: a Students list (active, or those who left - to see only), the
Attendance / Number marks / Grade marks buttons, a Class / Section column, and
Copy / Excel / CSV / Print of what is on the screen. The periodic test opens in
the same three shapes as the old register: a box per subject (I-VIII), the PT
table of eight columns a subject (IX-X), none (XI-XII). Kept different: PT is
not rounded up, a mark above its maximum is refused, and which class has which
shape comes from Exam setup. The old page's Promote button is not here.
