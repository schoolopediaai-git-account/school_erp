# Transfer certificate — the rules the system follows

M14-01 (Spec), for M14-02 / M14-03 / M14-07. **Status: proposed, not yet signed
off.** Every rule below was decided while building the module, from the owner's
request and the school's previous certificate. None has been checked by the
school's exam controller or principal yet. Until someone signs this file, treat
each line marked *Assumption* as an open question.

| Signed off by | Role | Date |
|---|---|---|
| — | Principal | — |
| — | Office / exam controller | — |

## The layout

- The **standard** layout (`resources/views/pdf/tc/standard.blade.php`) prints
  the 23 numbered items of the school's previous TC, in the same order, with
  the heading *Affiliation No., School Code, TC Sl. No., Admission No., PEN*
  and the footer *Signature of Class Teacher · Checked by (full name and
  designation) · Principal (Seal)* and *"Note: Duplicate T.C. will not be
  issued."*
- The layout is chosen by the **board profile** (System → Board rules →
  *Transfer certificate layout*, stored as `tc_format`). None chosen means
  standard. A board with a different TC gets a new entry in
  `App\Support\Printing\TcFormats` and a new Blade file. No code checks the
  board's name (ADR-019).
- *Source to check:* CBSE Affiliation Bye-Laws, the TC format appendix. This has
  not been checked against the current bye-laws yet. The wording follows
  the school's previous certificate.

## How each item is filled

Everything is **prefilled and editable** until the TC is issued. After that,
nothing changes.

| # | Item | Filled from |
|---|---|---|
| — | PEN | `students.pen` |
| 1 | Name of pupil | the student's full name |
| 2 | Mother's name | the family's mother |
| 3 | Father's / Guardian's name | the family's father, else the primary-contact guardian who is not the mother |
| 4 | Nationality | the nationality list's label |
| 5 | SC / ST | the category list's label (General, SC, ST, OBC…) |
| 6 | First admission, with class | `students.admission_date` + the class of the **earliest enrolment** |
| 7 | Date of birth | `students.dob`; figures and words are both made from the one date when printed (*"Twenty Sixth June Two Thousand Twelve"*) |
| 8 | Class last studied | the class of the **latest enrolment**: roman figures and ordinal words (*"VIII (Eighth)"*); a class that is not numbered (Nursery, LKG) prints its name |
| 9 | Last examination and result | the latest **published** result: *"<report title> <session> — Passed / Failed / Compartment"*. Blank when none is published |
| 10 | Failed in the same class | years enrolled in the last class, minus one, plus one if the latest published result in that class is a fail. *"No"*, *"Yes, once"*, *"Yes, twice"* |
| 11 | Subjects studied | the last class's core subjects plus the student's own optional choices for that session. Only subjects ticked for *Transfer certificate* on Subjects are included (a school's own subject is off by default). They follow the order of the class's latest exam in that session, as set on Exam subjects. Subjects not placed there follow in the Subjects list order. The office does not pick anything. It can remove, add or reorder |
| 12 | Qualified for promotion | from the result: Passed → *"Yes, to IX (Ninth)"* (the next active class by sequence); Failed / not eligible → *"No"*; Compartment → *"Subject to passing the compartment examination"*. Blank without a result |
| 13 | Dues paid up to | the last month covered by fully paid instalments of the last session. Each instalment covers the months until the next one falls due, and the last covers the session's last month. *"Nil"* when nothing is paid, *"No fees charged"* when there was nothing to pay |
| 14 | Fee concession | the student's concession type + active concession grants of that session, by name. Otherwise *"No"* |
| 15 / 16 | Working days / present | the student's attendance in the last class, from the session's start to the day of leaving (or the session's end). Working days are the days they were marked. Present counts a half day as ½ |
| 17 | NCC / Scout / Guide | typed; default *"Nil"*, suggestions offered |
| 18 | Games / activities | typed; default *"-"* |
| 19 | General conduct | typed; default *"Good"*, suggestions offered |
| 20 | Date of application | typed; default today; cannot be in the future |
| 21 | Date of issue | typed; default today; cannot be in the future or before item 20 |
| 22 | Reason for leaving | typed; default *"Parent's request"*, suggestions offered |
| 23 | Other remarks | typed; default *"-"* |

*Assumption:* item 12 follows the latest published result even when the student
has already moved up a class. For example, a pupil leaving in May from Class
VIII whose last result was Class VII's annual prints *"Yes, to VIII"*. Some
schools write *"Promoted to VIII"* instead. Wording to be confirmed.

*Assumption:* working days (item 15) are the days the register was marked for
the student, not the days the school was open. For a mid-year admission this
counts only from their first day.

## Issue is refused when

- Any of these is empty: pupil's name, date of birth, class last studied, both
  dates, reason for leaving.
- **Fees are due** (the dues check). This means everything the student owes in
  any session that has fallen due **by the day of issue (today)**, with late
  fees worked out as the counter would charge them that day, less any advance
  the school holds for that session. Instalments that fall due after today do
  not count. The date typed on the certificate is ignored for this check, so
  a back-dated TC cannot skip an instalment.
  - *Assumption:* instalments not yet due do not block the TC and **stay on the
    ledger**. The fee module still shows them as owed. Whether leaving should
    cancel them is a fee rule for the accountant (M08-01) and is not built.
- **Override:** someone with *Issue a TC with fees due* (`students.tc.dues`,
  admin and principal by default) may issue anyway **with a reason**. The
  amount and the reason are kept on the TC and written to the activity log.
  Under the RTE Act (section 5), the head teacher must issue the TC as soon as
  a child in classes I–VIII moves schools. This override is how the school
  meets that when fees are still due. The school should confirm this rule.

## On issue

In one transaction:

1. The next number in the school's **TC register** (`DocumentNumberService`,
   series `TC`, one series across all sessions, printed as `0001`). The counter
   moves inside the issue transaction, so a failed issue does not use up a
   number (gapless).
2. Everything printed is frozen into the TC (`data.print`): labels, values,
   the heading's numbers and the school's letterhead as it was that day.
3. The student's status becomes the school's *Transferred* value
   (`student_status` mapped to `TRANSFERRED`). Their latest enrolment becomes
   `LEFT`, so they drop off registers, marks lists and fee runs. The previous
   status and enrolment status are kept on the TC.
4. The PDF is made once and kept on the private disk with its SHA-256.

## Printing and reprinting

- Every print of an issued TC returns the kept file, byte for byte. If the
  file is lost, it is made again from the snapshot, which produces the same
  bytes, and the activity log records it.
- The first print is logged as *printed*. Every later one is a **reprint**:
  counted on the TC and logged with who and when.
- *Decision:* a reprint is **not** marked "Copy" or "Duplicate" on paper. It is
  the same document (M14-07's byte-identical requirement), and the reprint is
  visible only in the audit.
- A cancelled TC is not printed.

## Cancel

Needs Delete on the page (`students.tc:delete`) and a reason. The TC keeps its
number, which is never given out again. The student returns to the status they
had before the issue, but only if their status is still *Transferred*. The
enrolment goes back to what it was, but only if it is still `LEFT`. A new TC
can then be prepared, and it gets a new number.

## One live TC per student

A student can have only one draft or issued TC at a time. A second *Prepare*
opens the existing draft. The database enforces this with a unique key on
`live_student_id`, a generated column.
