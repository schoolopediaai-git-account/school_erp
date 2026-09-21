---
module: M01
title: Master lists — the choices every form offers
roles: [super_admin, admin]
abilities: [settings.lists]
screens:
  - /settings/lists
keywords:
  - master list
  - dropdown
  - add option
  - rename option
  - board
  - state
  - stream
  - house
  - fee concession
  - admission type
  - student status
  - staff status
  - document type
  - exam kind
  - exam term
  - room kind
  - subject kind
  - report card part
audience: office, principal
---

# Master lists

## What this screen is for

Every choice a form offers comes from here: the board, states, streams,
houses, fee concessions, admission types, statuses, document types, exam kinds
and terms, room kinds, the subject choices and the staff lists. Nothing is
fixed in the software. A value you add here shows up on every form that offers
that list straight away, and a record stores the value itself, so renaming it
renames it everywhere.

Open **Settings → Lists** and pick the list from **List**. The lists are
grouped by where they are used:

| Group | Lists |
|---|---|
| School | Boards, States |
| Students | Admission types, Student statuses, Streams, Houses, Fee concessions, Student document types |
| Staff | Designations, Departments, Employment types, Qualifications, Staff statuses, Staff document types |
| Subjects | Whose subject, Examined as, Subject kinds, Report card parts, Result types |
| Exams | Exam kinds, Exam terms |
| Timetable | Room kinds |
| People | Genders, Categories, Religions, Mother tongues, Nationalities, Blood groups, Marital statuses, Relationships |

## Adding and changing values

- **Add value**: give it a name and a short code (uppercase, like
  `LATERAL_ENTRY`).
- **Edit**: rename any value, including the built-in ones. A built-in value
  always keeps its code. A value you added can change its code only while no
  record holds it.
- **Deactivate**: stop offering a value. Records that already hold it keep it.
- **Delete**: only for a value you added and nobody holds. **In use** shows how
  many records hold each value.

The six lists a government return defines — genders, categories, religions,
mother tongues, nationalities and blood groups — can be switched off but not
renamed, so a UDISE+ return keeps meaning what it says.

## Values that decide what the app does

Some lists do more than name things. Each value in them says **how it works**,
and the app follows that:

| List | Each value works as | What changes |
|---|---|---|
| Boards | CBSE, ICSE, State, Other | Which mark patterns and board-only values the school gets |
| Admission types | New, Transfer, Re-admission | A transfer asks for the previous school and the TC |
| Student statuses | Active, Inactive, Transferred | Only active students are on registers and marks lists |
| Staff statuses | Active, On long leave, Resigned, Retired, Terminated | Who is on the roll; anyone who has left needs a leaving date |
| Student / staff document types | Photograph, document (staff: also *expires*) | Which upload is the photo; which asks for dates |
| Exam kinds | Unit test, Periodic test, Term exam, Pre-board, Practical, Other | Tests are what a term exam can carry marks from |
| Room kinds | Classroom, Science lab, Computer lab… | The icon, and whether a section can call the room home |
| Subject lists, Report card parts | see *Subjects* | Marks or grade, theory or practical, the TC |

So a school can add *Lateral entry* that works as a transfer, *On deputation*
that works as long leave, *Weekly test* that works as a unit test, or *IB*
that works as another board. If you change what a value works as, every record
that holds it follows.

A room kind you add is matched as itself: a subject that needs a *Music room*
gets a Music room, not just any activity room.

## Board-only values

Some built-in values come only with a board. An ICSE school also gets the
report card parts *Group I*, *Group II*, *Group III* and *SUPW and Community
Service*, along with subject kinds for each. A CBSE school does not see them.
Changing the board on **Settings → School** changes which of these are offered.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "Records already hold this code, so it cannot change." | Somebody holds the value | Rename it instead; the code stays |
| A built-in value's code did not change | Built-in codes are fixed | Change the name only |
| A value is missing from a form | It is inactive | Activate it here |
| Delete refused | Records hold it | Deactivate it instead |
| "That choice is not on the list." | Something sent a value the list does not have | Pick from the list, or add the value here first |
