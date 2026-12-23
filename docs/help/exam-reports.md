---
module: M12
title: Exam reports — class sheets, report cards, UDISE+ and toolsheets from the marks
roles: [principal, vice_principal, head_of_department, admin, office]
abilities: [exams.reports, "exams.reports:edit"]
screens:
  - /exams/report/all-class
  - /exams/report/marksheet
  - /exams/report/ia-9-10
  - /exams/report/combine
  - /exams/report/cards
  - /exams/report/layouts
  - /exams/report/udise
  - /exams/report/toolsheets
  - /exams/report/notes
  - /exams/report/rules
keywords:
  - exam reports
  - consolidated sheet
  - con all class
  - all marksheet
  - print blank marksheet
  - ia 20 sheet
  - combine 11-12
  - report card
  - report card layout
  - upload report card
  - pre-printed report card
  - udise exam report
  - toolsheet
  - promoted to
  - remark on report card
  - height and weight
  - division
  - rank
  - card alignment
  - test print
audience: office, exam in-charge, principal
---

# Exam reports

**Exam reports** in the sidebar. The reports the old ERP printed from the
Marks register, in one place: the class sheets, the report cards, the UDISE+
list and the toolsheets. Every figure is worked out from the marks **as they
are when you open the report**. Nothing is stored, so a mark corrected in the
register shows on the next print.

Each report is its own entry under **Exam reports** in the sidebar, with
**Report notes**, **Report layouts** and **Report rules** at the end. Report
layouts and Report rules show only for someone with the page's **Edit**.

## 1. Reports — opening a report

Pick a report in the sidebar. Its page says in a line what it is for, and
which old ERP menu item it replaces, and asks only for what that report needs.
**Toolsheets** is one page with three kinds — Subject-wise, Grades and Skills by
category — picked at the top.

| Report | What it is for | Asks for |
|---|---|---|
| **Consolidated — all class** (old *CON. All Class*) | One exam for a section: every part of every subject, the total and grade, with each student's particulars. The sheet you check before printing cards | One exam, class, section, students, **students a page** (1 to 10, old default 2) |
| **All marksheet** (old *All Marksheet*) | One part of an exam (say *Periodic Test 1*), every subject across. Tick **Blank** to print it empty for teachers to write marks by hand | One exam, class, section, **Marks of**, Blank |
| **Consolidated — IA and exam** (old *CON. 9-10 CBSE (20)*) | One line a student: for each subject the internal assessment beside the written paper, for the Board's IA upload | One exam, class, section. Only classes whose exam has a part besides the written paper are offered |
| **Consolidated — exams combined** (old *CON. Combine 11-12*) | Two or more exams side by side, theory and practical, with grand total, percentage, division and rank | Exams (tick one or more), class, section, stream |
| **Report cards** (old *Report Card 1 & 2 / 3 to 5 / 6 to 8 / 9 to 12*) | Each student's card, printed from the **report layout** of the class — the school's own card with every value where it was placed (section 5) | **Exam 1, Exam 2, Exam 3**, class, section, stream, **Result date**, **School reopens**, **Print on plain paper** |
| **UDISE+ exam report** (old *UDISE Exam Report*) | One line a student with the exam total and percentage, and the counts UDISE+ asks for | Exams, class, section, **File** (PDF or Excel) |
| **Toolsheet — subject-wise** | Excel sheet per subject for teachers: students down, the parts across with their maximum | One exam, class, section, subject (or every subject, a sheet each), **With the marks already in** |
| **Toolsheet — grades** | Excel sheet of the graded subjects | One exam, class, section, with marks or blank |
| **Toolsheet — skills by category** (old *Co-Scholastic (1 to 2)*) | Excel sheet of one category of graded skills | One exam, class, section, **Category**, with marks or blank |

The common criteria:

- **Exam(s)**: only exams that have a marks distribution are listed. *— no
  marks yet* after an exam's name means nothing has been typed for it. Where a
  sheet takes several exams, tick them; they print in the order the session
  holds them, whatever order you tick them in. Report cards are different —
  see below.
- **Class**: only the classes that sit every exam you picked.
- **Section** and **Class** are two separate lists. **All sections** puts the
  whole class on one report. A class with one section picks it for you.
- **Stream** shows when the section has students with a stream (XI–XII).
  Empty means every stream.
- **Students**: *Studying now*, *Left, with a TC*, or *Both*.

When everything is chosen, **Open PDF** opens the report in a new tab, ready to
print; an Excel report downloads. Until then the page says what is still to
pick.

### Report cards

A card prints from the **report layout** given to the class on Report layouts
(section 5). The page says which: *Class VIII prints from the layout "Classes
VI to VIII"*, with **Open the layout**. A class with no layout gets a warning
and a link to Report layouts; its cards cannot print until it has one.

**Exam 1, Exam 2, Exam 3** — the order matters. A layout places the values of
an exam (its marks table, its total) as *Exam 1*, *Exam 2* or *Exam 3*: the
layout's Exam 1 values print the first exam you pick here, its Exam 2 values
the second, its Exam 3 values the third. Pick one exam for a term card, two
or three for a year card. Exam 2 opens once Exam 1 is picked; clearing a slot
moves the later ones up.

**Print on plain paper (with the layout picture)** prints the uploaded card
under the values — for plain paper. Unticked, only the values print, onto the
school's own printed cards. It starts as the layout says.

A PDF holds at most 100 cards. For a bigger class the page says so and **Print
all cards** waits for a section (or a stream); each student's own **Print**
still works.

The page also lists the section's students: roll, name, admission no.,
attendance, total, percentage, division, rank and promoted to. **Print** on a
row prints that student's card; **Print all cards** prints the section. When
a student has no percentage the list says why: *Absent*, *Below pass mark* or
*Marks missing*.

## 2. What the figures mean

These rules are the same on every sheet and card.

| Figure | How it is worked out |
|---|---|
| **Subject total** | The plain sum of its parts as typed, for example PT 7 + Notebook 5 + SE 5 + Term 46 = 63. No weighting |
| **AB** in any part | The subject's total and grade are left out: `--` on the sheets, `-` on the I–VIII cards. The part itself prints as typed |
| A part still **empty** | The same: the subject's total is left out until the mark is typed |
| **Grade** | From the subject's total, on the grade scale that covers it (Examination → Grade scales). A graded subject prints the grade typed |
| **Grand total** | Every marked subject's total over the exams picked. Here AB and empty count as 0 |
| **Percentage** | Grand total ÷ the maximum of the subjects the student takes × 100 |
| **Theory pass mark** | A subject's theory below 33 % of its theory maximum, rounded down (23 of 70 passes, 22 fails), is a fail |
| **No percentage** | A student with an AB, a theory below the pass mark, or a mark still missing gets no percentage, division or rank. The sheet shows `--` |
| **Division** | From the percentage: *Dist.* from 75, *I* from 60, *II* from 45, *III* from 33 (change on Rules) |
| **Rank** | Among the students on the report, by percentage. Equal percentages share a rank and the next is skipped (I, I, III). Only the top 3 get one (change on Rules) |
| **Periodic test worked out from earlier tests** | Rounded up, as the old ERP did (change on Rules) |
| **Attendance** | Days present / days marked from the daily attendance register, from the session start to the end of the last exam picked |

## 3. Report notes — promoted to, remark, height and weight

The report cards and the all-class sheet print these beside the marks. They
are typed once for the session and every report uses them.

1. Pick the **Class** and **Section**.
2. Type **Promoted to**, **Remark**, **Height (cm)** and **Weight (kg)** on a
   student's row.
3. Press **Save** on that row. A row you changed but haven't saved shows
   *Not saved*.

A wrong value is not saved, and the reason shows under the box: height must be
30 to 250 cm, weight 5 to 200 kg, promoted to at most 60 letters, a remark at
most 500. An empty box clears that note.

**Fill promoted to with** suggests the next class in the school's order with
this section, like *Class IX-A*. Change the text if needed, then **Fill the
empty ones**. It saves every student whose promoted to is still empty. Boxes
already typed, like *Detained*, are kept.

Without the page's **Edit**, the notes can be read but not changed. Once the
session is closed, nobody can change them.

## 4. Rules

Only people with the page's **Edit** see this page. A change applies to every
report from the next time it is opened.

- **Divisions**: a name and the percentage it starts from. Add or remove rows.
  Below the lowest there is no division. Two divisions can't start at the same
  percentage.
- **Theory pass mark (%)**: empty means no theory cut-off.
- **How many get a rank**: 3 as in the old sheets; 0 gives everybody a rank.
- **Rank written as**: I, II, III or 1, 2, 3.
- **A mark worked out from tests**: round up (old ERP), round half up, or keep
  two decimals.

## 5. Report layouts — the school's own card

Only people with the page's **Edit** see this page. A layout is the school's
report card as it is printed, with each value placed on it, for a range of
classes — say *Classes I to V*, *VI to VIII*, *IX to XII*.

**New layout** asks for a name, the **paper** (A4, A3, Letter) and which way
up, the **classes** that print it, and whether to **print the uploaded picture
under the values (plain paper)**. Make as many layouts as the school has kinds
of card.

The classes are a range: pick **From class** and **To class** (To is never
before From) and every class between them is ticked. Or tick classes one by
one below — the range follows when the ticks are one run of classes. A class
prints from one layout: a class another layout has shows *In "…"*, and before
you save the form says plainly what moves — *Class VI moves from "Primary
card".* The list shows each layout's classes as a range, *Class I – Class V*,
or as separate classes when they are not one run.

**Start from a sample** installs a ready card with its values placed; upload
your own card over its pages afterwards.

**Edit** opens the designer (on a laptop or desktop — on a phone the page
offers only the details and the test print):

1. **Add page** — a scan or photo of a blank card (PNG or JPG), or a PDF. A
   PDF's pages are turned into pictures on your computer, one page each. Up to
   four pages, 10 MB a picture. **Replace**, **Earlier**, **Later** and
   **Remove** work on the page shown. Replacing the picture keeps every value
   where it was placed; removing a page removes the values on it. A picture
   that is not the shape of the paper is stretched to fit, and the designer
   says so.
2. Drag a value from **Values** on the left onto the page — the student's name,
   roll no, the marks table, the grand total, your own text. Or press it to put
   it at the top left of what you see.
3. Drag a box to move it; drag its corner to resize it. With a box picked, the
   arrow keys move it ½ mm (with Shift, 5 mm) and Delete removes it.
   **Snap to 1 mm** keeps it on whole millimetres; **5 mm grid** draws a grid.
4. The picked box's settings show above the values: which exam it shows
   (**Exam 1, 2, 3**) for an exam's values; text size, alignment and bold; the
   place in mm, which you can type; a table's columns, in order, each with its
   share of the width (2 is twice as wide as 1 — to line the columns up with the
   card's printed rules), its row height and heading row; the subject category a
   category table lists; how a date is written. **Duplicate** makes a copy just below — the next exam's table, say.
5. **Save layout** (or Ctrl+S). A box that would not print — off the paper, a
   table with no column, a text with nothing typed — is refused, and the reason
   names it. Leaving with changes not saved asks first.

**Test print**, below the designer, prints one student's card from the layout
as last saved, with each box outlined and the picture under it: pick the
class, section, student and exams. Hold it against a blank card to see what to
move.

## What is different from the old ERP

- **One engine for every report.** In the old ERP the IA on the *CON. 9-10*
  sheet and on the card could differ by a mark, and a rank on the combined
  sheet could differ from the card. Here every report reads the same figures.
- **Rank** always counts the section by percentage, whether one exam or
  several is picked. The old combined sheet gave odd ranks with one exam
  (III with no I or II). Ties share a rank.
- **Attendance** comes from the daily register, not a typed box.
- **Divisions, the pass mark, ranks and rounding** are settings, starting at
  the old values. The old ERP had them in its code.
- **Classes and exams offered** are only the ones that make sense for the
  report. The old ERP offered every class on every card and toolsheet.
- **The Excel exports and toolsheets work.** In the old ERP every one failed
  with *Student Not Found*.
- **Report layouts** replace the fixed cards and the old *Edit Margins*
  pop-up: the school uploads its own card and places each value on it, with a
  test print.
- Infix's own reports (Tabulation Sheet, Merit List, Progress Card, Mark Sheet
  Report, Previous Result) are not rebuilt. They never produced anything for
  this school, and Results covers what they were for.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "No exam this session has a marks distribution yet" | No exam has its parts set | The office sets them on Examination → Marks distribution |
| No class in the Class list | No class sits every exam you picked, or for the IA sheet no class has a part besides the written paper | Pick fewer exams, or the exam that holds the IA parts |
| "… has no marks distribution in …" | The class sits the exam, but its parts aren't set | Set the marks distribution for that class |
| "No marks are entered … yet" | Nothing typed for the class in that exam | Enter marks on Marks register or Marks entry; the report still opens with empty boxes |
| **Open** is greyed out | Something is still to pick | The line beside it says what |
| A subject shows `--` or `-` | A part is AB or still empty | Check the Marks register |
| No percentage, *Below pass mark* | A theory below the pass mark | As intended; change the pass mark on Rules only if the school's rule differs |
| "Height is in centimetres, 30 to 250." | The height box is out of range | Type the height in cm |
| Promoted to not on the card | It was typed but not saved | Press Save on the row |
| "… has no report layout, so its cards cannot print" | No layout has the class | Report layouts → give a layout the class (Details), or make one |
| "The layout … has no pages yet" | The layout was made but its card not uploaded | Report layouts → Edit → Add page |
| "That is … cards — more than 100 print at once" | The whole class is too many for one PDF | Pick a section or a stream and print section by section |
| Values print outside the card's boxes | A box is not where the card has its space | Report layouts → Edit, move the box, Save, then Test print |
| A box does not print the second exam | The box is set to Exam 1, or only one exam was picked | Pick the box and set **Exam 2**; pick two exams when printing |
| No Report rules in the sidebar | You don't have the page's Edit | Ask the admin (Settings → Permissions) |
