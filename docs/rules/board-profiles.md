# Board profiles — where the numbers come from

ADR-019 makes a board's rules data; ADR-015 says every number that data holds
must name its source. This file is the register of those sources.

## Status

**Nothing here is verified yet.** The starting points shipped in
`database/data/board-profiles.php` are the commonly published schemes, written
down so a school has somewhere to begin. Before a school makes a result on one,
the exam controller checks each number against the board's **current**
circular and writes that circular's reference on the version (the *Circular*
box on System → Board rules). Until then the version's reference says
*Unverified*.

| Starting point | Rule | Value | Source to check | Verified by / on |
|---|---|---|---|---|
| CBSE · Secondary (IX–X) | Aggregate on best N subjects | 5 | CBSE scheme of studies, secondary, current year | — |
| | Compartment in up to | 2 | CBSE examination bye-laws / supplementary exam circular | — |
| | Attendance needed | 75% | CBSE examination bye-laws (eligibility) | — |
| CBSE · Senior secondary (XI–XII) | Aggregate on best N subjects | 5, English always counted | CBSE scheme of studies, senior secondary | — |
| | Compartment in up to | 1 | CBSE supplementary exam circular | — |
| | Attendance needed | 75% | CBSE examination bye-laws | — |
| CISCE · ICSE (IX–X) | Aggregate on best N subjects | English + best 4 others (5) | CISCE ICSE regulations, current year | — |
| | Attendance needed | 75% | CISCE regulations | — |

## What the engine does with them

- **best_of / always_counted** — the total and percentage (and so the rank and
  the overall grade) are over the subjects always counted, then the best of the
  rest by percentage until there are N. Each subject line of a stored result
  says whether it was counted; the report card and tabulation star the ones
  that were not. **Passing is still every marked subject's own pass mark** —
  best-of changes the aggregate, not who passes.
- **compartment_limit / min_attendance** — filled into a new result on
  Results; the result keeps its own values after that.
- **report_card_design** — the design a result prints on when it does not
  choose one (M12-04).

Not yet expressed as rules, and to be added only with a circular in hand:
subject groups with group-wise minimums, grace marks, and rounding.

## Dates and locking (ADR-011)

A result is made on the version in force on the last day of its last exam, and
stores which version that was. Once a result is made on a version, the version
is read-only; a change is a new version from a later day, and a new version may
not start on or before the last day already decided by a made result on that
board. So a result made again gives the same answer, whatever has changed since
(`ResultEngineTest` — *makes a result the same again after the board's rules
change*).
