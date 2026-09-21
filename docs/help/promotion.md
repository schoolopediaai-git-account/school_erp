---
module: M07
title: Promotion — moving the school up a class, and closing the year
roles: [super_admin, admin, principal]
abilities: [sessions.rollover, session.reopen]
screens:
  - /academics/promotion
keywords:
  - promotion
  - promote
  - detain
  - rollover
  - session rollover
  - next class
  - new session
  - passed out
  - close session
  - reopen session
  - academic year end
audience: office, principal
---

# Promotion

**Academics → Promotion.** The end of the year: every student moves into their
class for the new session. It is the largest single change the school ever
makes to its own records, so it happens in three steps and nothing moves until
somebody has read the list and approved it.

The admin and the principal do this. It is not a teacher's screen.

## Before you start

- the year's results are made and published (**Examination → Results**);
- the new session exists (**System → Academic sessions**), with its dates;
- classes have a teaching order — the *sequence* on **Academics → Classes** is
  what decides which class comes next. If VII and VIII have the same sequence,
  the promotion cannot tell which is above which.

## 1. The rules

**New move** asks four things:

| Box | What it means |
|---|---|
| The year that is ending | The session students are leaving |
| Students move into | The new session. It must start after the old one, and must not be closed |
| Decided by which result | The result whose pass and fail decides who goes up. Leave it empty in a junior school where everybody is promoted |
| A student with a compartment | Promote, or keep in the same class — your school's rule |
| A student with no result | Promote, keep, or leave out — joined late, or no result was made for their class |

There is also **copy this year's class and subject teachers into the new year**:
a starting point for the new routine, not a decision. Change them as staff move.

Changing any of this clears the list, because the list was worked out from the
old rules.

## 2. The list

**Make the list** reads every active student in the old session and writes down
where they go. Nothing moves. What it decides:

| The result says | What happens |
|---|---|
| Passed | Up to the next class |
| Compartment | Your rule — promote by default |
| Not passed | Stays in the same class |
| Not eligible — attendance | Stays in the same class |
| Marks missing | Left out, so nobody is promoted on an unfinished result |
| No result at all | Your rule — promote by default |

A student in the **last class of the school** — the highest sequence — is marked
*passed out*. They get no class in the new session, and their status becomes
inactive. There is nowhere above class XII.

The section carries over by name: VII A becomes VIII A, if VIII has an A. If it
does not, the student arrives with no section and is given one later.

**Every student can be decided on their own.** The list shows one class at a
time (*Class this year*); in each student's row:

| Box | Choose |
|---|---|
| **What happens** | Promoted · Stays in the same class · Passed out · Left out |
| **Class next year** | For a promoted student: any class — the next one is chosen for you; pick another for a double promotion, or a class the school is moving them to |
| **Section** | Any section of that class, or *Not yet* to give one later |

Each change saves at once. A row changed by hand says *changed by hand* and **is
kept if the list is made again** — re-running the list after a late result
does not undo an hour of corrections. **undo** beside it puts that student back
to what the result decides.

**Several at once:** tick students (the box in the heading ticks the whole
class shown), then choose *What happens* — and for a promotion the class, and
the section — and **Apply to the ticked**. *Back to the result's decision* undoes
them all.

Changing a row un-approves the list. Somebody reads it again.

## 3. Approve, then move

**Approve the list** records who read it. **Move everybody** then writes one
enrolment per student in the new session:

- roll numbers are **not** carried over. They are given out again once the
  class has settled — a promoted class is rarely in the same order;
- stream and house are carried over;
- marks, results, attendance and fees stay where they are, in the old year.
  Promotion does not touch them;
- it is safe to run again. A student already moved is left alone, so a
  connection that drops half way through 1,200 students loses nothing.

## Closing the year

A closed year is **read-only**: its exams cannot be set up or deleted, its
marks cannot be entered, reopened or closed, its results cannot be made,
published or remarked, and its seat plans cannot be generated. Everything can
still be read and printed.

Close it once the results are published and everybody has moved.

You cannot close the year the school is still working in. Make the new session
the default first (**System → Academic sessions**), then close the old one.

**Reopen** needs its own permission — *Reopen a closed session* — because a
report card that was printed will no longer match if a mark changes behind it.
Give it to the principal and nobody else.

## What it refuses, and why

| Message | Why |
|---|---|
| *Choose the session students move into — a different one* | The two sessions are the same one |
| *The new session starts before the one that is ending* | The dates are the wrong way round; check **Academic sessions** |
| *That move is already set up* | One move per pair of sessions. Open the one that exists |
| *Make the list first, then read it and approve it* | Approval is of a list, and there is no list yet |
| *The list has to be approved before anybody moves* | The whole point of the screen |
| *This rollover has already run* | A move that has run is the record of what happened. Set up a new one if something else has to change |
| *Make another session the default before closing this one* | Closing the year everybody is working in would leave nowhere to write |
| *:name is closed. Its marks and results cannot change until somebody reopens the session* | The year is shut. Reopen it, or make the change in the current year |

## What is not here yet

Fees, library and transport have their own year-end steps and arrive with those
modules. Promotion today moves students and closes the exam side of the year.
