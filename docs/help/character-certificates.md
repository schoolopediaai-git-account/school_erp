---
module: M14
title: Character certificates — pick the class, issue, change it later
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, clerk]
abilities: [students.character, students.character:add, students.character:edit, students.character:delete]
screens:
  - /students/character-certificates
keywords:
  - character certificate
  - conduct certificate
  - conduct
  - good conduct
  - wording
  - edit certificate
  - change certificate
  - reprint
  - cancel certificate
audience: office, principal
---

# Character certificates

**Students → Character certificates** issues a character certificate for a
student: numbered and printed on A4 with the letterhead. Every certificate is
saved in the list on the same page, to find, change and print again later.

## Issue a certificate

1. Under **Issue a certificate**, pick the **Class**, and a **Section** if you
   want. The students of that class show up below.
2. Press **Issue** beside the student. If they already have a certificate this
   session, the button shows its number instead and opens it.
3. Pick the **Conduct** (Excellent, Very good, Good, Satisfactory — the
   school's own list on **Settings → Lists → Conduct**).
4. The **Date of leaving** is filled from the student's transfer certificate
   when there is one. Leave it empty for a student still on the roll.
5. The **Date of issue** is today. Change it if the certificate should carry
   another date (not in the future).
6. The **Wording** is the usual wording. Change it for this certificate if
   needed — see the tokens below. Press **Use the usual wording** to start
   again.
   - A blank line starts a new paragraph.
   - `**Two stars**` round words print them **bold**.
   - Anything else you type — including HTML — prints exactly as typed.
7. Change the **Last line** for this certificate if needed.
8. Check the preview, press **Issue certificate**, and confirm.
9. Press **Print**.

You can also start from a student's record: **Character certificate** in the
student panel or the row's actions.

## Change an issued certificate (Edit)

Open the certificate from the list and press **Edit**. You need the page's
**Edit** permission. Change the conduct, the dates, the wording or the last
line, check the preview and press **Save changes**, then confirm.

- The certificate keeps its **number**, photograph, signatures and letterhead.
- A copy printed before does not change: press **Print again** to give the new
  copy.
- The panel shows who changed it last and when; the activity log keeps every
  change.
- A cancelled certificate cannot be changed.

### The tokens

| Token | Prints |
|---|---|
| `{student_name}` | The student's full name |
| `{father_name}`, `{mother_name}` | The parents' names |
| `{admission_no}` | Admission number |
| `{dob}`, `{dob_words}` | Date of birth, as 26/06/2012 and in words |
| `{class}`, `{section}`, `{session}`, `{roll_no}` | From the student's class this session (or the last class they studied in) |
| `{date_of_admission}` | Date of admission |
| `{date_of_leaving}` | The date of leaving on the certificate — from the TC if there is one |
| `{study_period}` | "from 12/04/2019 to 31/03/2026", or "since 12/04/2019" while still on the roll |
| `{conduct}` | The conduct picked when issuing |
| `{school_name}`, `{school_place}` | The school's name and city |
| `{today}` | The date of issue |
| `{he_she}`, `{He_She}`, `{his_her}`, `{His_Her}`, `{him_her}`, `{son_daughter}` | he/she, his/her, him/her, son/daughter — from the student's gender. When the gender is not recorded they print "the student", "the student's" and "child", which read correctly in the default wording |

A detail the record does not have prints as a blank line (`__________`) to
fill in by hand. A token that is misspelt, like `{studnet_name}`, prints as
typed — check the preview. **Words that fill in by themselves** under the
wording lists every token.

## Reprint and cancel

- **Print** / **Reprint** from the register or the certificate's panel. Every
  print after the first is counted, and the register shows it.
- **Cancel certificate** needs a reason and the page's **Delete** permission.
  A cancelled certificate keeps its number, is never printed again, and the
  student can be issued a new one.

## What can go wrong

| Message | What to do |
|---|---|
| "… already has character certificate 0004 for this session." | Open that one and press Edit to change it, or print it again. |
| "Pick the student's conduct." | Choose a conduct before issuing. |
| "The date of issue cannot be in the future." | Pick today or an earlier day. |
| "Keep this under … characters." | Shorten the wording — a certificate fits one A4 page. |

## Who can do what

- **View** — the register, and printing and reprinting.
- **Add** — issue a certificate.
- **Edit** — change an issued certificate (same number).
- **Delete** — cancel an issued certificate.

A teacher given the page sees only the classes they teach. Parents never see
this page, whatever is ticked for them.

Hindi (Devanagari) names do not print correctly on the PDF yet — the PDF font
has no Devanagari letters. Keep names in English on the record for now.
