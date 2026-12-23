# Exam reports of the Sophia / Schoolopedia ERP — a study

**What this is.** A read of every exam and marks report in the old Schoolopedia
(Infix-derived) ERP, made by logging into the demo instance
(`demo.schoolopedia.co.in`) as admin and running each report against the
2025-26 marks. The owner wants these reports rebuilt so that "report same type
nikle": the printed output must look and add up the same. Each section says
what the report is for, its criteria form, its layout, how every number is
worked out (checked against the raw marks of the Marks Register), and its
quirks. Read [sophia-marks-register.md](sophia-marks-register.md) first — it
explains the exam → exam title → subject structure that every report here
reads.

**Date read:** 2026-09-30. **Instance:** demo only (the sandbox). **Session
read:** 2025-2026 (academic year id 7), which has real marks. Nothing was saved:
only report forms and dropdown endpoints were posted. The session was switched
with the header's year picker (`GET change-academic-year?id=7`), which is a
per-login view setting.

**Reference outputs** (the raw HTML each report produced) are listed in §9.
They are what our version is compared against.

> **How far it goes.** Every report on the menu was run. Nine produce
> output (All Marksheet only its headers) and are described from it; the six
> toolsheets, the filled 9-10 toolsheet, every Excel export and all seven
> Infix stock reports produce nothing on the demo (§2, §4). Anything marked *unverified* could not be
> checked from the data, and says why.

---

## 0. Before the reports: how the old ERP's reports get their data

Two families of reports sit under *Reports*:

1. **The school's own reports** (added for Sophia on top of Infix): UDISE, the
   toolsheets, the consolidated sheets, and the report cards 1-2 / 3-5 / 6-8 /
   9-12. They read the marks typed into the **Marks Register** (one box per
   student × subject × exam title) and work every figure out when printed —
   nothing is stored as a "result". (UDISE's total is the exception, §1.)
2. **Infix's stock reports**: Tabulation Sheet, Merit List, Custom Merit List,
   Progress Card, Custom Progress Card, Mark Sheet Report, Previous Result.
   They read Infix's own result tables (filled by Infix's *Exam Setup → Marks
   Register → Result* flow), which this school does not use. **None of them
   produces anything for 2025-26** — each answers with an error toast (§4).

The academic year is taken from the header's year picker for most reports; the
report cards and a few others carry their own *Academic Year* box.

Common ids for 2025-26 (year id 7), used in the examples below:

| What | Ids |
|---|---|
| Exams | 31 Term I, 32 Term II, 33 Half Yearly Examination, 34 Annual Examination, 35 Pre-Board, 36 All |
| Classes | 76 Nursery, 77 LKG, 78 HKG, 79 I … 83 V, 84 VI, 85 VII, 86 VIII, 87 IX, 88 X, 89 XI, 90 XII |
| Sections | 27 A, 28 B, 29 C, 45 D (VIII, IX); XI–XII: 30 Arts, 31 Commerce, 32 Science |
| Streams | 15 / 17 Sci-Bio, 16 / 18 Sci-Maths |

Exam titles (the *parts*) per class and exam in 2025-26
(`POST get-exam-title-list`):

| Class | Exam | Titles (id) |
|---|---|---|
| I, II | Term I | Periodic Test 1, Subject Enrich 1, Term 1 (I: 378–380) |
| I, II | Term II | Periodic Test 2, Subject Enrich 2, Term 2 (I: 430–432) |
| III–V | Term I | Periodic Test 1, Subject Enrich 1, Notebook, **Half Yearly** (III: 384–387) |
| III–V | Term II | Periodic Test 2, Subject Enrich 2, Notebook 2, Term 2 (III: 422–425) |
| VI–VIII | Term I | Periodic Test 1, Subject Enrich 1, Notebook, Term 1 (VI: 396–399) |
| VI–VIII | Term II | Periodic Test 2, Subject Enrich 2, Notebook 2, Term 2 (VI: 440–443) |
| IX, X | All | PT, MA, Port., SE, Annual Exam (IX: 408–412, X: 413–417) |
| XI | Half Yearly / Annual | Theory, Practical/IA (HY 420/421, Annual 452/453) |
| XII | Half Yearly / Pre-Board | Theory, Practical/IA (HY 418/419, PB 454/455) |

Nursery–HKG have no titles. XII has no students in 2025-26 on the demo (they
moved on), so XII outputs could not be produced.

---

## Overview

| # | Report (menu name) | Route | What it is for | Works on the demo? |
|---|---|---|---|---|
| 1 | UDISE Exam Report | `/udise-exam-report` | One line a student with the exam total and percentage, for the UDISE+ return | Runs; totals all 0 (§1) |
| 2a | Subject Wise (toolsheet) | `/consolidated-toolsheet-subject/toolsheet` | Excel sheet per class/section for teachers to fill marks subject by subject | No — "Student Not Found" |
| 2b | Grade Wise TS (All) | `/consolidated-toolsheet-grade/toolsheet` | Excel sheet of the graded (co-scholastic) subjects | No — "Student Not Found" |
| 2c | TS Grade 1-8 (CBSE NEW) | `/consolidated-toolsheet-grade-1-8` | Excel grade sheet, classes 1–8, new CBSE layout | No — "Student Not Found" |
| 2d | TS Subject 1-8 (CBSE NEW) | `/consolidated-toolsheet-subject-1-8` | Excel subject sheet, classes 1–8, new CBSE layout | No — "Student Not Found" |
| 2e | Co-Scholastic (1 to 2) | `/consolidated-toolsheet-grade-1-2/toolsheet` | Excel sheet of I–II domain grades, one domain subject at a time | No — "Student Not Found" |
| 2f | Co-Scholastic (3 to 8) | `/consolidated-toolsheet-grade-3-8/toolsheet` | Excel sheet of III–VIII co-scholastic grades | No — "Student Not Found" |
| 3a | All Marksheet | `/consolidated-marksheet` | One exam title's marks for a section, printable / blank for hand entry | Page yes; print is empty, export crashes |
| 3b | CON. Combine 11-12 | `/consolidated-marksheet-combine` | XI–XII: Half Yearly + Annual side by side per student, grand total, %, division | Yes |
| 3c | CON. 9-10 CBSE (20) | `/consolidated-marksheet-result-9-10` | IX–X: IA (20) + Board-pattern exam (80) per subject, one line a student | Yes |
| 3d | CON. TOOLSHEET 9-10 (FILLED) | `/consolidated-toolsheet-subject-filled-marks` | IX–X toolsheet (Excel) with the marks already in | No — "Student Not Found" |
| 3e | CON. All Class | `/consolidated-marksheet-result` | Any class, one exam: every title's marks, the term total and grade, per student block | Yes |
| 4a | Tabulation Sheet Report | `/tabulation-sheet-report` | Infix stock | No — "Please register marks for all students" |
| 4b | Merit List Report | `/merit-list-report` | Infix stock | No — "Your result is not found!" |
| 4c | Custom Merit List | `/custom-merit-list` | Infix stock | No — "Please Complete Custom Setup" |
| 4d | Progress Card Report | `/progress-card-report` | Infix stock | No — "result is not found … check mark register" |
| 4e | Custom Progress Card | `/custom-progress-card` | Infix stock | No — "At least you have to complete 3 terms results" |
| 4f | Mark Sheet Report | `/mark-sheet-report-student` | Infix stock | No — "result is not found … check mark register" |
| 4g | Previous Result | `/previous-class-results` | Infix stock: a student's result from the year before | See §4 |
| 5a | Report Card 1 & 2 | `/mark_sheet_report_1_2` | The printed report card, classes I–II | Yes |
| 5b | Report Card 3 to 5 | `/mark_sheet_report_3_5` | The printed report card, classes III–V | Yes |
| 5c | Report Card 6 to 8 | `/mark_sheet_report_6_8` | The printed report card, classes VI–VIII | Yes |
| 5d | Report Card 9 to 12 | `/mark_sheet_report` | The printed report card, classes IX–XII | Yes |

The dashboard menu has no other exam or marks report (checked against every
`href` on `/admin-dashboard`). *Online Exam Report* and *Exam Routine* do not
use marks and are left out.

---

## 1. UDISE Exam Report — `/udise-exam-report`

### 1.1 Criteria

| Field | Name | Required | Filled by |
|---|---|---|---|
| Academic Year | `academic_year` | yes | page load (all years) |
| Class | `class_id` | yes | page load — **the current session's classes**, whatever year is picked; the year box does not reload it |
| Section | `section_id` | no | `GET ajaxSectionStudent?id=<class>` |

**Search** posts to `POST /udise-exam-report-search` (a normal form post, the
page comes back with the table under the form). Without a section the whole
class is listed.

### 1.2 Output

A DataTable (search box, copy / Excel / CSV / PDF / print buttons), sorted by
the third column (Name):

| Admission Id | Class / Section | Name | Attendance | House | Exam. Total | Perentage |
|---|---|---|---|---|---|---|
| 8262 | VI / A | Aadrika Jain | 418 | RED HOUSE | 0 | 0.0% |
| 7334 | IX / A | Aadhya Soni | 336/434 | BLUE HOUSE | 0 | 0.0% |
| 6890 | XI / Science | Aanya Rathi | 380/430 | RED HOUSE | 0 | 0.0% |

- *Attendance* is the free-text attendance box of the Marks Register, printed
  as typed (`418` in VI, `336/434` elsewhere).
- *House* is the student's house.
- *Perentage* (sic) is printed with one decimal and a `%`.
- **Exam. Total is 0 for every student in every class and section of 2025-26**
  (VI-A, I-A, III-A, V-A, VII-A, VIII-A, IX-A, X-A, XI-Science all tried). The
  total does not read the Marks Register; it reads a store that this school
  never fills (most likely Infix's own result table — the same one the stock
  reports of §4 find empty). So the number cannot be reproduced from the data.
- Classes of the current year (2026-27) with students but no marks crash with
  *Division by zero* (the percentage is total ÷ full marks, and full marks is 0).
  Debug mode is on on the demo, so the crash shows a full stack trace.

### 1.3 What UDISE+ expects, and what this report does not give

The UDISE+ *Examination results* sections (per class, for the classes that
have a board or school-level final exam) ask for **counts**, not a list:

- students **appeared** and **passed**, by **gender** (boys / girls /
  transgender) and **social category** (General, SC, ST, OBC), for classes
  V, VIII, X and XII (and in current formats every class from I);
- for X and XII, the passed students **by percentage band**: up to 40 %,
  41–60 %, 61–80 %, above 80 % (UDISE+ 2023-24 wording; older DCF used
  <40, 40–60, 60–80, 80+).

The old report gives none of those counts: it is only the raw list from which
someone counts by hand, and its two useful columns are empty on this data.
A rebuild that must "match" it can only match the list layout; the counts
UDISE+ actually wants are an addition (§8).

Because the totals are 0, no UDISE count table could be reproduced from the
underlying data.

---

## 2. Toolsheets (Excel downloads)

A **toolsheet** is the school's name for the Excel sheet a subject teacher
fills (a "tool" of CBSE's assessment scheme): the class list down the side, the
exam titles (PT, NB, SE, Term …) across, one sheet per subject. The menu has six;
all six are criteria forms whose only output is a file download. **None of them
produced a file on the demo**: every combination tried — every class and
section of 2024-25, 2025-26 and 2026-27, with and without an exam, with each
subject type — was answered by a redirect back to the form and the toast
*"Operation Failed! Student Not Found."* The same class lists come up fine on
every other report, so the fault is in how these downloads look students up
(they appear to read the student's class from the old single-class columns,
not from the year's enrolment). What follows is therefore the form and the
download address of each; the sheet layout itself is *unverified* and must be
taken from a real file from the school (ask the office for one filled toolsheet
of each kind).

| Menu | Page title | Fields (all required unless said) | Download |
|---|---|---|---|
| Subject Wise | Tool-Sheet (Subject Wise) | Exam Type, Class, Section, Subject type (`2` ALL / `T` Theory / `P` Practical, default ALL) | **Download Blank Sheet** → `GET consolidated-marksheet-subject-download/{class}/{section}/{exam or 0}/{type}` |
| Grade Wise TS (All) | Toolsheet (Grade) | Exam Type, Class, Section | **Download Blank Sheet** → `GET consolidated-marksheet-grade-download/{class}/{section}/{exam}` |
| TS Grade 1-8 (CBSE NEW) | Tool-Sheet (Grade Wise 1-8) | Class, Section — **no exam**: one sheet for the whole year | **Search** posts `POST consolidated-toolsheet-grade-1-8-download` (`class_id`, `section_id`, `view_type=show`) into a new tab. A second button in the page script calls `consolidated-toolsheet-grade-type2-download/{class}/{section}`, which is a 404 |
| TS Subject 1-8 (CBSE NEW) | Tool-Sheet (Subject Wise 1-8) | Class, Section — no exam | **Search** → `POST consolidated-toolsheet-subject-1-8-download` (same fields), new tab |
| Co-Scholastic (1 to 2) | Co-Scholastic (1-2) | Exam Type, Class, Section, **Domain subject** (`ENG` English, `HIN` Hindi, `MATH` Mathametics (sic), `EVS`, `COMP` Computer, `GAME` Game, `AC` Art & Crafts, `DANCE` Dance) | **Download Blank Sheet** → `GET consolidated-marksheet-grade-1-2-download/{class}/{section}/{exam}/{domain}` |
| Co-Scholastic (3 to 8) | Co-Scholastic (3-8) | Exam Type, Class, Section | **Download Blank Sheet** → `GET consolidated-marksheet-grade-download-3-8/{class}/{section}/{exam}` |

Notes:

- Class, Exam and Section options come from the header's session (the page
  lists that year's exams and classes); sections from
  `GET ajaxSectionStudent?id=<class>`. No academic-year box.
- The **class ranges in the names are not enforced**: every class, Nursery to
  XII, is offered on every toolsheet, including "1-8" and "1 to 2".
- The Co-Scholastic 1-2 *domains* are the I–II report card's areas (§5.2):
  classes I–II grade English, Hindi, Maths, EVS … by sub-skills (reading,
  writing, speaking …), so the sheet is per domain.
- "Blank sheet" is the button text on all of them; the *filled* variant exists
  only for IX–X (§3.4).
- The subject-wise form's own action (`POST consolidated-marksheet-subject`,
  with `view_type=show`) is not used by any button; posting it lands on the
  dashboard.

For the rebuild the content of a toolsheet is predictable from the marks
distribution (§3.5 shows the same columns on screen): one row per student
(roll, admission no., name), for each exam title of the chosen exam a column
headed with its maximum (`PT (10)`, `NB (5)`, `SE (5)`, `Term 1 (80)`), and —
on the subject-wise sheet — one worksheet per subject. Treat that as the
target until a real file is seen.

Every other Excel export in the old ERP fails the same way on the demo
(*CON. All Class → Export*, *CON. 9-10 → Export*: "Student Not Found";
*All Marksheet → Export*: a 500 error, `ConsolidatedMarksheetExport` called
with one argument instead of two). So "Student Not Found" is the old ERP's
catch-all for a failed Excel build, not a data problem.

---

## 3. Consolidated sheets

### 3.1 The rules every consolidated sheet and report card shares

These were checked cell by cell against the Marks Register for VI-A Term I
(600 subject totals), VI-A Term II (592), I-A Term II (312), III-A Term I (450),
IX-A All (306) and XI-Science Half Yearly — **no mismatch**:

1. **A subject's exam total is the plain sum of its exam titles' marks**, as
   typed. No weighting, no scaling: VI Term I = Periodic Test 1 (10) +
   Subject Enrich 1 (5) + Notebook (5) + Term 1 (80) = 100. Class I Term II =
   PT 2 (10) + SE 2 (10) + Term 2 (80). IX All = PT (5) + MA (5) + Port. (5) +
   SE (5) + Annual Exam (80). XI = Theory + Practical/IA.
   *Example (VI-A, Aadhya Suman, Term I, English):* 7 + 5 + 5 + 46 = **63**.
2. **Any non-number in any part blanks the subject**: `AB`, `ML`, `20/ML`,
   `15/ML`, `18/20 ML` → the subject's total **and** grade print `--` on the
   consolidated sheets and `-` on the report cards. The parts themselves are
   printed as typed. There is no "absent counts as 0" and no medical-leave
   rule. *Examples:* I-A Aaradhya Yogi, Term II English: PT-2 `AB`, SE 10,
   Term 2 76 → total `--`, grade `--`; VI-A Sadhya Sharma, Term II Sanskrit:
   9, 5, 5, `ML` → `--`.
3. **Blank parts** were never found next to filled ones in 2025-26, so how a
   blank is treated is *unverified*; the page appears to add the parts that
   are there.
4. **Scholastic grade (marked subjects)** — the CBSE 9-point scale on the
   subject total out of 100 (the totals are always out of 100 up to X, so
   marks = percent), whole numbers, no rounding needed:

   | Marks | 91–100 | 81–90 | 71–80 | 61–70 | 51–60 | 41–50 | 33–40 | ≤32 |
   |---|---|---|---|---|---|---|---|---|
   | Grade | A1 | A2 | B1 | B2 | C1 | C2 | D | E |

   Every boundary was seen in VI-A (e.g. 32 E, 34 D, 40 D, 41 C2, 60 C1, 61
   B2, 70 B2, 72 B1, 80 B1, 81 A2, 90 A2, 91 A1). The report cards call this
   column "8 Point Grade" or "Overall 8 Point Grade" although it has nine
   grades.
5. **Co-scholastic (graded) subjects typed as a number** (I–VIII: Art
   Education, PE, Value Education, GK, Vocational/Craft, Drawing …) are typed
   out of **50** in the main title only, and turned into a 3-point grade:
   **31–50 → A, up to 30 → B** (seen: 19…30 B, 31…50 A; 30 B / 31 A is the
   edge). The C band is *unverified* (no mark below 19 in the data; the likely
   rule is C ≤ 15, i.e. B 16–30). The number is shown in the total row, the
   letter in the grade row; on report cards only the letter.
6. **Co-scholastic typed as a letter** (IX–XII, and the life-skills /
   attitude / domain grades of every class) are printed as typed (`A`, `B`,
   `C`, `A1`, `A2` …). No conversion.
7. **IX–X PT** is the register's worked-out PT (§2.5 of the marks register
   study): each of PT-1 (10), PT-2 (80), PT-3 (10) scaled to 5 (one decimal),
   the best two scaled marks added, halved and **rounded up** —
   *Aadhya Soni, Hindi:* 4/10 → 2, 52/80 → 3.3, 7/10 → 3.5; best two 3.3 +
   3.5 = 6.8; 6.8 ÷ 2 = 3.4 → **4**. The consolidated sheets print only that
   final PT (out of 5).
8. **XI–XII practicals** are separate subjects in the register ("English IA
   (20)", "Physics (30)", "Mathematics I.A (20)") paired with their theory
   subject; the sheets show them as the subject's *Practical/IA* line.
9. **IX–X Information Technology** prints as *Theory (50) / Practical (50)*
   (35 / 49), while the register's Annual Exam box for IT holds the total (84)
   and its PT box holds 0. Where the 35 / 49 split is stored is not visible
   in the register — *unverified*; the total is right (IT = 84 = 35 + 49).
10. **Names** are printed in title case even when typed in capitals
    (`AARADHYA YOGI` → *Aaradhya Yogi*) on the consolidated sheets and report
    cards; the list screens print them as typed.
11. **Attendance** is the register's free-text attendance box, as typed
    (`418`, `336/434`).
12. **Promoted to** and **Remarks** are typed per student on the report card
    list screen (§5.1) and saved with *Save*; the consolidated sheets print
    them too.

### 3.2 CON. All Class — `/consolidated-marksheet-result`

**What it is for.** The office's master sheet of one exam for one section:
every student's every exam title and subject, the exam total and grade,
with the student's particulars — the thing that is checked before report
cards are printed. Any class.

**Criteria** (form `POST consolidated-marksheet-result`, opens in a new tab):

| Field | Name | Required | Filled by |
|---|---|---|---|
| Exam Type | `examtype` | yes | page load (header session's exams) |
| Class | `class_id` | yes | page load |
| Section | `section_id` | yes | `GET ajaxSectionStudent?id=<class>` |
| Page break | `page_break` | no, default **2** | typed: students per printed page |
| Student type | `student_type` | no, default 1 | `1` Active Students, `4` TC Students, `all` All Students |
| (hidden) | `view_type=show` | | |

**Export** posts the same fields to `consolidated-marksheet-result-export`
(Excel) — broken on the demo (§2).

**Layout** (browser print view, `@page { margin: 5mm; size: auto }`, bold
Poppins 20 px, marks 25 px when printed — meant for A4 or legal landscape):

- A fixed **page header** on every printed page: the school's banner image
  (`bannersophia.png`, full width, 150 px high — school name, logo, address
  are in the image) and under it *Consolidated Sheet for Session 2025-2026*.
- Then one bordered table per page with `page_break` students (default 2);
  each table starts on a new page.
- **Header row:** `Term I - VI - A` (exam - class - section), then one column
  per subject of the class: marked subjects first, then the graded ones
  (VI: English … Computer, Art Education, Physical & Health Education, Value
  Education, General Knowledge, Vocational Education/Craft).
- **Student block** (I–X):
  - photo (80 px) · `Roll No. : 1` / `Student Name : …` · `Father Name : …` /
    `Mother Name : …`
  - `Reg. No.` · `Attendance` · `DOB` (dd/mm/yyyy) · `Aadhar No.` · `PEN No.`
  - `Height : 135 (cm.)` · `Weight : 32 (kg.)` · `Blood Group` · `Promoted
    To : VII-A` · `Remarks : …`
  - one row per exam title, headed with its maximum: `Periodic Test 1 (10)`,
    `Subject Enrich 1 (5)`, `Notebook (5)`, `Term 1 (80)`; graded subjects
    have a value only in the main title's row;
  - `Term I Total(100)` — the sum (rule 1), `--` if any part is not a number;
  - `Term I Grade` — 9-point for marked, 3-point for graded (rules 4–5).
- **Term II adds**, for VI–VIII (and III–V), two graded blocks under the grade
  row: `Life Skills | Thinking Skills | Social Sensitivity & Leadership |
  Emotional Skills & Psychological Maturity | Moral & Spiritual Growth |
  Intellectual And Creative Skills | Scientific Skills | Extra-Curricular
  Activities` with a `Grade` row, and `Attiudes & Values` (sic) `| Management
  And School | Teachers | Classmates | Environment` with a `Grade` row. (Those
  columns are empty in Term I in the register, so the blocks do not show.)
- **Classes I–II** add after the grade row a `Scholastic / Domains` block —
  for each of English, Hindi (Pronunciation, Fluency, Comprehension,
  Handwriting, Grammar, Spelling(s), Understanding, Conversation, Recitation),
  Mathematics (Concept, Mental Ability, Application to real Life), EVS
  (Environmental Sensitivity, Experimentation, Application to real life),
  Computer (Skills, Aptitude, Curiosity to explore tools) a heading row and a
  `Grade` row — and a `Co-Scholastic / Domains` row: `Enthusiasm /
  [Games]`, `Discipline / [Games]`, `Team Spirit / [Games]`, `Sketches
  neatly / [Art and Craft]`, `Creativity / [Art and Craft]`, `Detailing /
  [Art and Craft]`, `Interest / [Dance]`, `Rhythm / [Dance]`, `Creativity /
  [Dance]`. These domains are graded subjects in the register named with a
  code suffix (`Pronunciation - (Pron-Eng)`, `Enthusiasm - (Enth-Game)`); the
  suffix decides the group.
- **IX–X:** rows `PT (5)`, `MA (5)`, `Port. (5)`, `SE (5)`, `Annual Exam
  (80)`, `All Total(100)`, `All Grade`. IT's Annual cell reads `Theory(50): 35
  Practical(50): 49`. Co-scholastic letters show in the Annual and Grade rows.
- **XI–XII** (a different block): photo · Roll · Name · parents, then
  `Theory`, `Practical/IA`, `Total` rows (no grade row), then one line
  `Reg. No. : 6890 Attendance : 380/430 DOB : 18/12/2008 Promoted To :
  XII-Science`. A subject the student does not take is blank (Hindi Core,
  Biology for a Maths student). Work Experience, PE and General Studies show
  their letter grade in the Theory row, and only in the Annual exam.
- No footer: no class totals, averages, pass counts or signatures.

*Example — VI-A, Term I, Aadhya Suman* (reference file
`con-all-class_2025-26_VI-A_TermI_active.html`):

| Term I - VI - A | English | Hindi | Maths | Science | S.St. | Sanskrit | Computer | Art | PE | VE | GK | Voc. |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Periodic Test 1 (10) | 7 | 10 | 8 | 10 | 8 | 7 | 10 | | | | | |
| Subject Enrich 1 (5) | 5 | 5 | 5 | 5 | 5 | 5 | 5 | | | | | |
| Notebook (5) | 5 | 5 | 5 | 5 | 5 | 5 | 2 | | | | | |
| Term 1 (80) | 46 | 55 | 65 | 57 | 64 | 45 | 36 | 29 | 40 | 36 | 46 | 31 |
| Term I Total(100) | 63 | 75 | 83 | 77 | 82 | 62 | 53 | 29 | 40 | 36 | 46 | 31 |
| Term I Grade | B2 | B1 | A2 | B1 | A2 | B2 | C1 | B | A | A | A | A |

*Example — XI Science, Half Yearly, Aanya Rathi:*

| Half Yearly Examination - XI - Science | English Core | Hindi Core | Physics | Chemistry | Biology | Mathematics | Informatics Practices | Work Exp. | PE | Gen. Studies |
|---|---|---|---|---|---|---|---|---|---|---|
| Theory | 50 | | 48 | 58 | | 65 | 58 | | | |
| Practical/IA | 19 | | 28 | 28 | | 19 | 30 | | | |
| Total | 69 | | 76 | 86 | | 84 | 88 | | | |

Students are ordered by roll number. *Active Students* leaves out TC students
(VI-A: 50 of 51); *All Students* includes them.

### 3.3 CON. 9-10 CBSE (20) — `/consolidated-marksheet-result-9-10`

**What it is for.** The IX–X sheet in the CBSE shape: for each subject the
internal assessment out of 20 beside the exam out of 80 — what the school
copies into the Board's IA upload and keeps as the class record. One line a
student.

**Criteria** (form `POST consolidated-marksheet-result-9-10`, same page):
Exam Type (`examtype`, the header session's exams), Class (`class_id` —
**only IX and X are offered**), Section (`section_id`), hidden
`view_type=show`. **Export** → `consolidated-marksheet-result-export` (Excel,
broken on the demo). Used with exam **All**, which holds IX–X's titles.

**Layout** (print view, banner header as §3.2, `Consolidated Sheet for
Session 2025-2026`):

| All | Class : IX | Section : A | Consolidated Sheet for Session 2025-2026 (6 cols) |||||||
|---|---|---|---|---|---|---|---|---|
| Roll No. | Admission Id | Name | Subjects (merged over the subject columns) ||||||
| | | | English | Hindi | Mathematics | Science | Social Science | Information Technology |
| | | | IA(20) PRE BOARD(80) | IA(20) PRE BOARD(80) | … | … | … | T(50) P(50) |
| 1 | 7334 | Aadhya Soni | 19 53 | 16 51 | 16 27 | 17 37 | 17 52 | 35 49 |
| 2 | 7617 | Aarna Agarwal | 20 63 | 20 74 | 20 72 | 20 69 | 20 64 | 44 49 |

- **IA (20) = round(best-of-two ÷ 2 + MA + Port. + SE)**, rounding half up
  **once, at the end** — it does *not* use the rounded-up PT of rule 7.
  Checked on all 255 IA figures of IX-A: all match; adding the rounded-up PT
  instead would give 44 of them one mark too many. *Aadhya Soni, Hindi:*
  best two 6.8 → 3.4; 3.4 + 5 + 4 + 4 = 16.4 → **16** (the All Class sheet,
  adding PT 4, shows 17 for the same parts). *Mathematics:* 3 → 1.5; 1.5 + 5 +
  5 + 4 = 15.5 → **16**. The second figure is the *Annual Exam* title as typed
  (53).
- So **the same student's IA differs between CON. All Class / the report card
  (ceil PT, then add) and this sheet (add, then round)**. A rebuild must
  reproduce both, or the school must choose one — flag it to the owner.
- The second figure is headed **"PRE BOARD(80)"** whatever exam is chosen: it
  is the exam's main title (here *Annual Exam*). A labelling bug — do not
  copy the label, copy the figure.
- Subject names are printed short (*English*, *Hindi*) though the class's
  subjects are *English Lang. & Lit.*, *Hindi Course-B*.
- Both figures sit in one cell separated by a space; no total, no grade, no
  co-scholastic subjects, no footer.
- Roll numbers skip TC students (42, 46 are missing in IX-A): active students
  only, no student-type choice.

### 3.4 CON. TOOLSHEET 9-10 (FILLED) — `/consolidated-toolsheet-subject-filled-marks`

The IX–X version of the subject-wise toolsheet with the marks already in.
Criteria: Exam Type (**only *All* is offered**), Class (**IX, X only**),
Section, Subject type (`2` ALL / `T` Theory / `P` Practical). **Download
Filled Marks Sheet** → `GET consolidated-marksheet-subject-marks-filled-download/{class}/{section}/{exam}/{type}`.
On the demo: "Student Not Found" (§2) — layout *unverified*. Expected content:
the §3.3 figures laid out per subject, PT-1/PT-2/PT-3 and the parts, as the
teachers' Excel.

### 3.5 All Marksheet — `/consolidated-marksheet`

**What it is for.** One exam title for one section, every subject across — a
print of the Marks Register grid, with a *Print Blank* for teachers to write
marks on by hand.

**Criteria:** Exam (`exam_term_id`), Class (`classes`), Section (`section`),
hidden `return_type=all`; **Search** posts `POST consolidated-marksheet-show`.
The result is not a table but **one button per exam title** of that exam and
class (VI Term I: *Periodic Test 1*, *Subject Enrich 1*, *Notebook*, *Term 1*),
each opening `GET consolidated-marksheet-print/{exam}/{class}/{section}/{title}`
in a new tab.

**Print page** (`Student Marksheet`): buttons **Export**
(`consolidated-marksheet-export/{exam}/{class}/{section}/{title}` — a 500
error on the demo), **Print** and **Print Blank** (clears the attendance and
mark cells, then prints); heading *Academic Session: 2025-2026 / Report Card*
(sic); a bordered table:

| Admission Id | Class / Section | Name | Attendance | English (80) | Hindi (80) | … | Computer (80) | Art Education (Grade) | … | Environment (Grade) |

— the same columns as the Marks Register for that title (§2.2 of the register
study), graded columns only with the main title. **On the demo the table has
no rows for any class, section or title** (tried in 2025-26 and 2026-27), so
only the header could be read. The page script still carries the register's
save-on-keyup code (`student-attendance-update`, `exam-marks-register-update`)
though the print has no inputs — dead code.

### 3.6 CON. Combine 11-12 — `/consolidated-marksheet-combine`

**What it is for.** XI–XII's year sheet: both exams side by side per student,
the grand total, percentage, division and the top-three ranks — the school's
result sheet for the senior classes.

**Criteria:** Academic Year (`academic_year`), Class (`class_id`, **only XI
and XII** offered), Section (`section_id`, `ajaxSectionStudent`), Stream
(`streamid`, optional: Sci-Bio / Sci-Maths). **Search** posts
`POST consolidated-marksheet-combine-search`; the page then shows *Student
List* with a multi-select of the class's exams (`exams_id[]`, XI: Half Yearly
Examination, Annual Examination; required) and **Print All** →
`POST consolidated-marksheet-combine-result-print` (`exams_id[]`,
`academic_id`, `class`, `section`), a new tab.

**Layout** (print view, banner header, *Consolidated Sheet for Session
2025-2026*, two students a page):

| XI - Science (2 cols) | English Core | Hindi Core | Physics | Chemistry | Biology | Mathematics | Informatics Practices | Work Experience | Physical & Health Education | General Studies |
|---|---|---|---|---|---|---|---|---|---|---|
| *photo · Roll No. : 1 / Reg. No. : 6890 · Student Name : Aanya Rathi / DOB : 18/12/2008 · Father's Name / Mother's Name* (merged) |||||||||||
| Half Yearly Examination (rowspan 3) · Theory | 50 | | 48 | 58 | | 65 | 58 | | | |
| · Practical/IA | 19 | | 28 | 28 | | 19 | 30 | | | |
| Annual Examination · Theory | 63 | | 50 | 45 | | 55 | 54 | A1 | A1 | A1 |
| · Practical/IA | 18 | | 29 | 22 | | 19 | 30 | | | |
| Total · Theory Practical/IA | 113 37 | | 98 57 | 103 50 | | 120 38 | 112 60 | | | |
| *Attendance : 380/430 · Grand Total: 788 · Percentage: 78.8 · Division: Dist. · Rank: --* (merged) |||||||||||
| *Promoted To : XII-Science · Remarks : Excellent academic work. Keep aiming higher.* (merged) |||||||||||

How the numbers come:

- **Total** per subject = HY theory + Annual theory, and HY practical +
  Annual practical, printed as two numbers in one cell (English: 50 + 63 =
  113, 19 + 18 = 37). There is no per-subject grand total.
- **Grand Total** = the sum of every theory and practical of the marked
  subjects over the chosen exams: 113 + 37 + 98 + 57 + 103 + 50 + 120 + 38 +
  112 + 60 = **788**.
- **Percentage** = grand total ÷ (100 × subjects × exams) × 100, one decimal:
  788 / 1000 = **78.8**. (With HY alone on the report card: 403 / 500 =
  80.6.) Graded subjects (Work Experience, PE, General Studies) are not added.
- **Division** from the percentage (XI Science, 27 students): **Dist.** from
  75 (74.4 → I, 76.8 → Dist.), **I** from 60 (57.9 → II, 63.8 → I),
  **II** below 60 down to at least 53.9 (the lowest seen). The II / III / fail
  boundaries below that are *unverified*; the usual rule is II ≥ 45, III ≥ 33.
- **A student who fails or was absent gets no percentage.** Percentage,
  Division and Rank print `--` (the Grand Total still prints) when, in any
  chosen exam, a marked subject's **theory** is below 33 % of its theory
  maximum, or any mark is `AB` / `ML`. The edge seen: 23 / 70 (32.9 %) and 26
  / 80 (32.5 %) pass, 21 / 70 and 18 / 80 fail — so the cut-off is 33 % of the
  maximum **rounded down** (23.1 → 23, 26.4 → 26). *Examples:* Fraziya Ansari,
  HY Mathematics theory 18 / 80 → `--` on the HY sheet and on the combined
  sheet although her Annual alone passes; Suhasini Sharma, Annual IP practical
  `AB` → `--`. A practical cut-off was not seen failing anyone — *unverified*.
  Nothing says "Fail" or "Compartment": the dashes are the only sign.
- **AB counts as 0 in the Grand Total** here (Suhasini: IP `42 0`, grand total
  288) — unlike the consolidated sheets and cards of §3.1, which blank the
  subject.
- **Rank**: Roman numerals, only for the **top three**, everyone else `--`.
  With **both exams** chosen it is the top three percentages of the section
  among those with a percentage — Science 94.9 → **I**, 93.7 → **II**, 91.7 →
  **III**; Commerce 96.5 / 95.3 / 92.4 → I / II / III. **With one exam chosen
  the labels are shifted and not explained by the sheet**: Science Annual
  95.6 → II, 94.6 → III (no I); Science HY 95.2 → III (no I or II); Commerce
  Annual 96.8 → I, 95.6 → II (no III); Arts Annual 93.6 → II, 89.4 → III;
  Commerce and Arts HY: no rank at all. It is not a class-wide rank and not a
  rank by grand total (checked). Most likely a bug in the old page — *do not
  copy*; rank the section by percentage as with both exams, and tell the
  owner.
- Ties: none in the data (*unverified*).

---

## 4. Infix's stock reports — none of them works for this school

These are the reports Infix ships with. They read Infix's own result store,
which is filled by Infix's *Exam Setup* + its own marks entry + *result
publish* — a flow Sophia does not use (it types into the custom Marks
Register). Every one was run for VI-A (Term I and Term II), IX-A (All) and a
student of each; the answers:

| Report | Criteria (POST to the same URL unless said) | Answer on 2025-26 |
|---|---|---|
| Tabulation Sheet Report `/tabulation-sheet-report` | Exam (`exam`), Class (`class`), Section (`section`), **Student** (`student`, required — `GET ajaxSelectStudent?class=&section=`) | *Please register marks for all students.!* |
| Merit List Report `/merit-list-report` | Exam, Class, Section | *Your result is not found!* |
| Custom Merit List `/custom-merit-list` | Class, Section (no exam; it wants a "custom setup" first, presumably of which exams to combine) | *Please Complete Custom Setup* |
| Progress Card Report `/progress-card-report` | Class, Section, Student | *Ops! Your result is not found! Please check mark register.* |
| Custom Progress Card `/custom-progress-card` | Class, Section, Student | *Result not found for this class, At least you have to complete 3 terms results* |
| Mark Sheet Report `/mark-sheet-report-student` | Exam, Class, Section, Student | *Ops! Your result is not found! Please check mark register* |
| Previous Result `/previous-class-results` → `POST previous-class-results-view` | Admission number (`admission_number`) | *Ops! Admission number is not found in previous academic year* — tried 6890 (XI 2025-26, XII 2026-27) with the session on 2026-27, and 8262 on 2025-26 |

They cannot be rebuilt "the same" because the school has never seen them
produce anything; their *purposes* are already served by the school's own
reports (tabulation / merit → CON. All Class and Combine 11-12 ranks; progress
card / mark sheet → the report cards). **Recommendation: do not rebuild
them** — the new ERP's tabulation sheet and rank already cover what they were
meant to do (§7).

---

## 5. Report cards

All four report cards share one screen shape (§5.1). They are printed on the
school's **pre-printed stationery**: the page leaves the letterhead area empty
(IX–XII) or prints only the values into the boxes of a pre-printed folded card
(I–VIII) — headings, subject names and grid lines are on the paper, and on
screen they are shown only as a guide (`hide-when-print`).

### 5.1 The list screen (all four)

**Criteria:** Academic Year (`academic_year`), Class (`class_id`, from
`academic-year-get-class`), Section (`section_id`), Student type
(`student_type`: `1` Regular Students / `4` TC Students), and on 9–12 an
optional Stream (`streamid`: Sci-Bio / Sci-Maths). **Search** posts to
`student-examreport-list-search-1-2`, `-3-5`, `-6-8`, or
`student-examreport-list-search` (9–12). The class list is **not limited** to
the card's classes: any class can be searched on any card.

**Student List** — a DataTable, one row a student:

| Admission Id | Class / Section (/ Stream) | Name | Attendance | (actions) |

- 1-2 / 3-5 / 6-8: the actions show *Promoted to : VII-C* and *Remark : …*
  (read-only here), a **Result Date** and a **Reopen Date** (both default to
  today, `dd-mm-yyyy`) and a print button (confirm *Are you sure you want
  print?*) → `POST exam-marksheet-print-1-2 | -3-5 | -6-8` (`student_id`,
  `academic_id`, `student_type`, `setdate`, `setreopendate`,
  `actionType=print`), new tab. The card covers **both terms**; there is no
  exam choice.
- 9-12: a checkbox per exam of the class (IX–X: *All*; XI: *Half Yearly
  Examination*, *Annual Examination*), Result Date, Reopen Date, **Promoted
  To** and **Remark** text boxes with a **Save** button (→ `POST
  student-logs`; this is where *Promoted to* / *Remarks* on every report come
  from), and **Print** / **Export** buttons → `POST exam-marksheet-print`
  (`exams_types[]`, the dates, `promoted_to`, `teacher_remark`,
  `actionType=print|export`). The printed card uses the **saved** remark and
  promotion, not what is in the boxes.
- Above the list, **Print All** (Result Date, Reopen Date; on 9–12 a
  multi-select of exams `bulk_print_exams[]`) → `POST
  bulk-exam-marksheet-print[-1-2|-3-5|-6-8]` with `academic_id`, `class`,
  `section`: every card of the section in one print.
- Dates print as typed on I–VIII (`30-09-2026`) and long on IX–XII
  (`30th September, 2026`).

### 5.2 Report Card 1 & 2 — `/mark_sheet_report_1_2`

A folded **A3 landscape** card (two pages of 2380 × 1684 px ≈ A3 at 200 dpi),
values only; each block can be nudged with an on-screen *Edit Margins* button
(top / left in px, saved per template "Marksheet Template 2025-2026" — a
setting, not data; not used here).

**Page 1 (outside — front cover, right half):** photo (above the box), then the
particulars in dotted-line fields, three a line:
Roll No. · Reg No. · Date of Birth (`07-03-2019`) / Name of Student ·
Class & Section (`I - A`) · Attendance (`364/434`) / Height (`123 (cm)`) ·
Weight (`18 (kg)`) · Blood Group / Aadhar No · Permanent Ed. No. (PEN) /
Mother's Name / Father's / Guardian's Name.

**Page 1 (outside — back, left half): SCHOLASTIC DOMAINS** — one small table
per domain subject, each sub-skill a row with **Term I | Term II** letter
grades:

| English | Term I | Term II |
|---|---|---|
| *Reading:* a. Pronunciation · b. Fluency · c. Comprehension | A | A |
| *Written Work:* a. Handwriting · b. Grammar · c. Spellings | A | A |
| *Listening & Speaking Skills:* a. Listen with understanding · b. Conversation · c. Recitation | A | A |

Hindi the same nine; Mathematics (Concept, Mental Ability, Application to
real life); EVS (Environmental Sensitivity, Experimentation, Application to
real life); Computer (Skills, Aptitude, Curiosity to explore tools); Games
(Enthusiasm, Discipline, Team Spirit); Art & Craft (Sketches neatly,
Creativity, Detailing); Dance (Interest, Rhythm, Creativity). The grades are
the register's domain subjects (`Pron-Eng` …) of each term's main title, as
typed. (The hidden guide labels on screen are sloppy — "Reading" repeated for
several rows; the paper carries the real labels.)

**Page 2 (inside): PART - I SCHOLASTIC AREAS**

TERM-I:

| Subject | Periodic Test-1 (10) | Subject Enrichment | Term 1 (80) | Total (100) | 8 Point Grade |
|---|---|---|---|---|---|
| English | 10 | 10 | 20/ML | - | - |
| Hindi | 10 | 10 | 79 | 99 | A1 |
| Mathematics | 10 | 10 | 80 | 100 | A1 |
| Environmental Studies | 9 | 10 | 73 | 92 | A1 |
| Computer | 10 | 10 | 71 | 91 | A1 |

*(I-A, Aaradhya Yogi — `20/ML` blanks the total and grade, rule 2.)*
Then **CO - SCHOLASTIC AREAS (3 Point Grade)** for Term I: General Knowledge,
Value Education, Drawing — the letter from the number out of 50 (rule 5).
Then TERM-II (Periodic Test-2, Subject Enrichment, Term 2, Total, grade — her
English PT-2 is `AB` → `-`) and its co-scholastic block.

**Footer:** Remarks · Result Date · Promoted to · School Reopens; signature
lines **Class Teacher · Primary / Co-ordinator · Principal**.

No overall total, percentage, rank or pass/fail on the card.

### 5.3 Report Card 3 to 5 and 6 to 8 — `/mark_sheet_report_3_5`, `/mark_sheet_report_6_8`

The same folded A3 card; page 1 (particulars) exactly as §5.2. Page 2:

**Term I** (table 1) and **Term II** (table 3), one row per marked subject in
the class's order, values only:

| Subject | P.T.[10] | N.B.[5] | S.E.[5] | H.Y.[30] | Total (100) | Grade |
|---|---|---|---|---|---|---|
| English | 9 | 5 | 5 | 64 | 83 | A2 |
| Hindi | 10 | 5 | 5 | 73 | 93 | A1 |
| Mathematics | 8 | 5 | 5 | 40 | 58 | C1 |
| … | | | | | | |

*(VI-A, Aadrika Jain, Term I.)* The **column order is PT, NB, SE, Term** —
not the register's order (PT, SE, NB, Term); checked where NB ≠ SE (Aadhya
Suman, Term I Computer: SE 5, NB 2 → printed `10 | 2 | 5 | 36 | 53`). The
guide header says `H.Y.[30]` though the column is the 80-mark Term /
Half Yearly paper — a stale label, hidden on print. III–V's Term I main title
is *Half Yearly*, VI–VIII's is *Term 1*; the card treats both as the fourth
column. The total and grade follow rules 1–4; an `AB` part prints `-` in
Total and Grade (III-A Aadhya Sharma, Term II Mathematics and Social
Science).

Beside each term: **co-scholastic** (table 2 / table 4) — Art Education,
Physical & Health Education, Value Education, General Knowledge, Vocational
Education / Craft — letter only (rule 5: 31–50 A, ≤30 B).

Then (tables 5 and 6, one set for the year, from Term II's main title):
**Life skills** — Thinking Skills (printed *Thiking*), Social Sensitivity &
Leadership, Emotional Skills & Psychological Maturity, Moral & Spiritual
Growth, Intellectual And Creative Skills, Scientific Skills, Extra-Curricular
Activities (Singing, Dancing, Debating, Public Speaking, Stage Performance
etc.) — and **Attitude towards** Management And School, Teachers, Classmates,
Environment; letters as typed.

**Footer:** Remarks · Result Date · Promoted to · School Reopens; signatures
**Class Teacher · Primary / Co-ordinator · Principal** on 3-5 and **Class
Teacher · Principal** on 6-8.

No overall total, percentage, rank or result.

### 5.4 Report Card 9 to 12 — `/mark_sheet_report`

A plain **A4 portrait** page printed onto letterhead paper: the first 3.5 cm
are left blank for the pre-printed school heading. No page border, no logo.

1. Title block: **Academic Session: 2025-2026 / Report Card** (centred, 28 px
   bold), student photo 120 × 120 on the right.
2. Particulars, two pairs a row: Roll No. · Father's Name / Student Name ·
   Mother's Name / Reg. No. · Date of Birth (`03/09/2010`) / Class
   (`IX - A`, `XI - Science`) · Attendance.

**IX–X (exam *All*):**

| Scholastic Areas / Subject | PT (5) | MA (5) | Port. (5) | SE (5) | Annual Exam (80) | Total Marks (100) | Overall 8 Point Grade |
|---|---|---|---|---|---|---|---|
| English Lang. & Lit. | 4 | 5 | 5 | 5 | 53 | 72 | B1 |
| Hindi Course-B | 4 | 5 | 4 | 4 | 51 | 68 | B2 |
| Mathematics | 2 | 5 | 5 | 4 | 27 | 43 | C2 |
| Science | 4 | 4 | 5 | 5 | 37 | 55 | C1 |
| Social Science | 5 | 4 | 5 | 4 | 52 | 70 | B2 |
| Information Technology | Theory (50) 35 (3 cols) || Practical (50) 49 (2 cols) || | 84 | A2 |

*(IX-A, Aadhya Soni.)* PT is the rounded-up PT (rule 7), the total the plain
sum, grade 9-point. Then **Co-Scholastic Areas (3 Points Grade)** — Value
Education, Physical & Health Education, Art and Craft (IX; X: Art Education,
Value Education, PE) — letters as typed, `--` when blank. Then one line
*Result Date: 30th September, 2026 / Promoted to: X-A / Remarks: … School
reopens on: …*, and signature lines **Signature of Class Teacher ·
Signature of Principal**. No grand total, percentage or result for IX–X.

**XI–XII (exams ticked: Half Yearly and/or Annual):**

| Scholastic Areas | Half Yearly Examination (2) || Annual Examination (2) || Grand Total (200) (2) ||
|---|---|---|---|---|---|---|
| Subject | Theory | Practical/IA | Theory | Practical/IA | Theory | Practical/IA |
| English Core | 50 | 19 | 63 | 18 | 113 | 37 |
| Physics | 48 | 28 | 50 | 29 | 98 | 57 |
| Chemistry | 58 | 28 | 45 | 22 | 103 | 50 |
| Mathematics | 65 | 19 | 55 | 19 | 120 | 38 |
| Informatics Practices | 58 | 30 | 54 | 30 | 112 | 60 |

Only the subjects the student takes are listed. Beside **Co-Scholastic Areas
(3 Points Grades)** — Physical & Health Education, General Studies, Work
Experience (letters as typed, `A1`; `--` when only Half Yearly is chosen,
since they are typed in the Annual only) — a box:
**Total: 788 · Percentage: 78.8 · Division: Dist. · Rank: --**, worked out
exactly as Combine 11-12 (§3.6): the grand total over the ticked exams,
percentage to one decimal over 100 × subjects × exams, division Dist. ≥ 75 /
I ≥ 60 / II below, `--` for a failed or absent student, rank only for the
top three of the section (I, II, III) — the topper Yoshita Khatri's card with
both exams reads *Total: 949 · Percentage: 94.9 · Division: Dist. · Rank: I*,
and with Half Yearly alone *476 · 95.2 · Dist. · Rank: --* (the single-exam
rank quirk of §3.6 shows here too). With only Half Yearly ticked the header
reads *Grand Total (100)*, the grand total columns repeat the HY figures, and
Aanya Rathi's box reads Total 403 · Percentage 80.6.
Then Remarks · Promoted to · Result Date · School reopens on; signatures
*(Signature of Class Teacher)* · *(Signature of Principal)*.

---

## 6. What a rebuild must match exactly

**All reports**

- Totals are the plain sum of the exam titles (parts) as typed; no weighting
  between titles, and no combining of Term I with Term II for I–VIII — the
  two terms are printed side by side, never added.
- Any `AB` / `ML` / text in a part blanks that subject's total and grade
  (`--` on sheets, `-` on I–VIII cards) — except Combine 11-12 and the XI–XII
  card, where AB adds 0 and instead the student's percentage, division and
  rank go to `--`.
- 9-point grade on the 100-mark total: 91 A1, 81 A2, 71 B1, 61 B2, 51 C1,
  41 C2, 33 D, else E. Label it "8 Point Grade" where the old card does.
- Co-scholastic numbers out of 50 → A (31–50) / B (≤ 30) / C (below; bound
  unverified); letters typed are printed as typed.
- Names in title case; attendance as typed (ours will come from the
  register — §8); DOB `dd/mm/yyyy` on sheets and 9–12 cards, `dd-mm-yyyy` on
  I–VIII cards; long dates (`30th September, 2026`) on 9–12 cards.

**UDISE** — the list: Admission Id · Class / Section · Name · Attendance ·
House · Exam. Total · Percentage (one decimal + `%`), sorted by name; section
optional.

**Toolsheets** — Excel, one per subject (subject-wise) or per graded set;
students down, the exam's titles across with their maxima; the "blank" and
"filled" variants; the I–II domain sheet per domain code (ENG, HIN, MATH,
EVS, COMP, GAME, AC, DANCE). Get one real file per kind from the school
before building (§2).

**CON. All Class** — banner header on every page; N students a page
(default 2); per student the photo and particulars block (Reg. No.,
Attendance, DOB, Aadhar, PEN, Height, Weight, Blood Group, Promoted To,
Remarks); one row per title with its maximum, `<Exam> Total(100)`,
`<Exam> Grade`; Term II's Life Skills and Attitudes & Values blocks; I–II's
domain blocks; IX–X's IT theory / practical text; XI–XII's Theory /
Practical/IA / Total layout; active / TC / all students.

**CON. 9-10** — one line a student, per subject an `IA  PRE-BOARD` pair (IT:
`T  P`); IA = round-half-up(best-two ÷ 2 + MA + Port. + SE) — it differs from
the card's PT-based figure by up to 1.

**All Marksheet** — per title: Admission Id · Class / Section · Name ·
Attendance · each subject `(max)` / `(Grade)`; Print and **Print Blank**.

**Combine 11-12** — per student: both exams' Theory and Practical/IA rows,
the per-subject `theory practical` totals, Grand Total, Percentage (one
decimal, over 100 × subjects × exams), Division (Dist. ≥ 75, I ≥ 60, II
below), Rank I / II / III for the top three of the section, `--` for a
student below the theory cut-off (33 % rounded down) or with AB / ML;
Promoted To and Remarks line; two students a page.

**Report cards 1-2, 3-5, 6-8** — values placed on the school's pre-printed
folded A3 card: page 1 particulars (right half) and, for 1-2, the domain
grades Term I | Term II (left half); page 2 Term I and Term II tables in the
order **PT, NB, SE, Term** (1-2: PT, SE, Term), Total (100), grade, each
term's co-scholastic letters, the Life Skills and Attitude blocks (3-8),
Remarks / Result date / Promoted to / School reopens, and the signature
lines (1-2 and 3-5: Class Teacher, Primary / Co-ordinator, Principal; 6-8:
Class Teacher, Principal). Every block's position adjustable (top / left) so
it lines up with the paper.

**Report card 9-12** — A4 portrait, 3.5 cm blank top for the letterhead
paper, "Academic Session … / Report Card" and photo, the particulars grid;
IX–X: PT MA Port. SE Annual Exam, Total, Grade (IT as Theory / Practical),
co-scholastic letters, one line of result date / promoted / remarks / reopen,
two signatures; XI–XII: exams side by side with Theory and Practical/IA,
Grand Total columns, co-scholastic letters and the Total · Percentage ·
Division · Rank box.

---

## 7. Covered in the new ERP already

Our Results (`ResultService`, `ReportCardController`, `ExamReportService`,
the designable card in `resources/views/pdf/report-card/`) works from
**result setups**: a result is made from one or more exams with weights,
stored, then printed.

| Old report | Ours | Status | What differs |
|---|---|---|---|
| UDISE Exam Report | — | **Missing** | Nothing lists exam totals for UDISE; no UDISE+ counts by gender / category / percentage band either (the old report has none; UDISE+ wants them) |
| Toolsheets (6) | Marks entry per subject; Marks register; no Excel | **Missing** | No blank / filled Excel sheet for teachers; the generic `SheetExport` (students, staff) could carry it |
| All Marksheet | Marks register screen (`/exams/register`) | **Partly** | Same grid on screen; no print view, no *Print Blank* |
| CON. All Class | Tabulation sheet (a line a student, subjects across, total, %, grade, rank, result) | **Partly** | The old one is a block per student with every exam title's row, the photo and particulars, Life Skills / Attitudes / I–II domains, N students a page |
| CON. 9-10 | — | **Missing** | IA (20) = the parts other than the main paper, with its own rounding, beside the main paper |
| CON. TOOLSHEET 9-10 (FILLED) | Exam reports → Toolsheets → Toolsheet — tests and parts, filled (2026-12-09) | **Done** | Each test's share shown to two decimals (old: one), so Best of 2 can differ by 0.05; the PT itself follows Report rules' rounding |
| Academic Report / Activity Report (Exam menu, blank monthly sheets) | Exam reports → Academic sheet / Activity sheet (2026-12-09) | **Done** | Subjects come from the class's Exam subjects list (theory, marked, taught in the section) instead of fixed names; activity areas are Master lists → Exams → Activity areas; columns can be ticked |
| CON. Combine 11-12 | Consolidated (every result of the session side by side: marks, %, grade, result) | **Partly** | Ours shows one total per result; the old one theory and practical per exam per subject, their sums, grand total, division, top-three Roman rank, `--` for failures |
| Tabulation, Merit list, Custom merit list, Progress card, Custom progress card, Mark sheet (Infix stock) | Tabulation sheet, ranks, report cards | **Covered in purpose** | Never worked for the school; do not rebuild (§4) |
| Previous Result | Results are kept per session | **Not needed** | Never worked |
| Report card 1-2 | Report card PDF with designs | **Partly** | No domain sub-skill grades grouped under their parent subject with Term I \| Term II columns; no pre-printed-stationery mode |
| Report card 3-5 / 6-8 | Report card PDF with designs | **Partly** | Ours prints a column per *exam*, the old one per *exam title* (PT, NB, SE, Term) with each term separately and no combined total; co-scholastic from a number out of 50 → A / B is not a rule we have (we print the grade typed); Life Skills / Attitude exist only as graded subjects in a category; no Height / Weight / Blood Group / Aadhar / PEN, no Promoted to / Result date / School reopens on the card |
| Report card 9-12 | Report card PDF with designs | **Partly** | IX–X: not the five parts in a row, nor IT's Theory / Practical split; XI–XII: no theory and practical side by side per exam, no Division, no top-three Roman rank, no `--` for failures (ours prints *Not passed* / *Compartment*); our rank is everyone who passed, 1, 1, 3 |

What carries over: grade scales (the 9-point scale is data), report card parts
(subject categories), graded subjects, best-of-N periodic tests (ADR-019),
attendance from the register, the class teacher's remark, bulk PDFs in the
background, a designable card with letterhead, photo and up to four
signatures.

---

## 8. Where we could do better (without changing the output)

- **One engine, many prints.** Every report here is a view of the same
  numbers (part marks → subject total → grade → percentage → division /
  rank). Build them all on one "class sheet" service over `exam_marks` /
  `exam_grades` / `exam_components`, so the card, the sheets and the Excel
  never disagree — the old ERP's IA-vs-PT rounding mismatch (§3.3) and the
  card-vs-sheet rank mismatch (§3.6, §5.4) are what separate code paths
  produce.
- **Rules as data.** Division bands, the co-scholastic number → letter scale,
  the 33 % theory cut-off, "top three get a rank", "AB blanks the subject"
  vs "AB counts 0" — each a setting of the result setup or grade scale, not
  code (ADR-019). Default them to the old ERP's values.
- **Say what the dashes mean.** Keep `--` where the old sheet has it, and add
  a key under the sheet ("-- : absent / medical leave / below pass marks").
- **Attendance** as present / working days from the daily register, in the
  same `336/434` shape, instead of a typed box.
- **Pre-printed stationery** as a mode of our card designer: blocks at fixed
  positions with a per-block nudge, no background, a test print with the grid
  shown — replaces the old *Edit Margins* pop-up.
- **Exports that work.** Every old Excel export fails on the demo; ours should
  come from the same data as the print, and be tested.
- **UDISE counts.** Keep the old list and add the table UDISE+ asks for:
  appeared / passed by gender and social category, and X / XII passes by
  percentage band — counts the office now makes by hand.
- **Rank ties** by the competition rule we already use (1, 1, 3), printed I,
  I, III.
- **Class lists limited** to what a report is for (the old screens offer every
  class on every card and toolsheet) and sections that know XI–XII streams.
- **Size.** The old consolidated prints are 1–4.5 MB of HTML a section; ours
  are PDFs built in the background.

---

## 9. Reference files

Kept outside the repo (44 MB), in `E:/others/sbm/reference/sophia-exam-reports/`
— raw HTML as the old ERP returned it (open in a browser to see the print);
`marks-register-raw/` holds the Marks Register grids the figures were checked
against, as TSV.

| File | Report | Criteria |
|---|---|---|
| `udise_2025-26_VI-A.html`, `udise_2025-26_IX-A.html`, `udise_2025-26_XI-Science.html` | UDISE | 2025-26, class, section |
| `all-marksheet_search_2025-26_VI-A_TermI.html` | All Marksheet, the title buttons | Term I, VI-A |
| `all-marksheet_print_2025-26_VI-A_Term1_EMPTY.html` | All Marksheet print (no rows on the demo) | title Term 1 |
| `con-all-class_2025-26_VI-A_TermI_active.html`, `…_TermI_allstudents.html` | CON. All Class | Term I, VI-A, active / all |
| `con-all-class_2025-26_VI-A_TermII.html` | CON. All Class (Life Skills, Attitudes, AB / ML) | Term II, VI-A |
| `con-all-class_2025-26_I-A_TermII.html` | CON. All Class (domains, AB / ML) | Term II, I-A |
| `con-all-class_2025-26_III-A_TermI.html` | CON. All Class | Term I, III-A |
| `con-all-class_2025-26_IX-A_All.html` | CON. All Class (PT … Annual, IT T/P) | All, IX-A |
| `con-all-class_2025-26_XI-Science_HalfYearly.html`, `…_XI-Science_Annual.html` | CON. All Class (theory / practical) | XI Science |
| `con-9-10_2025-26_IX-A_All.html`, `con-9-10_2025-26_X-A_All.html` | CON. 9-10 CBSE (20) | All, IX-A / X-A |
| `con-combine-11-12_2025-26_XI-Science_search.html` | Combine 11-12 list with the exam picker | XI Science |
| `con-combine-11-12_2025-26_XI-Science_HY+Annual_print.html`, `…_XI-Commerce_HY+Annual_print.html` | Combine 11-12, both exams | XI Science / Commerce |
| `con-combine-11-12_2025-26_XI-Science_HY-only_print.html`, `…_XI-Science_Annual-only_print.html`, `…_XI-Arts_Annual-only_print.html`, `…_XI-Commerce_HY-only_print.html` | Combine 11-12, one exam (the rank quirk) | |
| `report-card-1-2_2025-26_I-A_student-list.html`, `…_I-A_Aaradhya-Yogi_ML-and-AB.html`, `…_I-A_Aanya-Gupta.html` | Card 1-2 | I-A |
| `report-card-3-5_2025-26_III-A_student-list.html`, `…_III-A_Aadhya-Sharma_AB.html` | Card 3-5 | III-A |
| `report-card-6-8_2025-26_VI-A_student-list.html`, `…_VI-A_Aadrika-Jain.html`, `…_VI-A_Aadhya-Suman.html` | Card 6-8 | VI-A |
| `report-card-9-12_2025-26_IX-A_student-list.html`, `…_IX-A_Aadhya-Soni_All.html`, `…_X-A_Aditi-Chouhan_All.html` | Card 9-12, IX–X | exam All |
| `report-card-9-12_2025-26_XI-Science_student-list.html`, `…_Aanya-Rathi_HY+Annual.html`, `…_Aanya-Rathi_HY-only.html`, `…_Yoshita-Khatri_rank-I.html`, `…_Yoshita-Khatri_HY-only.html` | Card 9-12, XI | HY + Annual / HY |
| `marks-register-raw/r_<class>_<section>_<exam>_<title>.tsv` | The Marks Register grids the above were checked against (tab-separated). The IX–X PT file is the register's PT table: per subject PT-1, scaled, PT-2, scaled, PT-3, scaled, best of two, PT | I-A, III-A, VI-A, IX-A, X-A, XI Science |

Nothing could be saved for the six toolsheets, CON. TOOLSHEET 9-10 (FILLED),
the Excel exports or the Infix stock reports: none produced output on the demo.

