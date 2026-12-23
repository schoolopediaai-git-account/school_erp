# Online admission — rules (M27)

**Status:** written 2026-09-25 with the build. **Not signed off by the school.**
Every item marked *Assumption* is a decision made in the build that the school
should confirm. Payment, seat limits and merit lists are **not** part of this
build (M27-04, M27-05 seat limits, M27-06 stay open).

The code that holds these rules:

| Rule | Where |
|---|---|
| Fields, their order, their validation | `App\Support\Admissions\AdmissionFormCatalogue` (built on `StudentRequest::rulesFor()`) |
| Which documents, when | School-configurable on Admission settings → Documents (`admission_document_rules`), read through `App\Support\Admissions\AdmissionDocumentRules` |
| Open / closed, classes, last date | `App\Services\AdmissionSettingsService` (Admission settings screen) |
| File limits, rate limits, paper form code | `config/admissions.php` |

Change a rule here and in that class together.

## 1. Who can apply, and when

- Admissions are **open** only when all of these hold: *Admissions are open* is
  ticked on Admission settings, a session is chosen, at least one class is
  ticked, and today is on or before the *last date* (if one is set).
- Only the ticked classes are offered on the public form.
- **Closed** means: no new application can be started, and no application can
  be submitted. An applicant who already started one can still open it (resume
  link, or application number + date of birth), see its status and download
  the acknowledgement. *Assumption:* a draft left unfinished when admissions
  close cannot be submitted afterwards; the office can still take the paper
  form.
- The session applicants join is chosen on Admission settings — usually the
  next session, not the one the school is working in.

## 2. The application number

- `APP-<first year of the session>-<5-digit number>`, e.g. `APP-2027-00042`.
- One series per session (`DocumentNumberService`, series `ADM_APP`), taken
  under a lock, so two applicants starting at the same second get two numbers.
- Online and scanned paper applications share the series.
- A number is never reused; a deleted application keeps its number.

## 3. The fields

The online form, the review screen, the paper form and the AI reader all use
the same list, in the same order:

1. **Class & child** — class applied for, stream (XI–XII), first / middle /
   last name, date of birth, gender, *mobile number for this application*.
2. **About the child** — place of birth, nationality, religion, category,
   mother tongue, blood group, child's Aadhaar number, two identification
   marks, RTE, single girl child, single parent (*which parent is not part of
   the family*), CWSN (UDISE number).
3. **Parents** — father's and mother's name, mobile, email, occupation;
   father's annual income; *admission number of a brother or sister already in
   the school* (optional).
4. **Address** — house and street, state, district, city, PIN; who to call in
   an emergency (father, mother, or someone else with name, relationship,
   mobile).
5. **Previous school** — admission type, school name, board, last class, TC
   number and date, APAAR ID, PEN.
6. **Health & transport** — allergies, chronic conditions, school transport.
7. **Documents** (section 5 below).
8. **Review & submit** — the declaration.

Fields in *italics* belong to the application only; everything else is the
student record's own field and is checked by the same rules as the New
admission form. On top of those rules:

- *Assumption:* the **child's Aadhaar number is required**, because the
  Aadhaar card is a required document (so the number is at hand). On the New
  admission form it stays optional.
- *Assumption:* a **previous school is required for any class above the
  school's first class** (the active class with the lowest teaching order).
  A child joining the first class needs none.
- The office adds what only the school decides, on the review screen: date of
  admission (defaults to the day of approval), section, house, roll number,
  board registration number, fee concession, status (defaults to Active).

## 4. Protection of the public form

- **Cloudflare Turnstile** on *Start application* and *Submit application*,
  when `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET_KEY` are set. With no keys the
  check is skipped (local machines, tests).
- **Rate limits** (`config/admissions.php`): 10 new applications per IP address
  per hour; 3 new applications per mobile number per day; 5 look-ups by
  application number + date of birth per IP address per 10 minutes; 60 uploads
  per application per hour.
- A **honeypot** field no person can see; a form that fills it is refused.
- A **secret resume link** is shown once, when the application is started. It
  is stored only as a hash. Anyone holding the link can open the application,
  so the page tells the applicant to keep it private.
- No SMS or OTP (decided with the school).

## 5. Documents

**The list is the school's to set** (2026-09-25), on Admission settings →
*Documents to upload* (ability `admissions.settings`, Edit). Per document type
on the school's list (`student_document_type`): whether it is asked at all,
when it is required, whether it must be a photograph, a note for the
applicant, and the order. The public page, the form's Documents step, the
submit check, the review checklist and the Approve gate, the acknowledgement
and the printed paper form all read the saved list.

When a document is required is a fixed set, because it is behaviour, not a
school list:

| Setting (admin's words) | Code | Required when |
|---|---|---|
| Always required | `always` | Every application |
| Optional | `optional` | Never |
| Required unless the father is absent (single parent) | `father` | Unless *single parent* is ticked and the father is the parent not part of the family |
| Required unless the mother is absent (single parent) | `mother` | The same, for the mother |
| Required for a reserved category | `category` | The category is anything but General and EWS |
| Required for RTE or EWS | `income` | Applying under RTE, or the category is EWS |
| Required when the child is CWSN | `cwsn` | The child is marked CWSN |

Guard rails:

- The **student, father, mother and family photographs** are always photo
  only: approval copies them onto photo slots.
- The **student photograph** is always asked for and always required:
  approving an application makes the student's photograph from it.
- A document type added on Settings → Lists appears as *Not asked* until the
  admin switches it on.
- A school that has never saved the list gets the defaults below (the same
  values every school was seeded with).

**Applications already sent are not held to later changes.** On submit (and
when a scanned paper form is uploaded) the application keeps the requirements
it was sent under (`admission_applications.document_rules`). The review
checklist and the Approve gate then require a document only if it was
required then **and** is still required now: a document the school makes
required later is not demanded of an application already sent, while one it
makes optional stops being demanded at once. A draft follows the list of the
day. Applications waiting for review when this arrived were given the
defaults below, the rules they were sent under.

The defaults (seeded for every school; school's decisions of 2026-09-25
included):

| Document | Required when | Kind |
|---|---|---|
| Student photograph | Always | Photo only |
| Father photograph | Always, unless the father is the parent not part of the family | Photo only |
| Mother photograph | Always, unless the mother is the parent not part of the family | Photo only |
| Family photograph | Always | Photo only |
| Birth certificate | Always | Photo or PDF |
| Aadhaar card (child) | Always | Photo or PDF |
| Address proof | Always | Photo or PDF |
| Transfer certificate | Never — optional (school's decision, 2026-09-25) | Photo or PDF |
| Report card of last class | Never — optional (school's decision, 2026-09-25) | Photo or PDF |
| Caste certificate | Category is SC, ST, OBC or any other reserved category (anything but General and EWS) | Photo or PDF |
| Income certificate | Applying under RTE, or category EWS | Photo or PDF |
| Disability certificate | The child is marked CWSN | Photo or PDF |
| Father / mother Aadhaar card | Never — optional | Photo or PDF |
| Medical / immunisation | Never — optional | Photo or PDF |

Reasons, for sign-off:

- *Assumption:* **single parent.** When *Child of a single parent* is ticked the
  applicant says which parent is not part of the family, and that parent's
  photograph is not asked for. Both parents' **names** are still required, as
  on the New admission form: a TC and a marksheet print them.
- **TC and last report card** are optional for every application (school's
  decision, 2026-09-25): a family often gets them only after the old school's
  session ends. The form still offers them, and staff can upload them later
  on the review screen.
- *Assumption:* **caste certificate** for any category the school has added
  other than General and EWS. A school that adds a non-reserved category
  (for example *General (minority)*) should tell us, so it is exempted too.
- *Assumption:* **EWS** needs the income / EWS certificate, not a caste
  certificate.
- *Assumption:* **address proof is required.** Every school verifies where a
  child lives — for correspondence, transport and the RTE neighbourhood rule —
  and a parent's Aadhaar is accepted as the proof.
- *Assumption:* **parents' Aadhaar is optional.** The child's identity and
  parentage are proved by the birth certificate and the child's Aadhaar;
  collecting parents' Aadhaar numbers adds personal data the admission does
  not need (UIDAI discourages making it mandatory).

File rules:

- Every upload goes through the application's one upload path
  (`UploadHandler`): the type is read from the file's bytes, never its name;
  images of any kind are converted to WebP and stored smaller; everything is
  on the private disk, reachable only through the application's own session
  (applicant) or a short-lived signed link (staff).
- **A PDF can be at most 1 MB.** It is stored as it is, so the limit is checked
  before anything is stored, and the message says how big the file was.
- An image can be up to 5 MB as picked; it is shrunk on the way in.
- The four photographs must be images, not PDFs.
- On a phone each document offers *Camera* (opens the camera at once) and
  *Choose* (gallery or files) — `capture` alone hides the gallery on Android.
- One document per type: a new upload replaces the old one (the old file is
  kept on disk).

## 6. Submitting

- Submit checks every answer with the full rules, checks that every required
  document is attached, checks Turnstile, then locks the application
  (**Submitted**). The applicant can no longer change it.
- The acknowledgement PDF shows the application number, the answers (Aadhaar
  masked) and the document checklist.

## 7. Checking and approving (staff)

- **Needs review / Submitted** applications can be edited by anyone with
  *Applications → Edit*. Drafts cannot: the applicant is still filling them in.
- **Duplicate warning:** a student already on the register with the same first
  name, last name and date of birth, or the same Aadhaar number, is shown on
  the review screen and in the approve dialog. It warns; it does not block
  (twins share a birthday).
- **Brother or sister:** staff link the family the way the New admission form
  does (search by mobile, Parent ID, name or admission number). The admission
  number the applicant typed is pre-filled in the search.
- **Approve** needs: every required document, every rule passing, and — for a
  scanned form — every flagged field confirmed or corrected. It then, in one
  transaction: creates the student through the same `StudentService::admit()`
  as the New admission form (admission number, family and parents, enrolment
  in the chosen class and section for the application's session), copies the
  child's photograph onto the record as the student photograph, each parent's
  photograph onto the family (where the Parents page shows it), and every
  other document — the family photograph included — as a student document;
  and marks the application **Approved**, linked to the student. If any step
  fails, nothing is created.
- *Assumption:* approval is refused while a required document is missing. The
  office uploads it on the review screen first (for a paper form, the office
  photographs the pasted photos and certificates).
- **Reject** needs a reason, which the applicant sees on their status page.
- *Assumption:* *Applications → Edit* is enough to approve; the approver does
  not also need *Students → Add*.

## 8. Paper forms and AI reading

- The **blank paper form** (A4, 4 pages) is printed from the same field list,
  with the school's letterhead, character boxes for Aadhaar, mobile numbers,
  PIN, APAAR and dates (DD/MM/YYYY), tick boxes printed from the school's
  current lists, photo boxes, the document checklist, the declaration and an
  office-use block. Every page carries the form code (`ADM-F1 v1`) and
  "Page n of N". Raise `paper_form_version` whenever the layout moves a field.
- **Scan paper forms** (ability *Scan paper forms → Add*): one form per upload
  — one PDF, or a photo of each page. *Assumption:* a scan file may be up to
  **10 MB** (the 1 MB limit is for applicants' own documents; a four-page scan
  is bigger), at most 8 files.
- The scan becomes an application with source **Offline scan** and status
  **Needs review**. It is never a student until staff approve it.
- **The AI never writes to the register.** Claude (Anthropic API, model
  `claude-opus-5` by default) reads the pages and returns, for every field, a
  value, a confidence (high / medium / low) and a note. Every value is then
  checked against the form's own rules.
- A field is **flagged** for staff when it was read with medium or low
  confidence, could not be read (empty with a note), or fails a rule. A value
  that fails a rule is kept and flagged, never dropped.
- *Approve* stays shut until every flagged field is either corrected (changing
  it counts as checking it) or confirmed with *Looks right*. A confirmed value
  must still pass the rules.
- What was read, the raw answer, the model and the token counts are kept on
  the application.
- A read that fails because the service is busy, rate-limited or unreachable
  is tried again later (up to 3 tries); a refusal, a wrong key or a billing
  problem is not. Either way the scan is kept, the reason is shown, and
  *Try again* reads it again.
- **No key configured** (`ANTHROPIC_API_KEY` empty): the upload still works; the
  application is made empty with the scan attached, and staff type it in from
  the pages.

## 9. Who may do what

| Page | Ability | View | Add | Edit | Delete |
|---|---|---|---|---|---|
| Applications | `admissions.applications` | the register and each application | — | correct, upload documents, confirm flags, approve, reject | remove a non-approved application (soft) |
| Scan paper forms | `admissions.scan` | the page and recent scans | upload a scan, try a failed read again | — | — |
| Admission settings | `admissions.settings` | the settings | — | open / close, classes, last date, instructions | — |

- Shipped defaults: admin and principal have all three with every action;
  clerk and receptionist have *Applications* and *Scan paper forms* (view
  only until the school gives Add / Edit on Settings → Permissions).
- **Parents never:** a parent's login is refused on every admission page even
  if the parent role is given the ability.
