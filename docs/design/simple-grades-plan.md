# Simple grades - plan

Status: done 2026-12-05 (owner: "is ko simple karo ... co-scholastic,
scholastic jaisa specific nahi karke koi easy type"; "ok yea kar do").

## 1. Rules

1. **A grade scale is a named list of grades** ("A - C", "A1 - E", "Words").
   Each grade may say the percentage it starts from. All grades with a % ->
   marks turn into its grades; no % -> its grades are only picked. Mixed is
   refused. No kind to choose (the stored `kind` is set from the bands: all %
   = BOTH, none = DIRECT). No Scholastic / Co-scholastic / board in a scale.
2. **A subject picks its scale** (Settings -> Subjects: "Grade scale",
   `subjects.grade_scale_id`). No part + class "uses" on the screen.
3. **One scale is "used for the total"** (`grade_scales.for_total`): the grade
   of a total / percentage (a Number subject's grade column when it has no
   scale of its own with %, the exam total, the overall result).
4. **Result type is two choices** (Settings -> Subjects), from the lookup list:
   - **Number** (`MARKS`): the report card prints the number;
   - **Grade** (`MARKS_OR_GRADE`): the report card prints a grade.
   Old `GRADE` and `MARKS_TO_GRADE` subjects become Grade. A Grade subject is in
   no total / rank and decides no pass (as the old ERP's co-scholastic).
5. **Marks entry, one box a student reads what is typed** (Grade subjects):
   `45` -> marks (shown as the grade the marks reach when the scale has %);
   `A` (a grade of the scale) -> that grade; `62%` -> the grade 62 % reaches,
   saved as the grade. `AB` = absent. Number subjects: numbers, `A`/`AB` absent
   (as today).
6. Scholastic / Co-scholastic stay only as report card sections (subject part).

## 2. Data

- Migration `2026_12_05_150000_simple_grades`: `grade_scales.for_total`,
  `subjects.grade_scale_id`; backfill each subject's scale from the old
  part + class matching, the total scale from the old marks scale of a Number
  subject; GRADE / MARKS_TO_GRADE subjects -> MARKS_OR_GRADE; lookup names
  MARKS "Number", MARKS_OR_GRADE "Grade"; kind MARKS -> BOTH.
- `grade_scale_uses` stays as data, no longer edited; a subject with no scale
  of its own still falls back to it (old data keeps working).
- Live: `database/updates/simple-grades-2026-12-05.sql`.

## 3. Service (GradeScaleService)

- `scaleFor(subject, class, ?marks)`: the subject's own active scale; marks
  wanted (`true`) -> own if it has %, else (a Number subject) the total scale;
  no own scale -> the old matching.
- `totalScale(): ?GradeScale`, `setForTotal(GradeScale)`,
  `setSubjectScale(Subject, ?int $scaleId)`, `subjectsUsing(GradeScale)`.
- `saveBands`: % all or none; sets `kind`.

## 4. Tasks

- [x] SG.1 Core: migration + live SQL, models, GradeScaleService; SimpleGradesTest 2, MarksOrGradeResultTest 5, ResultEngineTest 31, ExamSheetServiceTest 20, MarksEntryTest 33
- [x] SG.2 Screens: Grades laid out as the old ERP's Marks Grade page (owner 2026-12-05: add-grade form lg:4 + one table per scale lg:8; no kind, no uses; "Used for the total" with confirm; "Used by N subjects"; settings drawer for name / in use / versions; generic ready lists in a drawer), Subjects (Number / Grade from the list, Grade scale dropdown), SubjectImport maps old GRADE / MARKS_TO_GRADE to Grade; GradeScaleTest 26, SubjectMasterTest +4, SubjectKindTest, SubjectListsTest, HideActionsExamsTest updated
- [x] SG.3 Marks entry box: number / letter / % (web Marks entry, register grid, API + api.md) + tests
  - One reading: `MarkEntryService::readTyped()` (browser copy `resources/js/typed-box.js`).
  - Marks entry: a Grade paper of one part has ONE box a student (sent as `value`); with several parts the part boxes take marks and the Grade column is a typed box (grade, % or AB) - no grade dropdown any more.
  - Register: an either column's box also takes `62%`; `mins` per column.
  - API: `value` key per student; GET `value_box`, `one_box`, `percent`, `hint`, rows' `value` (docs/api.md).
  - `AB` in the one box is absent on the marks (every part); `AB` in the old `grade` key stays a grade "absent".
  - Test: SimpleGradesEntryTest.
- [x] SG.4 Flutter marks box (marks.dart, marks_screen.dart; marks_screen_test 32)
- [x] SG.5 Sophia dev DB check (A1 - E for the total; A - C on I-X co-scholastic; A1 - B2 on XI-XII); docs/help/grade-scales.md
