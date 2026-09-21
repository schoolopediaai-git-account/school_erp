---
module: M12
title: Results and report cards — making, checking, publishing, printing
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, class_teacher]
abilities: [exams.results, results.manage, results.remarks]
screens:
  - /exams/results
keywords:
  - result
  - report card
  - marksheet
  - rank
  - merit list
  - compartment
  - tabulation
  - publish result
  - remark
  - weightage
  - term result
  - annual result
audience: office, principal, class teachers
---

# Results

**Examination → Results.** A result is what goes on a report card — *Term 1*,
*Annual*. The admin and the principal set results up, make them and publish
them. Heads and class teachers read them, and the class teacher writes each
student's remark.

## Setting a result up

**Add result**:

| Box | What it means |
|---|---|
| Name | *Term 1*, *Annual* |
| Report card heading | What the card is headed; the name if empty |
| Exams and their weight | The exams it is made from — *Term 1* 40 and *Term 2* 60, or one exam at 100 |
| Classes | The classes it is for |
| Compartment up to | How many subjects a student may fail and still get a compartment. Empty: no compartment |
| Attendance needed (%) | Below this, a student is *not eligible*. Empty: no rule |

## How it is worked out

- **A subject's marks** are the weighted average of its exams. With *Term 1* 40
  and *Term 2* 60, 90 and 80 out of 100 make **84 out of 100**. Absent counts as
  nothing. A subject on the report card but in none of the exams is left off.
- **The total** is the sum of the marked subjects; the **percentage** is that
  total over their maximum. Subjects graded directly are shown but not added.
- **Grades** come from **Grade scales**: a marked subject on its marks scale, a
  graded subject from its last exam.
- **Passing:** every subject with a pass mark (Subjects → Pass marks) must reach
  it. Graded subjects and subjects without a pass mark do not decide it.
  - All passed: **Passed**.
  - Failed in no more subjects than the compartment limit: **Compartment**.
  - Otherwise: **Not passed**.
- **Marks missing** anywhere: the result is not decided yet.
- **Rank** is given to those who passed, by percentage. Equal percentages share a
  rank, and the next one skips — 1, 1, 3. The rank in the section is shown too.

## Making and publishing

1. Once the marks are in, **Make results**. Everything is worked out and stored.
2. **Open** it to check the class — the tabulation shows each subject, the total,
   percentage, grade, rank and result. *missing* shows where a mark is not in.
3. Fix marks on Marks entry if needed, then **Make again**. Remarks are kept.
4. **Publish**. A published result is read-only and is what the app shows;
   **Unpublish** to change it.

A result is stored when it is made. Changing a mark afterwards changes nothing
until the result is made again.

## Remarks

The **class teacher** of a section writes the remark beside each student and
presses **Save**. The admin and principal can write any. Remarks are closed once
the result is published.

## Report cards

- **Report card ↗** beside a student opens their card as a PDF.
- **All report cards (PDF)** asks for the whole class — or the chosen section —
  in one file, a page each. A class is forty pages of PDF, so it is **built in
  the background**: the file appears under **Report card files** as *Waiting*,
  then *Ready*, and **Download** opens it. The page refreshes itself while one
  is being built.
- A built file is kept for **a week**; a download link lasts **30 minutes**.
  Making it again takes seconds.
- Five files can be waiting at once. If they stay *Waiting for the queue*, the
  school's cron is not running — see docs/DEPLOY.md.

The top of the card is the school's **letterhead** — the print header uploaded
on **Settings → School details**, or, without one, a header made from the
school's logo, name, address, contact and affiliation. The same letterhead is
used on everything the school prints.

What the card prints, and in what order, is its **design**: choose one under
*Report card design* when setting the result up, or leave it empty for the
school's default. **Report card designs** at the top of Results makes and
changes them — see [Report card designs](report-card-designs.md). The standard
design shows the school, the student, each subject by report card part with its
marks in each exam, the grades, total, percentage, rank, result, attendance and
the remark, with lines for the class teacher and principal to sign.

## The class at a glance, and the office's sheets

Above the tabulation, **Class summary** (closed until you open it) gives the
whole class and each section — how many appeared, passed, got a compartment or
did not pass, the pass percentage, the average and the highest — and each
subject: pass percentage, average, highest, lowest, how many were absent and
how many got each grade.

These figures are worked out when the result is **made**, not on every visit,
and the line *Figures as of …* says when. They are rebuilt every night as well.
If a number ever looks older than the result, make the result again — or ask
whoever runs the server to run `php artisan exams:rebuild-summary`.

A subject with no pass mark (Moral Science, say) shows no pass percentage: it
passes and fails nobody.

The buttons beside the class:

| Button | What you get |
|---|---|
| **Tabulation sheet** | The class on one landscape page: a student a row, a subject a column (short codes, with a key underneath), total, %, grade, rank, result, the class's figures and lines for the class teacher, exam controller and principal to sign |
| **Consolidated** | Every result made this session side by side — *Term 1*, *Term 2*, *Annual* — marks, %, grade and result for each, one line a student |
| **All report cards (PDF)** | Built in the background; see *Report cards* above |

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "Make the results before publishing them." | Not made yet | Make results first |
| "… is published. Unpublish it …" | It is read-only | Unpublish, change, make again, publish |
| *Marks missing* for a student | A mark or grade is not in | Enter it on Marks entry and make again |
| No grade shown | No grade scale applies | Set one on Grade scales |
| "The remark is written by the class teacher." | You are not this section's class teacher | Ask the class teacher, or the principal |
| A file stays *Waiting for the queue* | Nothing is draining the queue | Check the cron entry that runs `schedule:run` |
| "Nobody in that class has a result." | The result was not made for that class | Make the results, then ask again |
| A download link says the page has expired | Links last 30 minutes | Press Download again |
| *Class summary* is missing | The result has not been made for this class | Make the results |
| Tabulation sheet or Consolidated opens a "not found" page | Nobody in that class or section has a result yet | Make the results, or pick another section |
| "… is closed. Its marks and results cannot change …" | The year has been closed | Reopen the session, or make the change in the current year — see [Promotion](promotion.md) |
