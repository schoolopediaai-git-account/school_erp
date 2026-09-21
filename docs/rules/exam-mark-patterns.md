# Exam marks distribution patterns — rule sources

**Status: unverified starting points.** ADR-019 and R-21 require every
board-derived number to carry a circular reference. The patterns in
`database/data/mark-patterns.php` do not have one yet. They are the common
reading of each scheme, offered on Examination → Marks distribution so a school
doesn't type four parts for fifteen classes by hand. The screen tells the user
to check each one against the board's current circular before saving.

Nothing in the application decides a result from these. A pattern only fills
the form; what the school saves is what counts. The school's board only
changes the order of the list.

| Pattern key | Board | Parts | Circular reference | Verified by | Date |
|---|---|---|---|---|---|
| `cbse-6-8-term` | CBSE | Periodic test 10 (from periodic tests) · Notebook 5 · Subject enrichment 5 · Term exam 80 | _to be added (M11-01)_ | — | — |
| `cbse-9-10` | CBSE | Periodic test 5 (best two) · Multiple assessment 5 · Portfolio 5 · Subject enrichment 5 · Written exam 80 | _to be added (M11-01)_ | — | — |
| `cbse-11-12` | CBSE | Theory 80 · Practical / internal assessment 20 (subject-wise variations) | _to be added (M11-01)_ | — | — |
| `icse-9-10` | CISCE | Written exam 80 · Internal assessment 20 (Group III usually 50 + 50) | _to be added (M11-01)_ | — | — |
| `isc-11-12` | CISCE | Theory 70 · Practical / project 30 (subject-wise variations) | _to be added (M11-01)_ | — | — |
| `term-with-tests` | State / private | Unit tests 20 (from unit tests) · Term exam 80 | School's own scheme | — | — |
| `written-internal` | Any | Written exam 80 · Internal assessment 20 | School's own scheme | — | — |
| `written-100` | State / private | Written exam 100 | School's own scheme | — | — |
| `primary-oral` | Any | Written 40 · Oral / activity 10 | School's own scheme | — | — |
| `test-paper` | Any | Test paper 40 | School's own scheme | — | — |

## How to change a pattern

1. Edit the entry in `database/data/mark-patterns.php`. A revised scheme gets a
   new key, so a distribution started from the old one still says where it came
   from (`exam_components.pattern`).
2. Fill in this table: circular number and date, who verified it, and when.
3. `tests/Feature/ExamSetupTest.php` → *ships only patterns that would save*
   checks that every pattern is one the service will accept.
