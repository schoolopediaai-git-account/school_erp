# Character certificate — rules (M14-01, M14-04)

**Status:** written 2026-09-25 with the build. **Not signed off by the school.**
Every item marked *Assumption* is a decision made in the build that the school
should confirm.

The wording of a character certificate is not prescribed by CBSE or CISCE in
the way a TC is. Board-neutral: nothing in the code branches on the board
(ADR-019).

## Kept simple (owner, 2026-12-12)

- The **Template / Certificate design page is gone**, and so is **issue to a
  whole class** (and its one-PDF batch print). The screen is: pick Class and
  Section → the class's students → Issue beside one → the register below,
  searchable later.
- The wording starts from the built-in one, or from a template a school saved
  before the page went (`certificate_templates` is still read, never written).
- The wording (with tokens), conduct, date of leaving, last line and **date of
  issue** can be typed per certificate on the issue form, and **changed after
  issue with Edit** (`students.character:edit`). An edit keeps the number,
  photo, signatures, letterhead, title, place and look; it records
  `edited_at` / `edited_by` and logs `certificate.character_edited`. A
  cancelled certificate is not edited. The date of issue cannot be in the
  future.

## Content

- The built-in wording (`CharacterCertificateLayout::default()`) certifies the
  student's name, parentage, admission number, period of study, class and
  session, date of birth (figures and words) and conduct. It is written so the
  pronoun tokens read correctly for a boy, a girl, and a student whose gender
  is not recorded ("the student" / "the student's" / "child").
- Conduct is a school-managed list (`lookups.type = conduct`): Excellent, Very
  good, Good, Satisfactory. It prints as the school names it.
- *Assumption:* conduct is picked for each certificate; it is not pre-filled.
- A value the record does not have prints as `__________`, to be filled by
  hand, rather than leaving a gap in the sentence.

## Numbering

- One register, series `CC`, across all sessions — like the TC register.
  Numbers print as `0001`. *Assumption:* the school does not want numbering to
  restart each session.
- A cancelled certificate keeps its number; numbers are never reused
  (ADR-010).

## One per student per session

- *Assumption:* a student has at most one standing (issued, not cancelled)
  certificate per session. A second copy is a **reprint**, which is counted.
  To change anything, use Edit. The database enforces this
  (`uq_cc_live_student`).

## Date of leaving

- Defaults to the issue date of the student's issued TC, if any; otherwise
  empty (the student is still on the roll). It can be typed when issuing and
  changed with Edit.

## Freezing and reprints

- On issue the filled-in wording, the values, the photograph, the signatures
  and the letterhead are frozen on the certificate. Changing the student
  afterwards never changes it — until somebody presses Edit and saves, which
  fills the wording in again from the student's record as it is then.
- The PDF is rendered from that snapshot every time, with its dates and file
  id pinned, so a reprint is byte-identical until an edit (tested).
- Every print after the first is counted and logged.

## Access

- `students.character` (View: register, print), `:add` (issue), `:edit`
  (change an issued certificate), `:delete` (cancel).
- A teacher sees only the class-sections they teach (TeachingScope).
- *Assumption:* parents never see character certificates, even if the page is
  ticked for the parent role.

## Known limits

- The PDF font (DejaVu) has no Devanagari glyphs, and dompdf does not shape
  Indic scripts, so Hindi names print as boxes.
- Wording longer than about one A4 page runs onto a second page; the preview
  shows this.
