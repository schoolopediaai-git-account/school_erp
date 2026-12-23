# Marks or grade - plan

Status: built 2026-12-05, owner chose the proposals below (owner, 2026-12-05, from the St Joseph's Patan
grade scale "Primary · descriptive": "is type subject vi number and grade dono
allow ho sakta hai, and number wise grade main convert wo vi ho sakta hai, us
hisab se flexible rakho dono main Scholastic, Co-scholastic").

## 1. Today

- A subject's result type (Settings -> Subjects, list `subject_result`) is one of
  - `MARKS` - marks entered, marks on the report card;
  - `GRADE` - a grade picked, no marks (stored in `exam_grades`);
  - `MARKS_TO_GRADE` - marks entered, the grade on the report card.
  It is per subject, in either part (Scholastic or Co-scholastic); a new
  co-scholastic subject only *starts* as `GRADE`.
- A grade scale (Exams -> Grades) is one kind:
  - `MARKS` "Marks -> grade" - every band has the percentage it starts from;
  - `DIRECT` "Graded directly" - no percentages allowed.
  So "Primary · descriptive" (A Outstanding, B Very good, C Fair) cannot
  turn marks into a grade.
- Result engine: a `GRADE` subject counts in no total and decides no pass;
  `MARKS` and `MARKS_TO_GRADE` count.

## 2. What changes (owner's choice: "Dono")

### 2a. One scale for both

- A third scale kind, `BOTH` "Marks or grade": every band has its starting
  percentage (so marks turn into it) **and** can be picked directly.
- A `DIRECT` scale already in use becomes `BOTH` by starting a new version with
  percentages (a graded-on version stays read-only, as today).
- Matching (`GradeScaleService::scaleFor`): a subject that needs marks turned
  into a grade takes a `MARKS` or `BOTH` scale; a subject graded directly takes
  a `DIRECT` or `BOTH` scale. Uses (subject part + classes) work as today.

### 2b. A subject that takes either

- New result behaviour `MARKS_OR_GRADE` "Marks or grade": in marks entry each
  student gets **either** marks (the usual boxes) **or** a grade (the scale's
  list). Typing one clears the other. Allowed in Scholastic and Co-scholastic.
- Report card (owner): it shows **what was entered** - marks as marks, a grade
  as the grade.
- A `MARKS_TO_GRADE` subject: marks turn into the grade on the report card
  automatically, as today (owner).
- Pass / fail: a `MARKS_OR_GRADE` subject decides no pass (owner).

### 2c. Where it shows

- Marks entry (web), Mark register + summary + log, exam sheets / report cards
  (ExamSheetService), Results, exam reports, mark distribution (a paper still
  needs its maximum for the students given marks).
- Mobile app marks entry: `/api/v1/marks/sheet` sends `result_as` and the
  scale's grades for a `MARKS_OR_GRADE` paper and takes either per student;
  docs/api.md + the Flutter screen.

### 2d. Data

- No new table: marks stay in `exam_marks`, grades in `exam_grades`.
- `grade_scales.kind` takes `BOTH` (string column, no schema change).
- One new row in the `subject_result` list: `MARKS_OR_GRADE` "Marks or grade";
  live gets it from an update SQL (insert-if-missing).

## 3. Owner's answers (2026-12-05: "as per your suggestion")

1. A `MARKS_OR_GRADE` student given marks: the marks count in **no** total,
   percentage or rank (`Subject::countsInTotal()`); they still print.
2. A `MARKS_TO_GRADE` subject **also** takes a grade picked directly.
3. Mobile app marks entry in the same release.

## 4. Tasks (after the go-ahead)

- [x] MG.1 Scale kind `BOTH`: service rules (bands need %), matching, Grades screen (third choice, % column shown)
- [x] MG.2 Result behaviour `MARKS_OR_GRADE` (+ `MARKS_TO_GRADE` direct grade if Q2 yes): Subject helpers, lookup behaviour, update SQL
- [x] MG.3 Marks entry web: marks or grade per student, completeness, submit
- [x] MG.4 Result engine + exam sheets / report cards: shown as entered, no pass, total per Q1
- [x] MG.5 Mark register / summary / log / exam reports
- [x] MG.6 API + docs/api.md + Flutter marks entry
- [x] MG.7 Tests: GradeScaleTest, MarkEntry, Result, ExamSheet (only these)

## 5. Built (2026-12-05)

- Live: `database/updates/marks-or-grade-2026-12-05.sql` (one lookup row), plus `npm run build` (register-grid.js).
- Tests passing: GradeScaleTest 19, MarksEntryTest 33, MarksOrGradeResultTest 4, MarksOrGradeRegisterTest 5, MarkRegisterServiceTest 42, ExamSheetServiceTest 20, ResultEngineTest 31, MarksRegisterScreenTest 18, ReportLayoutServiceTest 44, ReportLayoutSamplesTest 9; Flutter marks_screen_test 12.
- Left as is (ask the owner if it matters): in a carried part (best of N from earlier tests) a student given a grade this exam still shows the worked-out marks; AB typed in a register cell of an either subject is stored as absent marks; a MARKS_OR_GRADE line with marks in one exam and a grade in another prints as a graded line.

## 6. Like the old ERP (owner, 2026-12-05)

The old Sophia ERP takes a co-scholastic mark out of 50 and prints A/B/C
(A from 31, B from 16), or a letter typed directly; never in a total. Owner
chose:

- A `MARKS_OR_GRADE` subject's marks print as the grade they reach **when its
  scale says where each grade starts** (kind `BOTH`, every band has a %); with
  no percentages they print as marks. Never in a total, rank or pass.
  `GradeScaleService::marksVersionFor()`, `GradeScaleVersion::convertsMarks()`;
  marks entry, results, exam sheets / report cards, tabulation, API `grade`.
- Sophia dev DB: the 53 co-scholastic subjects -> `MARKS_OR_GRADE`; scale
  "Co-scholastic (A-C)" -> `BOTH`, latest version A 62 / B 32 / C 0.
  Live: `database/updates/coscholastic-marks-or-grade-2026-12-05.sql` (after
  marks-or-grade-2026-12-05.sql).
- Test: MarksOrGradeResultTest "turns marks-or-grade marks into a grade ...".
