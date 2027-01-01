---
module: M11
title: Marks entry — typing an exam's marks, quickly, and handing them in
roles: [teacher, class_teacher, head_of_department, vice_principal, principal, admin]
abilities: [exam.marks.enter, exam.marks.all, exam.marks.reopen]
screens:
  - /exams/entry
keywords:
  - marks entry
  - enter marks
  - type marks
  - absent in exam
  - half marks
  - paste marks from excel
  - submit marks
  - reopen marks
  - marks locked
  - periodic test marks
  - notebook marks
  - enter grades
  - co-scholastic grades
audience: teachers, office
---

# Marks entry

**Examination → Marks entry.** You type each student's marks for one subject at a
time. Every row saves by itself.

## 1. Find your list

Pick the **exam** at the top. Only exams whose **date sheet is out** are listed,
because by then the marks each part is out of are fixed.

Each card is one **subject list**: the subject, the section, how many students have
all their marks (*28/40*), and where it stands:

| Card says | Means |
|---|---|
| **Not started** | No marks typed yet |
| **In progress** | Some marks typed |
| **Ready to submit** | Every student has every mark |
| **Submitted** | Handed in and locked |

**To do** hides submitted lists; **All lists** shows everything. With many
classes, narrow it with **Class**.

**Teachers see only the subjects and sections they teach**, as the office has set
them on *Timetable setup → Subject teachers*, and the class teacher every
subject of their own section. Heads of school see every list.

## 2. Type the marks

Click a card. There's one row per student, by roll number, and one column per part of
the result that is typed in — *Notebook out of 10*, *Term exam out of 80*.

| To | Do |
|---|---|
| Go to the next student | **Enter** (or ↓). At the last student, Enter goes to the top of the next column |
| Go back up | ↑ |
| Mark absent | Type **A** — it shows *AB* |
| Give half marks | **32.5** |
| Clear a mark | Empty the box |
| Copy marks from Excel | Copy the column (or several columns) in Excel, click the first student's box, paste |
| Give everyone the same notebook marks | Type the number in **Fill empty boxes with** above the column, press **Fill**. Only empty boxes change |
| Find one student | Type part of the name or roll number in **Find a student** |
| See who is left | Tick **Only students with marks missing** |

- A part marked **auto** — *Periodic test out of 10 · worked out from Periodic
  Test 1, Periodic Test 2* — is **never typed**. It is worked out from those tests'
  marks: each test's share, the best ones averaged if the school chose "best
  N", scaled to 10. It shows **—** until a test has that student's marks.
- **Total** adds it all up as you type. A total below the pass mark shows in
  **red**.
- A box that is wrong — *11* in a box out of 10, or *7x* — turns **red**, says why,
  and **is not saved** until you fix it. The rest of the class still saves.
- The bar at the bottom says **Waiting… / Saving… / Saved 10:42**. If the internet
  drops, your marks stay on screen and **Retry** sends them.

## 3. Submit

When every student has every box, press **Finalize and Submit**. The list is locked. **Next:
Science · VIII A ›** takes you straight to your next unfinished list.

A submitted list can be **reopened** only by the principal or the super admin (*Reopen*) if a mark
must change. **Why reopen?** has to be filled in; the teacher then submits it again.

## Closing the whole exam

Once **every** subject list of an exam is submitted, the principal or a head can
**Close marks entry** at the top of the lists. After that nothing in the exam
changes — no mark, no grade, and no list can be reopened — until someone opens it
again with **Why open it again?** filled in. Both are written to every list's
change log.

## A closed year

A session that has been closed (Academics → Promotion) is read-only: no mark
can be entered, submitted, reopened or closed in it, and the whole exam's marks
cannot be opened again. Somebody with *Reopen a closed session* has to open the
year first. See [Promotion](promotion.md).

## Changes

Under a list, **Changes** shows every mark or grade that was changed or cleared
after it had a value — the old value, the new one, who and when — and every
submit and reopen with its reason. A first entry is not a change. Nobody can
edit or delete this log.

## Worth knowing

- **Optional subjects** list only the students who chose them (Academics →
  Optional subjects). A **normal subject** taken off one student there leaves
  that student out of its list too.
- **A subject graded directly** (Art, say) has one **Grade** box a student. Type
  a grade on its scale — upper or lower case — and **AB** for absent (A may be a
  grade, so A alone is not absent here). The grades and what they mean are shown
  above the list. It opens once a grade scale applies to the subject
  (Examination → Grade scales).
- **A subject shown as a grade from marks** takes marks as usual; the **Grade**
  column beside the total shows the grade the total reaches, once the row is
  complete.
- A subject marked differently from its class — Physics 70 + 30 — shows its own
  "out of" in the columns.
- Permissions (System → Permissions): *Marks entry* opens the page; *Enter marks
  for every class* shows every list instead of your own; *Reopen submitted
  marks* unlocks one.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "No subject list of yours is in …" | You aren't named as the teacher of any subject in that exam | Ask the office to add you on Timetable setup → Subject teachers |
| No exam in the list | No exam's date sheet is out yet | The office puts it out on Exams |
| "Notebook is out of 10." | The number is more than the box allows | Correct it |
| "Type marks like 32 or 32.5, or A for absent." | Letters or symbols in a box | Type a number, or A |
| "1 student still has marks missing." | Submitting with an empty box | Fill it, or type A for absent |
| "… were submitted by … Ask for them to be reopened" | The list is locked | Ask the principal to Reopen it |
| "Say why the list is being reopened" | *Why reopen?* is empty | Write the reason, then Reopen |
| "Marks entry for … was closed on …" | The whole exam is closed | Ask the principal to open it again |
| "… subject lists are not submitted yet" (on Close) | Some lists are still open | Submit them first |
| "… is graded, but no grade scale applies…" | No scale covers this subject and class | Ask the admin to set one up on Grade scales |
| Periodic test shows — | The test that feeds it has no marks for that student yet | Enter that test's marks first |
