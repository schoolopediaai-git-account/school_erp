---
module: M04
title: Class teachers — who looks after each section and who teaches each subject
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department]
abilities: [academics.teachers]
requires: [classes-and-sections]
screens:
  - /academics/class-teachers
keywords:
  - class teacher
  - assign class teacher
  - change class teacher
  - subject teacher
  - who teaches
  - teacher for a subject
  - assign teacher
  - same teacher every section
  - copy teachers
  - next section
  - teacher not in list
  - class teacher assign
  - class teacher kaise banaye
  - class teacher badalna
  - subject teacher kaise lagaye
  - kaun padhata hai
  - teacher assign karna
audience: office, principal
---

# Class teachers

**Academics → Class teachers** is the one place where each section gets its
**class teacher** and a **teacher for every subject**. The timetable, marks
entry and each teacher's own list of classes all follow what is set here.

What you set belongs to the **session you are working in** (the session shown
in the header). A new session has no teachers until they are set here — unless
the promotion into it (see promotion.md) had **Copy this year’s class and
subject teachers into the new year** ticked; then last year's teachers are
already in place and you change only what is different.

Admin and principal can change it. A vice principal, coordinator or head of
department starts with **view only**; the school can give more on **System →
Permissions**.

Before you start, the classes, their sections and their subjects must exist
(**Academics → Classes**, **Academics → Sections**, **Academics → Subjects**),
and every teacher must be on the staff roll with **Teaching staff** ticked on
their staff record.

## Choose a section's class teacher and subject teachers

<!-- ability: academics.teachers:edit -->

1. Go to **Academics → Class teachers**. The page opens on the first section
   that still needs somebody. The line at the top says how many sections have
   every teacher (*12 of 30 sections have every teacher*).
2. Pick the **Class** and then the **Section**. On a computer you can instead
   click the section in the list on the left — the number beside it is how many
   teachers are still to choose; a tick means it is complete.
3. In **Class teacher**, choose a teacher. It saves at once and a message
   confirms it.
4. On each subject's row, choose the teacher who teaches it. Teachers who
   already teach that subject are listed first, marked *teaches it*. Each
   choice saves by itself — there is no Save button.
5. Press **Next section →** to jump to the next section that still needs
   somebody, and carry on.

To take a teacher off, open the dropdown and press **Clear selection** at the
bottom of it.

## Give the same teachers to every section of a class

<!-- ability: academics.teachers:edit -->

For a class with several sections where one teacher takes a subject in all of
them:

1. Fill in one section's subject teachers as above.
2. For one subject: press **Same for every section** beside it. The other
   sections of the class get the same teacher for that subject.
3. For every subject at once: press **Copy to the other sections** under the
   list and confirm. Every subject teacher of this section is given to the
   other sections of the class.

A subject with no teacher in this section is left as it is in the others. The
class teacher is never copied — each section has its own.

## Things that go wrong

- **"… is already class teacher of VI / A."** — one teacher can be class teacher
  of only one section in a session. The dropdown shows it beforehand: *already
  class teacher of …*. Clear them from the other section first, or pick
  somebody else.
- **A teacher is missing from the list** — only teaching staff on the roll are
  shown. Open their staff record and tick **Teaching staff**; somebody who has
  left is not offered.
- **"… is not a teacher on the roll."** — the same reason: the person is not
  marked as teaching staff, or is no longer on the roll.
- **"This class has no subjects yet."** — give the class its subjects first
  (**Open subjects** takes you to **Academics → Subjects**).
- **"No classes yet"** — add classes first (**Add classes**).
- **Section says "No sections"** — the class runs no sections. Its teachers are
  set for the whole class (shown as **All** in the list on the left), or tick
  its sections on **Academics → Classes**.
- **The dropdowns are greyed out** — either your role can only view this
  screen, or the session you are working in is closed (*This session is closed;
  its teachers are not changed.*). Switch to the current session from the
  header.
- **A subject says "Not in the timetable"** — it has no periods a week yet.
  That does not stop you choosing its teacher.
