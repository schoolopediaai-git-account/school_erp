---
module: M14
title: Student and staff ID cards — one card, a class, or everyone
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, class_teacher, librarian, accountant, clerk, receptionist]
abilities: [students.id-cards, staff.id-cards]
screens:
  - /students/id-cards
  - /staff/id-cards
keywords:
  - id card
  - barcode on id card
  - library card
  - identity card
  - student id card
  - staff id card
  - print id cards
  - bulk id cards
  - card printer
  - PVC card
audience: office
---

# ID cards

Two screens, one for each kind of card:

- **Academics → Student ID cards**
- **Staff → Staff ID cards**

A card is **one side, portrait**, the standard card size (54 × 86 mm): the
school's logo, name and address at the top, the photograph, the name, a few
details, the validity line and the signature at the foot.

## Printing

| For | How |
|---|---|
| A whole class | *A class or section* → choose the class |
| One section | Choose the class, then the section |
| One student | *One student* → type part of the name or the admission number, and pick them |
| All staff | *All staff* — everyone on the staff roll |
| One department | *All staff* → choose the department |
| One member of staff | *One person* → find them by name, employee code or mobile |

**Print on** decides the paper:

- **A4 sheet — 9 cards to cut**: an ordinary printer. A dashed line round each
  card is where to cut; laminate them after.
- **Card printer — one card a page**: each page is the card's own size, for a
  PVC card printer.

**Print** opens the PDF in a new tab; print it from there. The preview beside
the controls is the first card, exactly as it prints.

## No photograph, no card

A card without a face is not an identity card, so **anyone without a
photograph is left out** of the print. The screen lists them with **Add
photo**, which opens their record. Add the photo there, come back, and print
just them from *One student* or *One person*.

## The card design

Under the preview, **Card design → Change** (it saves as you change it):

- **Details under the name** — tick what prints and move it up or down. A card
  has room for six lines at the standard size (fewer at larger sizes). The class
  (students) and the designation (staff) print under the name when ticked, and
  do not count as a line.
- **Barcode (library card)** — a barcode of the student's admission number (or
  the staff member's employee code), with the number printed under it. It is
  the library card: the librarian scans it at **Library → Counter**. It takes
  the room of two detail lines, and moves up or down like a detail. It is on
  for a new design; a design saved before the barcode existed has it off — tick
  it to add it.
- **Details text size** and **Name text size** — larger reads better, and fits
  fewer detail lines: 6.5 or 7 pt fits six, 7.5 or 8 pt five, 8.5 or 9 pt four.
  The list says how many at each size. Choosing a larger size takes off the
  last details that no longer fit, and says which. A value too long for its
  line (a long address) is cut short with “…”.
- **Colour** of the band at the top and the headings.
- **Signed by** — the words under the signature line: *Principal*.
- **Validity line** — *Valid till March 2027*. Left empty, a student card
  prints the session; a staff card prints nothing.
- **Scanned signature** — a PNG or JPG of the signature on white paper. It
  prints above the line.

The student card and the staff card each have their own design.

## When something does not work

| What you see | What to do |
|---|---|
| No *Print* button | Nobody chosen has a photograph yet — add photos first |
| "has no class this session" | The student is not enrolled this session; enrol them first |
| "At this text size a card has room for … details" | Untick one detail, or choose a smaller text size |
| "The barcode needs the room of 2 lines …" | Untick a detail (or two), or choose a smaller text size, then tick the barcode |
| The library scanner does not read the card's barcode | Print at actual size (100 %, not "fit to page"), on a laser or good inkjet printer; a faded or scaled-down print may not scan. The number under the barcode can always be typed instead |
| The PDF opens but a line of details is missing | The card is full; fewer details, or shorter ones (address is the longest) |
