# Tests typed in a part - plan

Status: built 2026-12-05 (owner, from the old Sophia ERP: "class IX and X
main PT-1/2/3 [separately] nahi hoga ... same us type se hi entry vi hoga and
show vi hoga reports main"; chose "har jagah se hatao" and "purane jaisa: sirf
PT (5)"; "PT 5 vi DB se lega, static nahi").

## 1. Old ERP

IX-X have no PT-1/2/3 exams. Exam "All", title PT: per subject a box for PT-1
(10), PT-2 (80), PT-3 (10), each scaled to 5, Best of Two, PT. Reports print only
PT (5) beside MA, Port., SE, Annual Exam (docs/reference/sophia-marks-register.md
§2.5, sophia-exam-reports.md rule 7).

## 2. Rule (data, not code)

- `exam_components.typed_in_part` (bool): on a part brought in from earlier
  tests (`source = CARRIED`), "Tests' marks are typed in this part". Set on
  Exams -> Marks distribution.
- For each class with such a part, its source tests are **not listed on their
  own**: Marks entry, Marks register (+ log, summary), the app's exam lists,
  Exam reports. The marks are still stored in the tests (`exam_marks` of PT-1 ...).
- The part's own "out of" (5) and "best of" (2) come from Marks distribution.
  Nothing in code names IX, X or PT. No rounding (pt-register-decimals).
- `ExamService::typedElsewhere(?session)`, `isTypedElsewhere(exam, classId)`,
  `listedExams()`.

## 3. Where the tests are typed

- Marks register: exam "All", part "PT" - the table already built (a box per
  test, scaled, Best of N, the part).
- Marks entry (one subject): the part shows a box per test (its own "out of"),
  then the worked-out part; saved into the tests.
- API `/marks/sheet` + the Flutter marks screen: the same boxes.

## 4. Reports

As today: report cards and sheets print the part (PT out of 5). The register's
Print / Excel gives the detail (tests, Best of N, PT).

## 5. Data

- Migration `2026_12_05_140000_add_typed_in_part_to_exam_components`.
- Live: `database/updates/tests-typed-in-part-2026-12-05.sql` - adds the column
  and switches it on for the current session's parts brought in with a "best of".
- Sophia dev DB: on for "All" -> PT, IX and X.

## 6. Tasks

- [x] TP.1 Column, `ExamComponent::typesTestsHere()`, ExamService rule, live SQL, dev DB
- [x] TP.2 Lists: MarkEntryService::exams/sheets, MarkRegisterService::classes, API ExamController, ExamReports
- [x] TP.3 Marks distribution: the switch (service + screen + tests)
- [x] TP.4 Marks entry web + API: test boxes in the part, saved into the tests; docs/api.md (one save: MarkEntryService::saveTestBoxes, the register calls it too; TestsTypedInPartTest)
- [x] TP.5 Flutter marks screen (marks.dart, marks_screen.dart; marks_screen_test 22)
- [x] TP.6 Tests: TestsTypedInPartTest 6, ExamPartTestsTest 9, ExamSetupTest 50, MarksEntryTest 33, MarkRegisterServiceTest 42, MarksRegisterScreenTest 18, ExamReportsScreenTest 27

## 7. Also hidden (owner, 2026-12-05: "logically yha vi PT single hona chahiye")

Exam subjects ("Subjects for" and the class's exam list), Report-card days,
Results setup, Report layouts' test class exams, Admit cards, Chatbot. Kept:
the Exams page (the tests show inside the "All" card already) and Marks
distribution (a test's own "out of" is set there; it is the box's maximum).
Test: TestsTypedInPartTest "keeps the tests out of the setup and print lists".
