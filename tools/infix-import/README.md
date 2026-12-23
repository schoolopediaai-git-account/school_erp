# Infix ERP import

Brings a school's data from the old Infix / Schoolopedia ERP (a MySQL dump) into
a fresh database of this ERP. First used for Sophia Girls Sr. Sec. School, Kota
(dump of 2026-12-03, Infix 6.1.5).

## Steps to run

1. Load the dump into a staging database (read only; MySQL 8 collation swapped
   for MariaDB):

   ```
   mariadb -uroot -e "CREATE DATABASE sophia_src CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   sed -e 's/utf8mb4_0900_ai_ci/utf8mb4_unicode_ci/g' backup.sql | mariadb -uroot --max_allowed_packet=1G sophia_src
   ```

2. Build the empty target (all migrations, one school, no users):

   ```
   powershell -ExecutionPolicy Bypass -File tools\infix-import\make-target-db.ps1 -Database sophia_db -SchoolName "Sophia Girls Sr. Sec. School"
   ```

3. Run the steps (all, or some):

   ```
   php tools/infix-import/run.php --src=sophia_src --db=sophia_db
   php tools/infix-import/run.php --src=sophia_src --db=sophia_db --only=20_fees
   ```

4. Dump the target to one SQL file to import elsewhere (see the end of this file).

## How a step is written

- `steps/NN_name.php` returns `function (Tools\InfixImport\Importer $im): void`.
  Steps run in name order. A step first empties (`$im->wipe([...])`) every
  target table it fills, so it can be run again on its own.
- The target is the default connection. The dump is read with cross-database
  SQL: `$im->s('sm_students')` is `` `sophia_src`.`sm_students` ``. Big tables
  go across with one `INSERT ... SELECT` (`$im->run()`), not row by row.
- Foreign key checks are off during the run; still never leave an id that
  points nowhere.
- Dropdown values come from the `lookups` table: `$im->lookup(type, code)`,
  `$im->lookupByName(type, name)`, `$im->ensureLookup(type, name)` (adds a
  school-own value when missing). Never write a lookup's text into a column
  that has an `_id` partner.
- Dates and times are IST, as stored in the dump. Never convert to UTC.

## Ids

Kept as in Infix (join on them directly):

| Target table        | Infix table           |
|---------------------|-----------------------|
| academic_sessions   | sm_academic_years     |
| users               | users (staff + parents only; students have no login) |
| staff               | sm_staffs             |
| families            | sm_parents            |
| students            | sm_students           |

`staff.user_id` and `guardians.user_id` point at kept user ids; a user left
out (no or repeated email) leaves them NULL. Check `users` before linking.

Mapped (Infix keeps one row per year, this ERP one row in all), in the source
database:

| Map table            | old_id          | new_id                | extra                 |
|----------------------|-----------------|-----------------------|-----------------------|
| zz_map_class         | sm_classes.id   | school_classes.id     | stream_id, session_id |
| zz_map_section       | sm_sections.id  | sections.id           |                       |
| zz_map_subject       | sm_subjects.id  | subjects.id           |                       |
| zz_map_role          | infix_roles.id  | roles.id              |                       |

`enrollments` has one row per student per session (`academic_session_id`,
`school_class_id`, `section_id`, `stream_id`, `roll_no`). To find a student's
class in a given year, join enrollments, not the map.

Infix `active_status` on students: 1 on roll, 4 left with a TC, 0/2 inactive.

## Steps

| Step               | Fills |
|--------------------|-------|
| 10_core            | school, sessions, classes, sections, subjects, class_subject, users, staff, families, guardians, students, enrollments |
| 20_fees            | fee heads / structures / bills / receipts / ledger; then accounts posting |
| 30_attendance      | student and staff attendance, holidays |
| 40_exams           | exams, exam subjects, marks, grades |
| 50_misc            | class and subject teachers, timetable, homework, library, notices, TCs, leave, transport, visitors, events |

## Making the SQL file

```
mariadb-dump -uroot --single-transaction --routines --default-character-set=utf8mb4 sophia_db > sophia_db.sql
```

Import it into an empty database; the `_chat`, `_smartclass` and `_gallery`
databases need their own (empty) dumps beside it.
