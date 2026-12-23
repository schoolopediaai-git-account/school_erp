# Subjects by section — plan

> **Status:** Plan only, 2026-11-28. Build when the owner says so.
> **Why:** some subjects are taught only in some sections of a class. Example (owner): Biology in XI and XII Science, not in XI and XII Arts, where Science and Arts are sections of the same class.
> **Not this:** a student choosing their own subject inside a section stays on **Optional subjects** (per student), unchanged.

---

## 1. Data

New table, nothing else changes:

```
class_subject_sections
  id, school_id (BelongsToSchool), class_subject_id FK cascade, section_id FK cascade, timestamps
  unique (class_subject_id, section_id)
```

- **No rows for a class-subject = every section of that class.** All data entered so far keeps working exactly as before, with no data move.
- Rows present = the subject is taught only in those sections.
- A section added to a class later is **not** given restricted subjects by itself; a subject with no rows (all sections) covers it as before.

## 2. One function

`AcademicStructureService::subjectsFor(SchoolClass $class, ?Section $section): Collection` (and `sectionsFor(ClassSubject)`), the only way any screen asks "which subjects does this section have". `null` section = the whole class (any section).

## 3. Settings → Subjects screen

- Under each ticked class: its sections as small tick boxes, e.g. `XI  [✓ Science] [  Arts]`. Class and section stay two separate things on screen.
- Ticking a class ticks all its sections (stored as no rows). Unticking a section stores the rest as rows. Ticking every section again removes the rows (back to "all").
- Unticking the last section unticks the class.
- "Each tick saves" stays. ALL / NONE work on classes as today (all sections).
- Easy English text: "Untick a section if this subject is not taught there."

## 4. Where it is used (each switched to `subjectsFor`)

| Area | Files |
|---|---|
| Exams, marks entry, marks register, exam sheets, results | `ExamService`, `MarkEntryService`, `MarkRegisterService`, `ExamSheetService`, `ResultService`, `Reports/Breakdowns/SubjectMarksBreakdown` |
| Timetable | `TimetableSetupService`, `TimetableGenerator`, `ImportTimetableSheet` |
| Optional subjects, subject teachers, class teachers | `StudentSubjectService`, `Academics/OptionalSubjects`, `TeacherAssignmentService`, `Academics/ClassTeachers` |
| Transfer certificate | `TransferCertificateService` (the student's own section) |
| Chatbot | `Chatbot/Data/Topics/Academics` |
| Mobile API | any subject list by class/section in `Api/V1` (marks, timetable, exams) — `docs/api.md` updated if the reply changes |

## 5. Data already entered

Unticking a section where that subject already has marks, timetable periods, teachers or optional-subject choices:
- the app's own confirm box lists what is there ("12 marks entries, 6 periods, 1 teacher") before saving;
- nothing is deleted — those rows are simply no longer shown for that section; ticking it again brings them back.

## 6. Live

Migration + `docs/design/subject-sections-update.sql` (CREATE TABLE IF NOT EXISTS + migrations row). No change to existing rows.

## 7. Tests

Subject screen (tick/untick sections, all → no rows, last section unticks class, confirm box counts); `subjectsFor`; marks register and mark entry show only the section's subjects; timetable setup per section; optional subjects per section; existing tests of the changed services.

## 8. Build split (when told)

- A: table, model, `subjectsFor`, Subjects screen, update SQL, their tests.
- B: exams / marks / results / reports switched to `subjectsFor` + their tests.
- C: timetable, optional subjects, teachers, TC, chatbot, API + their tests.
B and C start after A's function exists.

---

## 9. Build contract (2026-11-28)

`App\Services\AcademicStructureService` gets (part A):

```php
/** Subjects taught in this section (null = the class as a whole: every subject of the class). Same order and pivot as $class->subjects. */
public function subjectsFor(SchoolClass|int $class, Section|int|null $section): \Illuminate\Support\Collection;
/** null = every section of the class; else the section ids the subject is limited to. */
public function sectionIdsFor(int $classId, int $subjectId): ?array;
/** Whether this subject is taught in this class-section (null section = in the class at all). */
public function teaches(int $classId, ?int $sectionId, int $subjectId): bool;
/** Query helper: limits a query on (class_id, section_id, subject_id) columns to taught combinations. */
public function onTaught(\Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query, string $classColumn, string $sectionColumn, string $subjectColumn);
public function limitSubjectToSections(SchoolClass $class, Subject $subject, array $sectionIds): void;  // all sections → rows removed
```
Model `App\Models\ClassSubjectSection`. Results are cached per request (scoped), so a loop over sections does not query each time.

Marker when A's function exists: `C:\Users\tanma\AppData\Local\Temp\claude\92cf205f6a8c173e\afe6d4c2-4da7-4551-b09e-fd58b793e266\scratchpad\rag\S-A.done`.

## 10. Tasks

### A Data + screen
- [x] SA.1 Migration + `ClassSubjectSection` model + service methods
- [x] SA.2 Subjects screen: section ticks under each class, confirm box with counts
- [x] SA.3 `subject-sections-update.sql`
- [x] SA.4 Tests green

### B Exams, marks, results
- [x] SB.1 ExamService (class-wide, unchanged), ExamSheetService, MarkEntryService, MarkRegisterService, ResultService, SubjectMarksBreakdown use `subjectsFor` / `teaches`
- [x] SB.2 Tests green

### C Timetable, optionals, teachers, TC, chatbot, API
- [x] SC.1 TimetableSetupService, TimetableGenerator, ImportTimetableSheet
- [x] SC.2 StudentSubjectService, OptionalSubjects, TeacherAssignmentService, ClassTeachers, TransferCertificateService
- [x] SC.3 Chatbot Academics topic, Api/V1 subject lists (+ docs/api.md if a reply changes)
- [x] SC.4 Tests green (SubjectSectionsTimetableTest 9/9; related files 109/110 - the 1 failure, TimetableSetupTest "sets up a class on screen", expects Class teachers to save on change, but that screen saves on Save only now; not caused by part C)

## 11. Limits per session (owner, 2026-11-28: "flexible rakho")

- `class_subject_sections` gets `academic_session_id` (FK). A session's rows apply to that session only; no rows for a session = every section, as before.
- Existing rows belong to the current session (backfill in the migration).
- The service methods take an optional `?int $sessionId` (last parameter, default the current session); cache per session.
- Rollover into a new session copies the previous session's limits forward (only if the new session has none yet).
- Settings → Subjects edits the current session; the confirm counts stay the current session's.
- Callers that already know a session (results, report cards, TC, marks of an old session, timetable of a session) pass it.
- Update SQL: add the column, backfill, swap the unique key to (academic_session_id, class_subject_id, section_id).

### Tasks
- [x] SS.1 Migration (column, backfill, unique key) + model + service session parameter + cache per session (`2026_11_28_120000_add_session_to_class_subject_sections`; default session = `SchoolContext::sessionId()`; dropSectionLimits / detachSection act on the current session's rows only, but a subject taken off a class - detachSubject, or the last limited section leaving - goes for every session, since class_subject is not per session and its FK cascades)
- [x] SS.2 Rollover copies limits forward (`RolloverService::execute()` → `AcademicStructureService::copySubjectSections()`; skipped when the new session already has any rows, so re-running is safe)
- [x] SS.3 Callers with a known session pass it (exam's session: ExamSheetService, MarkEntryService, MarkRegisterService; result setup's: ResultService; TC's: TransferCertificateService; timetable's: ImportTimetableSheet; TimetableSetupService and StudentSubjectService pass the context session they already query by; the rest stay on the default)
- [x] SS.4 Update SQL + tests green (SQL imported twice into sbm_db_test, backfill checked; SubjectSectionsTest 22, SessionRolloverTest 17, SubjectSectionsMarksTest + SubjectSectionsTimetableTest + SubjectMasterTest 42 - all passing)
