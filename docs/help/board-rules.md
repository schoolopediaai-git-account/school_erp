---
module: M01
title: Board rules — what the board means for results
roles: [super_admin, admin, principal]
abilities: [settings.board]
screens:
  - /settings/board
keywords:
  - board rules
  - board profile
  - best of five
  - best five subjects
  - CBSE rules
  - ICSE rules
  - compartment
  - attendance eligibility
  - circular
audience: office, principal, exam controller
---

# Board rules

**System → Board rules.** What the school's board means when a result is made:

| Rule | What it does |
|---|---|
| **Count the best … subjects** | The total and percentage count only the best N marked subjects. Empty: every marked subject counts |
| **Always counted** | Subjects in the total whatever their marks — English, where the board says so |
| **Compartment up to** | What a new result starts with for *Compartment up to* |
| **Attendance needed** | What a new result starts with for *Attendance needed* |
| **Report card design** | The card this board's results print on, when a result does not choose one |

The board itself is chosen on **School details**. A class can follow another
board — the school's own scheme for the primary classes, say — under *Which
board each class follows*.

## Dated, like the circulars

Rules are in **versions**, each **in force from** a day — the day the board's
circular takes effect — with the circular's reference beside it. A result uses
the version in force on the last day of its last exam.

Once a result has been made on a version it is **read-only**, so that result
reads the same for ever. When the board changes its scheme, **Start a new
version** from the day the change applies, and change what the circular
changed. A new version cannot start inside time a made result has already
decided.

## Starting points

With no rules yet, *Start from* offers the commonly published schemes — CBSE
secondary and senior secondary, ICSE, and *every subject counted*. **They are
not checked against this year's circular.** Check every number, put the
circular's reference in, then save.

## On the report card

A subject left out of the total is starred (*), with a line under the marks:
*Not counted in the total and percentage.* Passing does not change: a student
still needs every subject's own pass mark.

## When something does not work

| Message | What to do |
|---|---|
| "Results have been made on this version, so it cannot change." | Start a new version from the day the change applies |
| "Results up to … were made on the earlier rules." | Choose a later day for the new version |
| "This board already has rules from …" | Open that version instead, or choose another day |
| "Give the day these rules start from." | Fill in *In force from* |
