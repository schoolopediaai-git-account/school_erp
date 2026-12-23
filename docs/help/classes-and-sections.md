---
module: M01
title: Classes and sections — what the school teaches
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department]
abilities: [classes.manage, sections.manage]
screens:
  - /settings/classes
  - /settings/sections
keywords:
  - class
  - classes
  - add class
  - new class
  - section
  - sections
  - add section
  - new section
  - assign section
  - sections of a class
  - seats
  - seat limit
  - class capacity
  - class order
  - teaching order
  - sequence
  - stream
  - inactive section
  - delete class
  - remove section
  - class kaise banaye
  - class kaise add kare
  - naya class
  - section add
  - section kaise banaye
  - class mein section jodna
  - seat kitni
audience: office, principal
---

# Classes and sections

Two lists that work together:

- **Sections** (A, B, Blue, Rose…) are **one list for the whole school**. There
  is one "Section A", not one per class.
- **Classes** (Nursery, I, II … XII) each **run** some of those sections. Only
  the sections a class runs are offered when a student is admitted into it.

So the order is: add the sections, add the classes, then tick which sections
each class runs.

Admin and principal can add, change and remove. A vice principal, coordinator
or head of department starts with **view only**; the school can give more on
**System → Permissions**.

## Add a section

<!-- ability: sections.manage:add -->

1. Go to **Academics → Sections**.
2. Press **New section**.
3. Type the **Section name** — A, B, Blue, Rose. At most 10 characters, and no
   two sections can have the same name.
4. Leave **Active** ticked.
5. Press **Save section**.

The new section is not run by any class yet — the list says **Not assigned**.
Tick it on the Classes screen (below).

## Add a class

<!-- ability: classes.manage:add -->

1. Go to **Academics → Classes**.
2. Press **New class** (on a school with no classes yet, **Add the first
   class**).
3. Fill in:
   - **Code** — what prints on marksheets: I, VI, XII. At most 10 characters,
     and no two classes can share a code.
   - **Name** — the class's name as everyone reads it.
   - **Order** — the teaching order, a number: Nursery 10, Class I 40, and so
     on. Lower comes first.
   - **Stream** — only for XI and XII (Science, Commerce…). Leave it on **No
     stream** for every other class.
4. Press **Save class**.

Give every class its own **Order**. Promotion uses it to work out which class
comes next; two classes with the same order cannot be told apart.

## Choose which sections a class runs

<!-- ability: classes.manage:edit -->

1. Go to **Academics → Classes**.
2. Pick the class: on a computer, click its row in the table — the panel on the
   right becomes **Sections run by** that class. On a phone or tablet, press
   **Sections** on the class's card.
3. **Tick** each section the class runs. It saves at once and a message
   confirms it (*Section A added to Class VI*).
4. A ticked section shows a **Seats** box, filled with 40. Type the seat limit
   for that class-section and click away — it saves by itself. Empty the box
   to clear the limit.
5. To stop a class running a section, untick it.

An **inactive** section cannot be newly ticked; a class that already runs it
keeps it.

## Change a class or a section

<!-- ability: classes.manage:edit -->

1. On **Academics → Classes**, open **Actions → Edit** on the class's row (on a
   phone or tablet, press **Edit** on its card).
2. Change what is needed and press **Save changes**.

Renaming a class here renames it everywhere — every student enrolled in it
points at the class, not at a copy of its name.

For a section, go to **Academics → Sections**, open **Actions → Edit** on its
row (on a phone, **Edit** on its card), change the **Section name** or untick
**Active**, and press **Save changes**. <!-- step-ability: sections.manage:edit -->

An inactive section keeps all its history but is no longer offered for new
admissions.

## Remove a class or a section

<!-- ability: classes.manage:delete -->

1. On **Academics → Classes**, open **Actions → Delete** on the class's row (on
   a phone or tablet, **Delete** on its card).
2. Read the box and press **Remove class**.

A section is removed the same way from **Academics → Sections**: **Actions →
Delete**, then **Remove section**. Removing a section also takes it off every
class that ran it. <!-- step-ability: sections.manage:delete -->

Only a class or a section with **no students** in it can be removed. One with
students stays — their records point at it.

## Things that go wrong

- **"This class has students enrolled against it…"** — a class with students
  in it cannot be removed. Leave it in place. (The Classes screen has no
  inactive switch for a class.)
- **"This section has students in it. Mark it inactive instead."** — open the
  section with **Edit**, untick **Active** and save. It stops being offered for
  new admissions and keeps its history.
- **"Students are enrolled in this class and section. Move them first…"** — you
  tried to untick a section that has students in that class. The tick stays.
  Move the students to another section first, or leave it ticked.
- **"The code has already been taken"** / **"A section with that name already
  exists."** — codes of classes and names of sections must be unique. Pick
  another.
- **A section is greyed out in the tick list** — it is inactive. Make it active
  on **Academics → Sections** first.
- **A section is not offered when admitting a student** — the class does not
  run it. Tick it on **Academics → Classes**.
- **The tick boxes and buttons are missing or greyed out** — your role can only
  view this screen. Ask the admin.
- **Promotion puts students in the wrong next class** — two classes have the
  same **Order**, or the orders are not in teaching sequence. Correct the
  **Order** of each class.
