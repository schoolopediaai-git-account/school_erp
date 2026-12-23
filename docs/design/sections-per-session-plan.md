# Sections per academic session - plan

Status: built 2026-12-05 (owner, 2026-12-05: "class wise jo section show
ho raha hai wo academic year ke basis pe hona chahiye", chose "Section per
session, whole ERP").

## 1. Today

- `sections` is the school-wide list of names (A, B, C ...). Stays as it is.
- `school_class_section` says which sections a class runs (`is_active`),
  with `capacity` and `room_id` (home room). It has **no session**: a section
  switched on for Class 5 shows in every session, past and future.
- About 60 places read it: `ClassSectionOptions` (every Class/Section
  dropdown), `SchoolClass::sections()` with `wherePivot('is_active', true)`
  (Class teachers, Timetable, Homework, Exams, Results, Notices, Chatbot,
  API), and a few raw `DB::table('school_class_section')` reads (rooms).
- Class teachers / subject teachers are already per session
  (`class_teachers.academic_session_id`, `subject_teachers.academic_session_id`);
  subject-to-section limits went per session on 2026-11-28
  (subject-sections-plan.md §11). Sections are the last piece that is not.

## 2. Rule

- A class runs a set of sections **in a session**. Class teachers, the
  timetable, every Class/Section dropdown, reports and the app show the
  sections of the session being viewed (`SchoolContext::sessionId()`, the
  session switcher in the top bar).
- The section names list (Settings -> Sections) stays school-wide.
- Capacity and home room go with the row, so they are per session too.
- A closed session's sections are read-only.

## 3. Data

`school_class_section` gets `academic_session_id` (FK, cascade on delete):

1. column, nullable;
2. backfill: today's rows are copied into **every** existing session, so no
   old session loses a section. On top of that, any (class, section) that an
   enrollment of a session uses but is missing for that session is added
   switched off (`is_active = 0`) so old records still resolve;
3. NOT NULL, FK;
4. unique key `uq_class_section` (class, section) becomes
   `uq_class_section_session` (academic_session_id, school_class_id, section_id).

Resumable step by step like `2026_11_28_120000_add_session_to_class_subject_sections`;
live gets the same from `docs/design/sections-per-session-update.sql`.

## 4. Code

- `SchoolClass::sections()` filters the pivot to the context session by
  default, so the ~60 callers follow the viewed session without each being
  changed. A second relation `sectionsIn(?int $sessionId)` is for callers that
  know their own session.
- Callers with a known session pass it: exam / marks / results of an old
  session (ExamService, ResultService, MarkRegisterService, ExamSheet /
  ExamCard controllers), TC, rollover (target session), ImportTimetableSheet.
- Raw reads of `school_class_section` (RoomList, TimetableSetup,
  TimetableSetupService, TimetableGenerator, StudentService::save check,
  Chatbot ClassesDataset) add `where academic_session_id = ?`.
- `ClassSectionOptions::sections()` takes optional `?int $sessionId`.
- `AcademicStructureService::assignSection / detachSection /
  setSectionCapacity` act on the viewed session only; Settings -> Classes
  shows "Sections in 2026-27" and is read-only for a closed session.
- `Section::classes()` (reverse relation) gets the same filter.
- Home room "taken" check: a room is taken per session, not across sessions.

## 5. New session

- `AcademicStructureService::saveSession()` (create) copies the sections,
  capacity and home rooms of the current session into the new one, so a new
  year opens ready; the office then switches sections on/off for it.
- `RolloverService::execute()` also calls `copyClassSections(from, to)`,
  skipped when the target session already has rows (safe to run twice).
- Rollover's "to section" dropdown shows the target session's sections.

## 6. Mobile app / API

- `/api/v1` class lists (ListsScopedClasses, StudentController, Dashboard)
  follow the current session automatically through the relation. No new
  field; `docs/api.md` gets one line ("sections are the current session's"),
  copied to school_mobile_app.

## 7. Tasks

- [x] SPS.1 Migration `2026_12_05_120000_add_session_to_school_class_section` + `sections-per-session-update.sql`; `SchoolClass::sections()` = `sectionsIn(null)` pinned by `SchoolClass::inSession()` (withPivotValue: reads and writes the top bar's session, else the default); `Section::schoolClasses(?int)` the same
- [x] SPS.2 AcademicStructureService: assign/detach/capacity on the picked session (detach counts that session's students), deleteClass / deleteSection clear every session, `copyClassSections()`; Settings -> Classes ticks `pivot.is_active` rows of the picked year, names the year, closed year read-only; Settings -> Sections counts the picked year
- [x] SPS.3 New session copies the default session's sections (`saveSession`); rollover copies at preview and execute, picks "to" sections from the target year (`classChoices($sessionId)`)
- [x] SPS.4 Raw reads filtered by session: RoomList, TimetableSetup, TimetableSetupService (home room taken per year), TimetableGenerator, StudentService (enrolment's session), Chatbot ClassesDataset, DemoRoomsSeeder; ExamCardController uses the exams' session
- [x] SPS.5 Class teachers follows the top bar through the relation; api.md line, copied to school_mobile_app
- [x] SPS.6 Tests: SectionsPerSessionTest 6, ClassTeachersTest 17, SessionRolloverTest 17, ClassSectionOptionsTest 3, TimetableSetupTest 29, SubjectSectionsTest 22, SettingsTest 25 - all passing; migration run on the dev DB

## 8. Owner's rule (2026-12-05)

"Top bar pe jo academic year select hoga uske hisab se pura ERP main data
add, edit, show hoga." So:

1. Sections, capacity and home room are all per session; adding, editing and
   showing them always works on the session picked in the top bar
   (`SchoolContext::sessionId()`), never on a hidden "current" one.
2. A new session starts with a copy of the previous session's sections (so
   the year is not empty), and is then edited on its own.
3. Old sessions get today's sections copied in (backfill in §3), each then
   edited on its own when picked in the top bar.
4. A closed session stays read-only, as everywhere else in the ERP.
