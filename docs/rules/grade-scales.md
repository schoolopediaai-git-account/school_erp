# Grade scale templates — rule sources

**Status: unverified starting points.** ADR-019 and R-21 require every
board-derived number to carry a circular reference. The templates in
`database/data/grade-scales.php` do not have one yet. They are the common
reading of each scheme, offered on Examination → Grade scales so a school does
not type eight bands by hand. The screen tells the user to check each one
against the board's current circular before saving, and every version has a
**Reference** box for the circular it follows.

A template only fills the form. What decides a grade is the school's saved
scale and the version in force on the exam's first day (ADR-011).

| Template key | Board | Kind | Bands | Circular reference | Verified by | Date |
|---|---|---|---|---|---|---|
| `cbse-scholastic-8` | CBSE | Marks → grade | A1 91 · A2 81 · B1 71 · B2 61 · C1 51 · C2 41 · D 33 · E below 33 | _to be added (M11-01)_ | — | — |
| `cbse-coscholastic-3` | CBSE | Direct | A · B · C | _to be added (M11-01)_ | — | — |
| `cbse-coscholastic-5` | CBSE | Direct | A · B · C · D · E | _to be added (M11-01)_ | — | — |
| `icse-supw` | CISCE | Direct | A · B · C · D · E | _to be added (M11-01)_ | — | — |
| `percentage-five` | Any | Marks → grade | A 80 · B 60 · C 45 · D 33 · E below 33 | School's own scheme | — | — |
| `primary-descriptive` | Any | Direct | A+ · A · B · C · D | School's own scheme | — | — |

## How the numbers are read

- A band runs from its percentage up to the next band's. 90.5% is **A2** on
  the CBSE template, because A1 starts at 91. The percentage is not rounded
  first.
- The percentage is of the subject's total in that exam.
- A band marked **needs improvement** has not passed.

## How to change a template

1. Edit the entry in `database/data/grade-scales.php`. A revised scheme gets a
   new key, so a scale started from the old one still says where it came from
   (`grade_scales.pattern`).
2. Fill in this table: circular number and date, who verified it, and when.
3. `tests/Feature/GradeScaleTest.php` → *ships only templates that would save*
   checks that every template is one the service accepts.
