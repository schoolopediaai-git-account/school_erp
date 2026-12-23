# Attendance rules — as built

**Status:** school defaults, built 2026-09-11. The attendance rules spec
(TASKS **M00-19**) has not been written yet; until it is, these are the rules
the code enforces. Each one lives in exactly one place, named below, so
changing it after M00-19 is a one-line change plus its test.

| Rule | As built | Where |
|---|---|---|
| Student statuses | P present · A absent · L late · H half day · LV leave · PL preparation leave | `AttendanceStatus::forStudents()` |
| Staff statuses | P, A, L, H, LV, plus OD on duty (no PL) | `AttendanceStatus::forStaff()` |
| What a status is worth | P, L, OD, PL = 1 day · H = ½ · A, LV = 0 | `AttendanceStatus::weight()` |
| Percentage | days attended ÷ days **marked** — an unmarked day is a missing register page, not an absence | `AttendanceService::registerRow()` |
| Low attendance flag | below 75% (the usual board eligibility line — confirm against the board circular, R-21) | `AttendanceRegister::THRESHOLD` |
| Weekly off | Sunday, every week, never stored | `AttendanceService::closedReason()` |
| Declared holidays | school-wide (every class and the staff), with a reason; a range skips Sundays; at most 60 days | `AttendanceService::declareHoliday()` |
| Holiday on a marked day | refused — the marks would contradict the closure | `AttendanceService::declareHoliday()` |
| Future dates | cannot be marked | `AttendanceService::markingRefusal()` |
| Backdating | any past working day inside the selected session | `AttendanceService::markingRefusal()` |
| Days outside the session | cannot be marked | `AttendanceService::closedReason()` |
| Unsent students on save | marked present (the grid opens all-present) | `AttendanceService::saveSection()` |
| Unsent staff on save | present, or leave for somebody on long leave | `AttendanceService::saveStaff()` |
| Re-saving a day | updates the row; one row per person per day (unique key) | migration `uq_student_attendance_day` |
| A student's section on a past day | stored on the row, so a later section change does not rewrite history | `student_attendances.section_id` |
| Staff on the roll | joined on or before the day, and active / on long leave or left after it | `AttendanceService::staffOnRoll()` |

## Open questions for M00-19

1. Does **leave** count against the 75% line, or is approved medical leave
   condoned? (Built: it counts against.)
2. Does a **late** mark after a set time become a half day?
3. Is **Saturday** a working day for every school, or configurable? (Built:
   only Sunday is off.)
4. How far back may a **teacher** backdate, as opposed to the office? Needs the
   ability catalogue (M01-09).
5. Should the **second and fourth Saturday** be off, as some state boards do?
