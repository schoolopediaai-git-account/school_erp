---
module: M27
title: Admissions — applications, paper forms and settings
roles: [super_admin, admin, principal, clerk, receptionist]
abilities: [admissions.applications, admissions.scan, admissions.settings]
screens:
  - /admissions
  - /admissions/{id}
  - /admissions/scan
  - /admissions/settings
  - /admission
keywords:
  - admission
  - online admission
  - application
  - apply
  - paper form
  - scan
  - approve
  - reject
  - needs review
  - fields to check
  - admissions open
  - admissions closed
  - last date
  - documents
  - required documents
  - photo only
audience: office, principal
---

# Admissions

Parents apply online at **/admission** (the public admission page — no login),
or on the printed paper form. Every application lands on **Admissions →
Applications**. Nothing becomes a student until someone opens the application
and presses **Approve & admit**.

## Open or close admissions

1. Go to **Admissions → Admission settings**.
2. Tick **Admissions are open**, choose the **session** applicants join
   (usually next year's), and tick the **classes** open for admission.
3. Optionally set a **last date** and write **instructions** (fees, test dates,
   whom to call). They appear on the public page.
4. Press **Save settings**.

Closed means nobody can start or submit an application. Parents who already
have one can still open it and see its status.

## Choose the documents parents upload

The card **Documents to upload** on **Admissions → Admission settings** lists
every document type on the school's list, one row each.

1. Tick a document to **ask** for it. Unticked, it shows *Not asked* and the
   form does not offer it.
2. Choose when it is **required**: *Always required*, *Optional*, *Required
   unless the father (or mother) is absent (single parent)*, *Required for a
   reserved category*, *Required for RTE or EWS*, or *Required when the child
   is CWSN*.
3. Tick **Photo only** when a PDF will not do. The four photographs (student,
   father, mother, family) are always photo only.
4. Write a short **note** the parent reads under it, such as "The
   immunisation card".
5. Use the arrows to change the order the form asks in.
6. Press **Save documents**.

The public page, the form, the review screen, the acknowledgement and the
printed paper form all follow the saved list at once.

- The **student photograph** cannot be switched off or made optional: the
  student's photo is made from it when the application is approved.
- A new kind of document is added on **Settings → Lists → Student document
  types** (the *Add a document type* link). It then appears here as *Not
  asked* until you tick it.
- Applications already **submitted** keep the rules they were sent under. A
  document you make required later is not demanded of them; one you make
  optional stops being demanded at once.

## Check an application

1. Go to **Admissions → Applications**. Use the tabs (Draft, Submitted, Needs
   review, Approved, Rejected), the **Class** and **Section** filters, or search
   by name, application number or mobile. Click a heading to sort.
2. Open the application. Every field can be corrected. The **Office** section
   holds what the school decides: date of admission, section, house, roll
   number, concession.
3. Look at the **Documents** card: *Missing* lists what is still required. You
   can upload a missing document yourself (for a paper form, photograph the
   pasted photos and certificates).
4. If a yellow box says **Possibly already on the register**, open the student
   it names and make sure this is not the same child.
5. If a brother or sister is already in the school, find the family under
   **Brother or sister already in this school?** and press **Link**.
6. Press **Approve & admit**. The dialog says what will happen. Confirm, and
   the student is created with an admission number, parents, the class and
   section, and the documents copied onto their record. The application then
   links to the student.

To turn an application down, press **Reject** and give the reason — the parent
sees it on their status page.

## Paper forms

1. Print the blank form from **Admissions → Applications → Blank paper form**
   (or the public page). Every page says *ADM-F1 v1 · Page n of N*.
2. When a filled form comes back, go to **Admissions → Scan paper forms**,
   choose the scanned PDF (or one photo per page, in order) and press
   **Upload and read**.
3. The form becomes an application marked **Needs review** and the AI reads it
   — usually within a minute. Open it: the scan is on the left, the fields on
   the right.
4. Fields the AI was not sure of, could not read, or that break a rule are
   marked, and the bar at the bottom counts them (*3 fields to check*). Compare
   each with the paper: correct it, or press **Looks right**.
5. **Approve & admit** opens only when no field is left to check and every
   required document is uploaded.

## Things that go wrong

- **"The scan could not be read"** — the reason is shown. Press **Try again**.
  The scan is never lost; you can also type the form in from the pages.
- **"AI reading is not set up"** — the server has no AI key. Scans are still
  kept; type each form in from its pages.
- **Approve is greyed out** — the bar at the bottom says why: fields to check,
  or documents missing.
- **"Some answers need correcting"** — the marked fields break a rule (for
  example an Aadhaar number without 12 digits). Correct them and approve again.
- **A parent says the PDF will not upload** — PDFs can be at most 1 MB. Ask for
  a photo of the document instead; photos up to 5 MB are shrunk automatically.

The full rules — which documents are required when, and why — are in
`docs/rules/online-admission.md`.
