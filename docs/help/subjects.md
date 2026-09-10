---
module: M04
title: Subjects and passing marks
roles: [super_admin, admin, principal, coordinator]
abilities: [subject.view, subject.manage]
screens:
  - /settings/subjects
keywords:
  - subject
  - theory
  - practical
  - passing marks
  - pass percentage
  - internal assessment
  - co-scholastic
  - elective
  - marks scheme
  - class subject
audience: office
---

# Subjects and passing marks

## What this screen is for

It holds what the school teaches, whether each subject is examined as **theory**,
**practical** or **both**, and the marks it takes to pass. The examination and
marksheet modules read from here, so a subject that is wrong here is wrong on
every report card.

## Add a subject

**Subjects → Add subject.** Name and code are required; the code is short and
stable (`SCI`, `SOC_SCI`) because reports and imports use it, and it should
survive a rename. The short name is what fits in a marksheet column.

**Examined as** decides which marks boxes appear:

| Choice | Boxes you get |
|---|---|
| Theory only | Theory max and pass, plus internal assessment |
| Practical only | Practical max and pass, plus internal assessment |
| Theory and practical | All three |

**Kind** decides whether it is marked at all. *Scholastic* subjects carry marks.
*Co-scholastic* ones — work education, art, health — carry a grade, and the
marks boxes disappear because there are none.

Changing a subject from *Theory and practical* to *Theory only* **clears the
practical marks**. That is deliberate: otherwise a marksheet keeps printing a
paper nobody sat.

## Passing marks

Set them per component. A pass mark higher than its maximum is refused — that is
not an edge case, it is a whole class failed by a typo.

The list shows the result the way a board states it: `80 + 20 · pass 33` and
`33% to pass`.

## When one class marks it differently

CBSE marks Class X English at 80 + 20 internal and Class VI English out of 100.
One number cannot be both, so:

1. Press **Classes** on the subject's row.
2. Tick the classes that teach it.
3. On any class, press **Set own marks** and type only the numbers that differ.

**A box you leave empty means "use the subject's number"**, not zero. A class
with its own numbers is marked *Own marks* in the list; **Use default** puts it
back on the subject's scheme.

## Removing a subject

A subject that runs in a class **cannot be deleted** — take it off those classes
first. Otherwise a marksheet would silently lose a column and nobody would have
decided to remove it.

Untick **Active** on a subject you no longer teach. It stays on the classes that
already run it and stops being offered on new ones.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "Theory pass marks cannot be more than the theory maximum" | Nobody could pass | Check both numbers |
| "Another subject already uses that code" | Codes are unique | Pick a different code, or edit the existing subject |
| "A subject code is letters, digits and underscores" | `SOC SCI` has a space | Use `SOC_SCI` |
| ":name runs in N classes" | You tried to delete a subject in use | Take it off those classes first, or just untick Active |
| "Pass marks cannot be more than N" (on a class) | The override is above the maximum in force for that class | Set the maximum too, or lower the pass mark |
