---
module: M11
title: Exams, marks distribution and exam subjects — setting up an exam, how it is marked, its papers and its date sheet
roles: [super_admin, admin, principal]
abilities: [exams.setup, exams.marks, exams.papers, exams.view]
screens:
  - /exams
  - /exams/marks
  - /exams/subjects
keywords:
  - exam
  - exam setup
  - exam subjects
  - date sheet
  - maximum marks
  - theory practical internal
  - periodic test
  - half yearly
  - term exam
  - exam schedule
  - exam clash
  - copy papers
  - marks distribution
  - mark distribution
  - periodic test notebook subject enrichment
  - internal assessment
  - theory practical
  - cbse pattern
  - icse pattern
  - isc pattern
  - state board pattern
audience: office, principal
---

# Exams, marks distribution and exam subjects

Three pages under **Examination**, for the admin and the principal:

- **Exams** — the exams this session holds, the classes that sit each one, and
  whether its date sheet is out.
- **Marks distribution** — what each class's result in an exam is made of:
  *Periodic test 10 + Notebook 5 + Subject enrichment 5 + Term exam 80*.
- **Exam subjects** — for one exam and one class, every paper: is the subject in
  the exam, what it is marked out of, and when it is sat.

Marks entry, results and report cards come next and will join the same group.

## 1. Add an exam

**Exams → Add exam.**

- **Name** — what the school calls it: *Half Yearly*, *Periodic Test 1*.
- **Short code** — optional; it is made from the name (*HALF_YEARLY*).
- **Kind** — unit test, periodic test, term exam, pre-board, practical exam or
  other. It groups like with like; no weightage hangs off it.
- **Term** — Term 1, 2, 3 or none.
- **Starts on / Ends on** — inside the session. Every paper has to be dated
  inside these days.
- **Classes that sit it** — tick them, or **All**.

An exam starts as a **draft**: only the office sees it.

## 2. Decide how it is marked — Marks distribution

**Marks distribution** works **one class at a time**. Pick the exam at the top;
the classes are listed on the left (on a phone, in the *Class* box), each with
✓ and what it is out of, or **Not set**. The page opens on the first class that
is not set.

1. **Pick a pattern card.** A class with nothing set shows a few patterns, the
   one made for that class marked **Suggested** — for Class VII in a CBSE
   school, *CBSE · Classes VI–VIII*. One click fills in its parts. *Show more
   patterns* lists the rest; *Or start with a blank list* starts empty.

   | Pattern | Parts |
   |---|---|
   | CBSE · Classes VI–VIII · term exam | Periodic test 10 · Notebook 5 · Subject enrichment 5 · Term exam 80 |
   | CBSE · Classes IX–X | Periodic test 5 (best two) · Multiple assessment 5 · Portfolio 5 · Subject enrichment 5 · Written exam 80 |
   | CBSE · Classes XI–XII | Theory 80 · Practical / internal assessment 20 |
   | ICSE · Classes IX–X | Written exam 80 · Internal assessment 20 |
   | ISC · Classes XI–XII | Theory 70 · Practical / project 30 |
   | Term exam with unit tests | Unit tests 20 · Term exam 80 |
   | Written 80 + internal 20 | Written exam 80 · Internal assessment 20 |
   | One paper out of 100 | Written exam 100 |
   | Primary · written and oral | Written 40 · Oral / activity 10 |
   | Unit or periodic test · one paper | Test paper 40 |

   Patterns follow the usual board schemes. **Check the numbers with your exam
   controller before saving** — boards revise them by circular.
2. **Check the parts.** Each row is a **Part** name, its **Marks**, and what it
   is **Counted as**:
   - **Exam paper** — written in this exam, on the date sheet. Only one.
   - **Practical** — a practical or lab exam.
   - **Class work** — notebook, project, subject enrichment, given by the teacher.
   - **From earlier tests** — periodic or unit tests already held. The tests the
     class has sat are ticked for you; untick any that should not count. With
     more than one, *Count the best N* averages only the best.

   The coloured bar and **Out of** at the top change as you type. **+ Add a
   part** adds a row, **✕** removes one.
3. **Save Class VII.** *Not saved yet* shows until you do; *Undo changes* goes
   back to what was saved.
4. **Same marks for other classes?** Under a saved class, tick the classes that
   are marked the same way — *Tick the ones not set* ticks every class still
   waiting — and **Copy**. A class that already had marks is replaced; its
   subjects keep their own numbers for any part with the same name.

*Use a pattern* on a saved class shows the cards again; *Clear* removes the
class's marks. One subject marked differently — Physics 70 + 30 — is changed on
**Exam subjects**, not here. Once the date sheet is out the marks are fixed —
**Back to draft** on Exams to change them.

## 3. Set its papers

**Exam subjects** (or **Set papers** on the exam). Pick the **exam** and the
**class** at the top — each class says how far along it is, *6 of 9 set ·
4 dated*.

**Only subjects ticked for *Exams and marks entry* on Subjects are listed**, and
only those the class runs. A subject you do not want examined — Library, say —
is unticked there, and it disappears from every exam here.

For each subject:

| Column | What it holds |
|---|---|
| **In exam** | Tick to put the subject in this exam for this class |
| **One column per part** | The class's distribution — *Periodic test of 10*, *Term exam of 80*. **Blank** marks the subject the same way. Type a number where this subject differs (Physics *Theory 70*, *Practical 30*), or **0** where it has no such part |
| **Total** | The sum, and the **pass marks** — the subject's pass percentage of this total, rounded up. 33% of 80 is **27** |
| **Date** | Inside the exam's days. Sundays and holidays are refused |
| **Time** | Start and end, or neither |

- **Every row saves itself** a moment after you stop typing in it. *Saved 10:42*
  appears under the subject; a problem appears there in red, and what you typed
  stays so you can fix it.
- A class with **no marks distribution** yet shows a note and a link — subjects
  and dates can still go in.
- A **graded** subject (Subjects → *Result as: Grade*) has no marks — only a date.

### Clashes

One class cannot sit two papers at the same time — in this exam or any other
exam of the session. The message names the paper already in that slot.
**Two subjects of one option group** — Sanskrit or French — **can** share a slot,
because each student sits only one of them. Different classes can always sit at
the same time.

### Copy to other classes

**Copy to other classes** sends this class's papers to the classes you tick:
each subject's own marks (matched to the other class's part of the same name),
and with **Dates and times too**, the schedule as well. Only subjects the other
class is examined in go across. A date that would clash in
another class is left for that class to set — the message says how many.

## 4. Put the date sheet out

**Exams → Put the date sheet out.** It is refused while a class has **no marks
distribution**, a paper with something to sit has **no date**, or a marked paper
is **out of 0** — the message says how many. A result made only of class
assessment and earlier tests needs no date. Once out:

- teachers see it in the mobile app;
- a change to a row is seen the moment it saves;
- the exam cannot be removed. **Back to draft** takes it back first.

## Worth knowing

- **Grade scales are set on Examination → Grade scales** (see *Grade scales*).
  Weightage across terms arrives with the result engine.
- An exam's days cannot be moved so that a dated paper falls outside them, and a
  class cannot be taken out of an exam while it has papers — take them out on
  Exam subjects first.
- Pages and who can use them are on **System → Permissions**: *Exams*,
  *Marks distribution*, *Exam subjects*, and *Read the exam date sheet* for the app.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| A subject is missing from Exam subjects | Not ticked for Exams on Subjects, or the class does not run it | Tick *Exams and marks entry* on Subjects, and check the class |
| "The school is shut on … — Sunday …" | The date is a Sunday or a declared holiday | Pick another day |
| "… runs from … to …" | The date is outside the exam | Pick a day inside it, or change the exam's dates |
| "Class VIII already sits English from 09:00 to 12:00…" | Two papers overlap for one class | Move one of them |
| "Give the paper a start and an end time, or neither." | Only one time is filled | Fill both, or clear both |
| "N papers have no date yet" | Publishing a half-dated sheet | Date the rest |
| "Class VI has no marks distribution for this exam yet" | Publishing before every class is marked | Set it on Marks distribution |
| "Only one part can be the exam paper" | Two parts counted as *Exam paper* | Make the other *Practical* or *Class work* |
| "Class VI does not sit Periodic Test 2…" | A *From earlier tests* part, or a copy, names a test that class never sat | Untick that test, or set that class on its own |
| "The date sheet for … is out. Take it back to draft…" | Changing a distribution after publishing | *Back to draft* on Exams first |
| A marks column is missing on Exam subjects | The class has no such part | Add the part on Marks distribution |
| "Class VIII has N papers set in this exam" | Taking a class out that has papers | Untick them on Exam subjects first |
| "Teachers can already see this date sheet" | Removing a published exam | *Back to draft*, then remove |
