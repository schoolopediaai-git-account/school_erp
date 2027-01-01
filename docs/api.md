# `/api/v1`

The surface the mobile apps talk to. Written for whoever builds a client
against it.

Everything here runs over the **same services the web screens use**. There is
no endpoint with its own idea of a rule: if the screen refuses to mark a
Sunday, so does the API, in the same sentence, because it is the same sentence
in the same method.

---

## 1. Talking to it

Base URL: `https://<host>/api/v1`.

Send `Accept: application/json` if you can; if you forget, you get JSON
anyway.

### Auth

Sanctum **personal access tokens**. Session cookies do not work here and are
not meant to — a browser session buys nothing on this API (`sanctum.guard` is
empty on purpose).

```http
POST /api/v1/auth/login
Content-Type: application/json

{ "email": "teacher@school.test", "password": "…", "device_name": "Pixel 8" }
```

```json
201 Created
{
  "data": {
    "token": "1|SyU6IiFosxece02h…",
    "user": {
      "id": 3, "name": "Ananya Patel", "email": "teacher@school.test",
      "role": "teacher",
      "must_change_password": false,
      "abilities": ["dashboard.view", "students.view", "attendance.mark", "leave.apply", …],
      "license": { "valid_until": "2027-03-31", "days_left": 185, "warning": false },
      "staff": { "id": 5, "employee_code": "EMP/2026/0005", "post": "PRT · Primary wing", "is_teaching": true },
      "session": { "id": 8, "name": "2026-27" },
      "is_parent": false,
      "children": [],
      "can_switch": false,
      "view": "staff"
    }
  }
}
```

Send it on every other request:

```http
Authorization: Bearer 1|SyU6IiFosxece02h…
```

- `abilities` is what this token may do. **Read it and hide what the user
  cannot reach**, rather than discovering it with a 403.
- `staff` is null for an account with no staff record — an office login, say.
  Anything "mine" (`/timetable/mine`, leave) needs it.
- `session` is the school's current academic session (never the user's pick
  on the website); `null` only for a school with no session yet. See
  [Sessions](#sessions-anyone-signed-in).
- `is_parent` is `true` for a parent's login. **Branch the app on this, never
  on `role`** — a school can rename roles. A member of staff who is also a
  parent at the school is read as staff (`false`).
- `children` is a parent's child switcher — every child of the family, only
  theirs, by first name; `[]` for staff. The same in `POST /auth/login` and
  `GET /auth/me`:

  ```json
  "is_parent": true,
  "children": [
    {
      "id": 412, "name": "Riya Das", "admission_no": "ADM-101",
      "photo_url": "https://school.example/api/v1/students/412/photo",
      "class": { "id": 6, "code": "VI", "name": "Class VI" },
      "section": { "id": 1, "name": "A" },
      "roll_no": "7"
    }
  ]
  ```

  `class` / `section` are where the child sits **this session** — `null` for a
  child with no class this session (left, or not yet promoted); such a child
  has no timetable or exams (`domain_refusal`). `photo_url` is `null` when no
  photo is uploaded; fetch it with the bearer token. Use `id` for every
  `/students/{id}/…` call ([One child's records](#one-childs-records-studentsview)).
- `can_switch` / `view` — see [Staff / Parent view](#staff--parent-view--x-view-2026-12-14) below.
- `DELETE /auth/logout` revokes this device. `DELETE /auth/logout/all` revokes
  every device, for a phone that was lost.
- A wrong password and an unknown address give the identical 422, on purpose.

#### Staff / Parent view — `X-View` (2026-12-14)

A member of staff whose child studies at the school can use the app as
**Staff** or as **Parent**. The office links the staff member's own login to
the child's parent record (web: Parents → Login access → *Link to staff
login*). No second login, no new password: one token, two faces.

- `can_switch: true` (on `POST /auth/login` and `GET /auth/me`) — a staff
  login linked to a parent record whose family has at least one child. Show
  the Staff / Parent switch only then. `false` for everybody else.
- While on **Parent**, send this header on **every** API request:

  ```http
  X-View: parent
  ```

  Absent, or any other value, is the Staff view. The header from a login with
  `can_switch: false` (a plain parent, staff not linked) is **ignored**.
- `view` — how this request was answered: `"parent"` or `"staff"`. In the
  Parent view the profile is exactly a parent login's: `is_parent: true`,
  `children` filled (only their own family's), `role: "parent"`, `abilities`
  the **parent role's** (with the licence applied). `staff` stays as it is.
  A plain parent's login also answers `view: "parent"` (with
  `can_switch: false`); every other login answers `"staff"`.
- In the Parent view **every** request behaves as a parent's login: only
  their own children, the parent role's abilities on every route (never the
  staff role's, never their personal ticks on Staff → Login access), and the
  token is checked against those parent abilities instead of the staff list
  it was minted with. Staff-only endpoints refuse with 403 — e.g.
  `GET /assigned`, `/chat/*`, `GET /staff`.
- Without the header nothing changes: the same token is a staff token as
  before. The token itself is always minted as staff.
- Notifications follow the view too — see [Notifications](#notifications-anyone-signed-in)
  (`for`).
- When the office unlinks the parent record, the next `GET /auth/me` answers
  `can_switch: false`, `view: "staff"` even with the header: go back to Staff.

#### First password — `must_change_password`

Staff logins made automatically (a staff member added or imported, or
**Make logins** / **Reset password** on Staff → Staff logins) start with the
school's shared first password (`Password@123` unless the school changed
`ERP_DEFAULT_STAFF_PASSWORD`). **Parent logins** given on Parents → Login
access start with the same password (unless the office types another one),
so a parent can get this too — the app must handle it for parents as well
as staff. Such a login is marked
`"must_change_password": true` in the login response and in `GET /auth/me`.

While it is true, **every endpoint except** `POST /auth/login`, `GET /auth/me`,
`DELETE /auth/logout`, `DELETE /auth/logout/all`, `GET`/`PATCH /me/profile`, `POST /me/password` and the
sign-in screen answers:

```json
403 Forbidden
{
  "message": "Choose a new password first. This login still has the password the school gave it.",
  "code": "password_change_required"
}
```

Switch on the `code`: show a "Choose a new password" screen and send it to
`POST /me/password` with `current_password` = the first password the person
just typed. The new password may not be the shared first password. Once it is
saved the flag is false and every endpoint works again with the same token.

### Sessions `[anyone signed in]`

**The app has no session switch** (owner, 2026-12-31). Every request to
`/api/v1` works in the school's **current** academic session, the one set as
the default in the ERP, for staff and parents alike. A session the same user
picks in the website's top bar moves the website only.

- `GET /sessions` and `POST /sessions/switch` are gone (`404`). An app built
  before this hides its switch when `GET /sessions` answers `404`.
- `GET /auth/me` carries the current one as `session: {id, name}`. When the
  school starts a new year its `id` changes: reload every loaded screen.

### My own file `[anyone signed in]`

| | |
|---|---|
| `GET /auth/profile` | the signed-in person's **own** staff record |
| `GET /auth/profile/photo` | their own photograph, streamed |

**No ability guards these.** `staff.view` is the *directory* — everybody
else's file — and a teacher never carries it; yet their own record is theirs
to read, the same way `/auth/me` is. The subject is always the token's own
`staff`, never an id from the URL, so there is nothing here to tamper with.

It carries more than `/staff/{id}` does, because the reader is the subject:
`personal` (date of birth, blood group, parents), `contact` (mobile, address,
the emergency contact) and `teaching`. It still carries **no payroll** — not
your own salary, bank account, PF or ESI — and Aadhaar and PAN come masked
even here.

`teaching.assignments` is what the school actually gave them **this session**:
the class-teacher and subject-teacher rows that also decide which children
they may see, so the profile and the student list cannot disagree.

```json
{
  "data": {
    "id": 5, "employee_code": "EMP/2026/0005",
    "name": { "first": "Asha", "middle": null, "last": "Rao", "full": "Asha Rao" },
    "photo_url": "https://…/api/v1/auth/profile/photo",
    "post": "PRT · English", "designation": "PRT", "department": "English",
    "joined_on": "2020-06-01", "service_years": 6.3, "status_label": "Active",
    "school": { "name": "St. Sophia School", "session": "2026-27" },
    "personal": { "dob": "1988-02-14", "blood_group": "O+", … },
    "contact": { "mobile": "98…", "email": "…", "emergency": { … } },
    "teaching": {
      "subjects": "English", "qualification": "Post graduate",
      "assignments": [
        { "role": "class_teacher", "role_label": "Class teacher", "class": "VI", "class_name": "Class VI", "section": "A", "subject": null },
        { "role": "subject_teacher", "role_label": "Subject", "class": "VIII", "section": "B", "subject": "English" }
      ]
    },
    "aadhaar_masked": "XXXX XXXX 1234", "pan_masked": "ABCDEXXXXF"
  }
}
```

- `photo_url` is **null** when the office never uploaded one — show the
  initial, not a broken image. The photograph is a private document, so the
  request for it carries the bearer token like any other; it is not a URL a
  plain `<img>` can load.
- `role_label` (2026-10-21) on each assignment is the word for `role` — show it
  on the chip; branch on `role`, never on the label.
- An account with no staff record gets `422 domain_refusal`, not an empty
  object: "This account is not linked to a staff record."
- Read-only. Anything wrong on the file is changed by the office on the staff
  form, where it is checked and recorded.

### My profile — name, mobile, photo, password `[anyone signed in]`

The web's **My profile** page (top bar → the round avatar → My profile), for
the app. Every signed-in person has it — staff, parents, admins — and the
subject is always the token's own user; there is no id in any address.

| | |
|---|---|
| `GET /me/profile` | what they may see and change about themselves |
| `PATCH /me/profile` | change name and/or mobile (JSON) |
| `GET /me/profile/photo` | their photograph, streamed (bearer token) |
| `POST /me/profile/photo` | upload a new photograph (`multipart/form-data`, field `photo`) |
| `DELETE /me/profile/photo` | take the photograph off |
| `POST /me/password` | change their own password |

`/me/profile` is **not** `/auth/profile`: that one is the read-only staff file;
this one is what anybody may edit about themselves.

**Editing needs `profile.app-edit`** (2026-12-21, "Edit their own profile on
the app" on Settings → Permissions; nobody has it to start with). Without it
`editable` is `[]` — show My profile read only (name, mobile, email) — and
`PATCH /me/profile`, `POST` and `DELETE /me/profile/photo` answer
`403 missing_ability`. Reading it and `POST /me/password` need no ability.

**Where it is saved depends on `kind`** — the client does not choose:

| `kind` | Who | Name, mobile and photo are saved on |
|---|---|---|
| `staff` | a login linked to a staff record | the staff record (the login's name follows it) |
| `parent` | a parent's login | their parent (guardian) record — all their children see it |
| `account` | a login with no person behind it (super admin, an office login) | the login itself |

```json
GET /api/v1/me/profile
200 OK
{
  "data": {
    "id": 3, "kind": "staff",
    "name": "Asha Rao", "first_name": "Asha", "middle_name": null, "last_name": "Rao",
    "mobile": "9876543210", "email": "asha@school.test",
    "role": "teacher", "role_name": "Teacher", "relationship": null,
    "employee_code": "SPH-MEM-00005",
    "photo_url": "https://…/api/v1/me/profile/photo?v=3f2a9c1e7b",
    "must_change_password": false,
    "editable": ["first_name", "middle_name", "last_name", "mobile", "photo"]
  }
}
```

```http
PATCH /api/v1/me/profile
Content-Type: application/json

{ "first_name": "Asha", "last_name": "Rao", "mobile": "9876543210" }
```

- **Send only what changed** — a field left out keeps its value. `staff` send
  `first_name` / `middle_name` / `last_name`; everyone else sends `name`.
  `editable` lists exactly what this account may send.
- `mobile` is 10 digits starting 6–9, without `+91`. Required (cannot be
  emptied) for `staff` and `parent`; an `account` may send `""` to clear it.
- **`email`, `role`, `role_id`, `school_id`, `password` and `abilities` are
  refused** with `422 validation_failed` — never silently ignored. The sign-in
  email and role are changed by the school admin on the login screens;
  the password through `POST /me/password`.
- Answers `200` with the same shape as `GET`.

```http
POST /api/v1/me/profile/photo
Content-Type: multipart/form-data

photo=<file>
```

- An image — JPG, PNG or WebP — under **4 MB**. It is stored as WebP on the
  private disk, like every upload. Shown as a circle, so the face should be in
  the middle; it is not cropped on the server.
- `DELETE /me/profile/photo` takes it off (the file is kept, unlinked). For
  staff it unlinks every photograph on their staff file, so an older one does
  not come back.
- `photo_url` is **null** when there is no photograph — show the initial.
  It changes (`?v=`) whenever the photograph does, so it is safe to cache.

```http
POST /api/v1/me/password
Content-Type: application/json

{ "current_password": "…", "password": "…", "password_confirmation": "…" }
```

```json
200 OK
{ "message": "Password changed. This phone stays signed in; every other phone and computer is signed out." }
```

- New password: 8–72 characters, at least one letter and one number, not the
  same as the current one, and `password_confirmation` must match.
- A wrong `current_password` is `422 domain_refusal` with
  `errors.current_password`. Five wrong tries in a minute and the next one is
  refused until the minute is up — the message says how many seconds.
- **This token stays signed in.** Every other token of this account is deleted
  (other phones get `401` on their next call) and every website session is
  ended.
- `must_change_password` (new staff logins, and parent logins on the first password) turns
  false once the password is changed here.

### My payslips `[anyone signed in, own only]`

| | |
|---|---|
| `GET /payslips?per_page` | the signed-in person's **own** payslips, newest month first, paged (24 a page, at most 100) |
| `GET /payslips/{id}` | one of them in full: what the printed payslip says |
| `GET /payslips/{id}/pdf` | the same payslip as the school prints it (`application/pdf`) |

**No ability guards these**, like `/auth/profile`: being that member of staff
is the permission. Every lookup is limited to the token's own `staff` record,
so **nobody sees anybody else's payslip here — not even an admin**. The office
reads everybody's on the web (Payroll, behind `payroll.view`). Payroll stays
out of `/auth/profile` and `/staff`; payslips are their own resource.

Only payslips of a sheet that is **approved** or **paid** are listed. A
**draft** sheet is still being checked and is never shown. A **reversed** sheet
was wrong, so it is left out completely. When the office makes that month's
sheet again and approves it, the new payslip appears instead. One month never
shows two payslips. A payslip that is not yours, a draft or a reversed one
answers `404 not_found`, exactly like an id that does not exist.

Every figure is the sheet's own snapshot, frozen when the sheet was made, and
never worked out again. The phone, the PDF and the office's printout always
agree. Money is a two-decimal string (`"24245.16"`); add it with a decimal
type, never a float. The bank account comes **masked** (last four digits only).

List row:

```json
{
  "data": [
    {
      "id": 812, "payslip_no": "PS/2026-27/0007",
      "year": 2026, "month": 10, "label": "October 2026",
      "period": { "start": "2026-10-01", "end": "2026-10-31" },
      "status": "approved", "paid_on": null,
      "gross_earned": "26645.16", "total_deductions": "2400.00", "net": "24245.16",
      "pdf_url": "https://…/api/v1/payslips/812/pdf"
    }
  ],
  "links": { … }, "meta": { "current_page": 1, "total": 3, … }
}
```

`GET /payslips/{id}` is the same row plus:

```json
{
  "data": {
    "id": 812, "payslip_no": "PS/2026-27/0007", "label": "October 2026", "status": "approved", …,
    "staff": {
      "name": "Asha Verma", "employee_code": "EMP/0042", "designation": "PRT", "department": "English",
      "pf_uan": "100200300400", "esi_number": null,
      "bank_name": "State Bank of India", "bank_account": "XXXXXXXXXX8901", "bank_ifsc": "SBIN0001234"
    },
    "days": { "in_month": "31", "eligible": "31", "lop": "1.5", "payable": "29.5" },
    "earnings": [
      { "name": "Basic salary", "full": "20000.00", "amount": "19032.26" },
      { "name": "House rent allowance", "full": "8000.00", "amount": "7612.90" }
    ],
    "deductions": [
      { "name": "Provident fund", "amount": "1800.00" },
      { "name": "Income tax (TDS)", "amount": "600.00" }
    ],
    "gross_full": "28000.00", "gross_earned": "26645.16", "total_deductions": "2400.00", "net": "24245.16",
    "net_in_words": "Rupees Twenty Four Thousand Two Hundred Forty Five and Sixteen Paise only",
    "employer_pf": "1800.00", "employer_esi": "0.00"
  }
}
```

- `status` is `approved` (salary not paid yet) or `paid`; `paid_on` is the
  day it was paid, `null` until then.
- `earnings[].full` is the month's full figure and `amount` is what was earned
  after days not paid (`days.lop`). Show `amount`; `full` is for "of".
- `days` are strings because half days are real (`"29.5"`).
- `employer_pf` / `employer_esi` are what the school paid **on top of** the
  salary. They are not deducted from it. Show them, if at all, as a note.
- The PDF is the payslip the office prints: numbered, on the school's
  letterhead. Fetch it with the bearer token like any other private document
  (it is not a URL a plain browser link can open), and save it or hand it to
  the phone's viewer.
- An account with **no staff record** (a parent, an office login never linked
  to a staff file) gets `403 forbidden`: "This account is not linked to a
  staff record." Hide "My payslips" for a login whose `/auth/profile` answers
  `422`.
- A school whose licence leaves out the **staff** module (payroll comes with
  it) gets `403 forbidden` here: "Payroll is not part of this school’s licence."
  This is not `module_disabled`. The rest of the app carries on.

### The sign-in screen `[no token]`

The only reads that need no token, because the screen that uses them comes
before there is one. They hold what the web's sign-in page already shows
anybody who opens it, and nothing personal.

| | |
|---|---|
| `GET /sign-in` | the school, the sign-in look and the words on the screen |
| `GET /sign-in/logo` | the school logo (webp), or `404` when none is uploaded |

```json
200 OK
{
  "data": {
    "school": {
      "name": "St. Sophia School", "initial": "S",
      "logo_url": "https://<host>/api/v1/sign-in/logo?v=1758520000",
      "facts": ["CBSE", "Affiliation No. 1730123", "Pune, Maharashtra"]
    },
    "look": { "brand": "copper", "mode": "light", "sizes": { "display": 40, "body": 15, … } },
    "texts": {
      "title": "Sign in", "lead": "Please use the login credentials provided by your school.",
      "email": "Email address", "password": "Password", "submit": "Sign in",
      "error_title": "Could not sign in",
      "help": "Trouble signing in? Contact your school office to reset your login credentials."
    }
  }
}
```

- **Everything comes from the school's own settings.** The name, logo and
  `facts` (board, affiliation, town — only what is filled in) are Settings →
  School profile, the same as under the name on the web. The `texts` are the
  web page's own words, **including any the school has reworded** in
  Settings → Content. Show them as they come; do not ship your own copy.
- `logo_url` is `null` when there is no logo: show `initial` on the brand
  colour instead. The `?v=` changes when the logo does, so cache by the whole
  address.
- `look` is what a device that has **never signed in** sees. A device that has
  signed in before keeps its own last look, as a browser does.
- `30` a minute per IP, like every unauthenticated call.

### Rate limits

- 120 requests a minute per token (30 a minute per IP while unauthenticated).
- **6 login attempts a minute** per email + address, 60 a day per address.

Over the limit is `429` with `Retry-After`.

---

## 2. Every failure looks the same

```json
{
  "message": "Asha Rao has 1 day of Casual leave left, and this asks for 3.",
  "code": "domain_refusal",
  "errors": { "from_date": ["…"] }
}
```

| Field | Always? | For |
|---|---|---|
| `message` | yes | Showing a person. Translated — never match on it. |
| `code` | yes | Branching in code. Stable across releases. |
| `errors` | only per-field | Putting a message under the right input. Laravel's shape. |

| Status | `code` | What it means |
|---|---|---|
| 401 | `unauthenticated` | No token, or it has been revoked. Sign in again. |
| 403 | `missing_ability` | The token was not granted this. The message names what it needs. |
| 403 | `forbidden` | Allowed in general, not for *this* record — somebody else's leave. |
| 404 | `not_found` | No such record, or no such address. |
| 405 | `method_not_allowed` | Right address, wrong verb. |
| 422 | `validation_failed` | The body is malformed. `errors` says which fields. |
| 402 | `license_inactive` | **The school's licence is not active.** Every route answers this, sign-in included. See below. |
| 403 | `module_disabled` | **The licence does not include the mobile app.** Every route answers this, sign-in included. See below. |
| 422 | `domain_refusal` | **A rule of the school said no.** Well formed, allowed, refused. |
| 429 | `too_many_requests` | Slow down. |
| 500 | `server_error` | Our bug. Nothing else is disclosed; it is in our logs. |

**When the admin or principal changes permissions** (Settings → Permissions,
or one person's Login access):

- **Something taken away** — the phones of everybody it reaches are signed
  out (`401 unauthenticated` on the next call) and sign in again with the new
  list.
- **Something given** — the abilities on those phones' existing tokens are
  rewritten at once; nobody is signed out. The app learns the new list from
  `GET /auth/me`, which it reads each time it comes back to the screen and on
  the home screen's pull-to-refresh, and shows or hides its menus from it.

`domain_refusal` is the one to design for. It is not an error in the client —
it is the school answering. Show `message` as it is.

### The licence — `license_inactive` and `module_disabled`

The installation runs only on a licence file the License Admin issued for
**its web address** (the domain the app calls; `www.` and the port do not
matter). Activation happens on the school's website, never in the app: the
school's licence administrator signs in at `https://<school domain>/licence`
with the Access ID and Access code Schoolopedia gave them, sends the
installation key shown there to Schoolopedia, and uploads the licence file
they get back. Until then — and whenever the licence has ended, been
suspended or is opened on another domain — **every** `/api/v1` route,
`POST /auth/login`, the public `GET /sign-in` and `GET /sign-in/logo`
included, token or not, answers with one of these two, before anything else
is looked at (no 401, no 422 first). Both carry a `details` object beside
`message` and `code`; no other failure does.

The licence is bound to the domain only — never to a user, a phone, an IP or
a network — so every user of an active school signs in from anywhere.

```json
402 Payment Required
{
  "message": "This school’s ERP is not active. The school must activate it on its website before the app can be used.",
  "code": "license_inactive",
  "details": {
    "reason": "NOT_ACTIVATED",
    "support": { "name": "Schoolopedia Support", "phone": "+91 98300 12345", "email": "help@example.com" }
  }
}
```

- `message` is a sentence for the reason; show it as it is:
  - `EXPIRED`: "This school’s ERP licence has ended. The school must renew it
    on its website before the app can be used."
  - `BLOCKED`: "This school’s ERP licence has been suspended. The school must
    contact its ERP provider."
  - every other reason: "This school’s ERP is not active. The school must
    activate it on its website before the app can be used."
- `details.reason` is one of `NOT_ACTIVATED` (no licence file uploaded yet),
  `EXPIRED`, `BLOCKED`, `DOMAIN_MISMATCH` (the licence file is for another
  web address or installation — e.g. the app points at a domain the licence
  was not issued for), `UNKNOWN_KEY`, `UNVERIFIED` (the saved licence file no
  longer verifies, or — for a licence with online checks — the licence server
  has not confirmed it for 72 hours), `NOT_CONFIGURED` (the installation has
  no licence public key). There is nothing the app can do about any of them
  but tell the user and retry later.
- `details.support` — whom to call. Any of the three may be `null`.

```json
403 Forbidden
{
  "message": "The mobile app is not part of this school’s licence.",
  "code": "module_disabled",
  "details": { "module": "mobile_app" }
}
```

Draw a full-screen "licence" page for either, not a toast: nothing else will
work until it changes. To find out whether it has, call `GET /sign-in` again —
it answers `200` the moment the licence is active (and includes the app)
again. Never open `/licence` inside the app: it is the school administrator's
page on the website.

A module the licence switches off other than the app (fees, exams…) is not an
error of its own: its abilities simply leave `abilities` on the next sign-in
or `/auth/me`, and the same token gets `403 missing_ability` (or
`module_disabled`) on its routes from that moment.

The paid add-ons — Smart class and **Gallery** (`gallery`, since 2026-11-26) —
are on only when the licence names them. The app shows the Gallery tab only
while `abilities` holds `gallery.view` (see *Gallery*).

**Switched on or off while the phone stays signed in** (since 1.25.1). A
token carries what the school gave the person *before* the licence; the
licence is applied on every request. So a module the License Admin switches
**on** works on a phone that is already signed in — no sign-out, no new
sign-in — and one switched **off** stops at once. The License Admin pings
the school (`POST /licence/refresh`) when it changes a module, the status,
the dates or the student limit, so the server has the change at its next
request; a school the ping cannot reach has it within 15 minutes. The app
needs only to re-read `GET /auth/me` — on coming back to the screen and on
pull to refresh (Home and More) — and rebuild its menus and the Smart class
entry (`GET /smart-class/modules`, asked again on every new reading).

**The warning before.** While the licence is active, `/auth/login`,
`/auth/me` (in `user` / `data`) and `/dashboard` (in `data`) carry:

```json
"license": { "valid_until": "2026-12-31", "days_left": 12, "warning": true }
```

Show a banner while `warning` is `true` ("Your school's licence ends on
31/12/2026 — 12 days left"). `valid_until` and `days_left` are `null` on an
installation that does not enforce a licence; `warning` is then `false`.

---

## 3. Endpoints

Every one needs the ability in brackets.

### Dashboard `[dashboard.view]`

`GET /dashboard` — the app's home, in **one request**, because this is the
screen a teacher opens on a staircase between periods.

Query: `company` (optional, 2026-11-18) — the accounts company the `money`
block reads (an id from `money.companies`); left out, empty or `all` = every
company the user may open, added up. An id the user may not open is read as
`all`, never refused.

`dashboard.view` is in `Abilities::ALWAYS`, so every token has it. Every
block inside is gated **twice**:

1. by its **dashboard section** — `dashboard.*`, ticked per role on
   Settings → Permissions ("Dashboard sections") and per person on Login
   access. The school decides what is on each person's home;
2. by the ability that owns the screen behind it — a section never shows
   records the person cannot open.

A block that fails either is **absent, not empty** — draw what you are given
rather than deciding what to hide.

`data.sections` lists the sections that are on for this person, both gates
passed, in a fixed order. Use it for the parts of the home that carry no data
of their own — the welcome card and the quick-services grid — and treat a
section that is missing as "do not draw it":

```json
"sections": ["dashboard.welcome", "dashboard.figures", "dashboard.figure-students",
             "dashboard.figure-attendance", "dashboard.to-mark",
             "dashboard.periods", "dashboard.notices", "dashboard.events",
             "dashboard.todos", "dashboard.quick-services"]
```

**Every card is a section of its own (2026-10-03).** The row of figures was
one section, `dashboard.figures`; it is now one per figure
(`dashboard.figure-*`), and "Collection and expenses" is one per card
(`dashboard.money-*`). `dashboard.figures` is no longer a permission, but it
is still **listed** in `sections` — derived, just before the first figure —
whenever any figure is on, so app builds that look for it keep drawing the
figures card. New builds should read the `dashboard.figure-*` names. A token
minted before the split that still carries `dashboard.figures` is read as
holding every figure.

**Finance cards on their tick alone (2026-12-23).** Every `dashboard.money-*`
card (and `dashboard.payroll`, web only) needs only its own tick on
Permissions or Login access - no Accounts or Payroll page. The director and
the principal start with all of them. A token holding no money card at all
(a phone signed in before the cards were given) is read against the person's
abilities as they stand now; a token holding some is read as it is. A user
with no accounts company ticked reads every active company added up.

| Section | Label on Permissions | Also needs (data) | Blocks it carries |
|---|---|---|---|
| `dashboard.welcome` | Welcome | — | the welcome/identity card (`greeting`, `me`, `today`, `school` are always sent — `me` is needed elsewhere; hide the card when the section is missing) |
| `dashboard.figure-students` | Figure: students enrolled | `students.view` | `roll` |
| `dashboard.figure-attendance` | Figure: student attendance | `attendance.mark` | `attendance` (figures) |
| `dashboard.figure-staff-attendance` | Figure: staff attendance | `attendance.staff.mark` | `staff` |
| `dashboard.figure-leave` | Figure: pending leave approvals | — | web only (the app's leave block is `dashboard.leave`) — staff leave only |
| `dashboard.leave-notes` | Student leave | `attendance.child-leave`; never a parent's login | `leave_notes` (and a figure on the web dashboard) |
| `dashboard.attendance-chart` | Attendance by class | `students.view` or `attendance.mark` | web only |
| `dashboard.to-mark` | Attendance still to mark | `attendance.mark` | `attendance.sections` |
| `dashboard.fees` | Fee collection | `fees.dues` or `fees.collect` | web only (no API block yet) |
| `dashboard.receipts` | Latest fee receipts | `fees.collect` | web only (no API block yet) |
| `dashboard.money-fee-today` | Money: fee collected today | — (the tick alone, since 2026-12-23) | `money.fee_today` |
| `dashboard.money-fee-month` | Money: fee collected this month | same | `money.fee_month` |
| `dashboard.money-other-income` | Money: other income this month | same | `money.other_income_month` |
| `dashboard.money-expenses` | Money: expenses this month | same | `money.expense_month` |
| `dashboard.money-surplus` | Money: surplus this month | same | `money.income_month`, `money.expense_month`, `money.surplus_month` |
| `dashboard.money-cash-bank` | Money: cash and bank now | same | `money.cash`, `money.bank`, `money.cash_bank` |
| `dashboard.money-chart` | Money: income and expense chart | same | `money.trend` |
| `dashboard.money-approvals` | Money: vouchers waiting for approval | — (the tick alone) | `money.pending` |
| `dashboard.money-vendors` | Money: vendor bills to pay | — (the tick alone) | `money.vendors` |
| `dashboard.relief-approvals` | Waive off approvals | — (the tick alone; principal + accountant by default, since 2026-12-23) | `relief_approvals`: `{waiting, can_approve}` — waive offs/concessions waiting this session; `can_approve` = may decide them (`/fees/relief-requests`) |
| `dashboard.admissions` | Recent admissions | `students.all` | `admissions` |
| `dashboard.leave` | Pending leave approvals | `leave.approve` | `leave` |
| `dashboard.periods` | Today's periods | `timetable.view` | `periods` |
| `dashboard.notices` | Notice board | `notices.view` | `notices` |
| `dashboard.events` | Coming up | `notices.view` | `events` |
| `dashboard.todos` | My to-do list | `todo.use` | `todos` |
| `dashboard.quick-services` | Quick services | — (each shortcut still needs its own page) | none — the app's grid |
| `dashboard.children` | My children | a parent's login | none yet — the family dashboard's children |
| `dashboard.child-today` | Today's attendance (child) | `attendance.child`; a parent's login only | none of its own — the app draws the child's Today card (Present / Absent / Not marked) from the child's attendance. **Not in the parent role's defaults** (2026-12-23): ticked on Permissions to show; a teacher switched to Parent reads the parent role's ticks |
| `dashboard.child-fees` | My children’s fees | a parent's login; `fees.child`; the Fees module in the licence | none — the parent home's fees figure, read from `GET /students/{id}/fees` |
| `dashboard.child-homework` | Homework | a parent's login; `homework.view` | none — the parent home's "Homework" card, read from `GET /homework/form` and `GET /homework?pending=1` |
| `dashboard.appointments` | Appointments | `frontdesk.appointments` | `appointments` |
| `dashboard.child-appointments` | My next appointment | a parent's login; `appointments.child` | `child_appointment` |
| `dashboard.store-waiting` | Store: waiting for you | `inventory.approve` or `inventory.entry`; the Inventory module in the licence | `store_waiting` |

`license` — `{valid_until, days_left, warning}` — is always sent, whatever
the sections, for the app's "licence ending" banner (§2, *The licence*).

`attendance` is sent when `dashboard.figure-attendance` **or** `dashboard.to-mark` is on
(and the token has `attendance.mark`). With `dashboard.to-mark` off it still
carries `pending`, `marked`, `total` and `percent`, but `attendance.sections`
is an **empty list** — do not draw "still to mark" from it; check `sections`.

Defaults: every staff role starts with every section **except the money
cards** (what each person then sees is still limited by the data abilities).
Admin and principal start with every section. The **accountant** starts with
`welcome`, `fees`, `receipts`, every `money-*` card, `notices`, `events`,
`todos` and `quick-services` — no figures, attendance or admissions.
The parent role starts with `welcome`, the four `figure-*`, `children`,
`child-fees`, `child-homework`, `child-appointments`, `notices`, `events` and
`quick-services`.
`children`, `child-fees` and `child-homework` are only ever listed on a
parent's login. `child-fees` and `child-homework` (2026-10-21) were granted to
every role the school had already edited, so parents see what they saw before.

**Tokens minted before the sections existed.** Such a token carries no
`dashboard.*` ability at all. Rather than open an already signed-in phone on a
blank home, a token with **none** of the `dashboard.*` sections is read against
the person's abilities as they stand now for the section check only; the data
check is still the token's own, so nothing the token could not reach appears.
A token minted after this change is read as it is. Signing in again gives the
phone a token with its sections.

**Sections newer than the token.** `dashboard.child-fees`,
`dashboard.child-homework`, `dashboard.appointments`,
`dashboard.child-appointments`, `dashboard.leave-notes` and `dashboard.store-waiting` came after tokens already carried sections. A token
without one of them is read against the person's abilities as they stand now
for that section; the data check is still the token's own.

Unticking a section for a role on Settings → Permissions is a role **losing**
something, so — as with every such change — the role's phones are signed out
and sign in again with the new list.

| Block | Section | Ability | What it is |
|---|---|---|---|
| `greeting`, `me`, `today`, `school` | — | — | the line to open with, who they are, the date and `closed`; `school` is `{ "name", "session", "logo_url" }` — `logo_url` (2026-12-09) is the same versioned address as `GET /sign-in`, `null` when no logo is uploaded (draw the initial) |
| `sections` | — | — | the sections on for this person (above) |
| `roll` | `dashboard.figure-students` | `students.view` | `students`, `sections`, `classes` — how many children are theirs |
| `attendance` | `dashboard.figure-attendance` / `dashboard.to-mark` | `attendance.mark` | `pending`, `marked`, `total`, `percent`, and each register in `sections`, **still to mark first** (empty without `dashboard.to-mark`) |
| `periods` | `dashboard.periods` | `timetable.view` | `published` and today's `list`, with clock times |
| `notices` | `dashboard.notices` | `notices.view` | the latest three |
| `events` | `dashboard.events` | `notices.view` | the next three |
| `todos` | `dashboard.todos` | `todo.use` | `open`, and up to four of their own |
| `staff` | `dashboard.figure-staff-attendance` | `attendance.staff.mark` | the staff register today: `total`, `marked`, `pending`, `present`, `absent`, `on_leave`, `percent` |
| `admissions` | `dashboard.admissions` | `students.all` | `session`, `this_month`, and the last five in `recent` |
| `leave` | `dashboard.leave` | `leave.approve` | `waiting`, `waiting_days`, `away_today`, and the four oldest in `list`. **Only with `leave.approve`** — the "Pending leave approvals" card is for the people given Staff leave; `dashboard.leave` alone shows nothing. Open the full list with `GET /leave/approvals` |
| `leave_notes` | `dashboard.leave-notes` | `attendance.child-leave` | `waiting` — parents' leave requests waiting for **this person's** answer — below |
| `money` | any `dashboard.money-*` | see the sections table | collection and expenses from the books — below |
| `appointments` | `dashboard.appointments` | `frontdesk.appointments` | `waiting` (how many wait for an answer), `today_count`, and `today` — the appointments confirmed for today, by time, each as in *Appointments* |
| `child_appointment` | `dashboard.child-appointments` | `appointments.child` | the parent's next confirmed appointment (today or later) as in *Appointments*, or `null` |
| `store_waiting` | `dashboard.store-waiting` | `inventory.approve` and/or `inventory.entry` | what in the store waits for this person — below |

**`store_waiting` — Store: waiting for you (2026-12-13).** Staff only. Three
parts, each present **only when the token may act on it** — a part the person
may not act on is absent, not `0`:

- `orders` — orders to a shop waiting to be passed (`inventory.approve`; an
  order's `url` is `null` without `inventory.entry`, which the website's
  Orders page also needs);
- `requests` — items staff asked the store for and the store has not given in
  full yet (`inventory.entry`), the soonest needed first;
- `approvals` — damaged or lost entries above the limit and stock counts sent
  to be passed (`inventory.approve`), oldest first; `kind` is `writeoff` or
  `count`.

Each part is `{count, oldest}`: `count` is how many wait, `oldest` the first
three. `total` adds up the parts present. Amounts are two-decimal strings,
dates `Y-m-d`, `since` ISO 8601 on the school's clock. `url` is the
**website** address of that order, request or entry (`null` for an order when
the person lacks `inventory.entry`); on the phone, act on it through *Store
approvals*. With the Inventory
module off in the licence the block is `{"total": 0}`.

```json
"store_waiting": {
  "total": 4,
  "orders": { "count": 1, "oldest": [
    { "id": 12, "number": "ORD/2026-27/0012", "shop": "Sharma Stationers", "amount": "15000.00",
      "by": "Ravi Kumar", "since": "2026-12-13T10:02:00+05:30", "url": "https://school.example/inventory/orders?open=12" }
  ] },
  "requests": { "count": 2, "oldest": [
    { "id": 30, "number": "ASK/2026-27/0030", "by": "Asha Verma", "items": 3, "needed_by": "2026-12-15",
      "since": "2026-12-12T09:15:00+05:30", "url": "https://school.example/inventory/asked-for?give=30" }
  ] },
  "approvals": { "count": 1, "oldest": [
    { "key": "entry-41", "kind": "writeoff", "title": "OFF/2026-27/0004", "store": "Main store", "by": "Mohan Lal",
      "amount": "2400.00", "since": "2026-12-11T16:40:00+05:30", "url": "https://school.example/inventory/approvals?open=entry-41" }
  ] }
}
```

**`leave_notes` — parents' leave requests waiting.** Staff only, never on a
parent's home. `waiting` is the same number as `counts.PENDING` of
`GET /child-leave` (no filters): a class teacher counts only the sections they
are class teacher of, somebody with "See every class" (`students.all` — the
principal, the admin) every section, a teacher who is class teacher of no
section `0`. Tap → the leave-notes list (`GET /child-leave`, `PENDING` by
default); a note → `GET /child-leave/{id}`. `leave` (above) is **staff** leave
and is a different block.

```json
"leave_notes": { "waiting": 3 }
```

**`money` — collection and expenses.** Present when at least one money card is
on (both gates). `as_of` (Y-m-d), `month` ("October 2026") and `empty` (true
while nothing at all is posted in the books — show a "nothing in the books
yet" line, not zeros alone) always come; every other field comes **only with
its card** (table above). Amounts are two-decimal strings.

```json
"money": {
  "as_of": "2026-10-02", "month": "October 2026", "empty": false,
  "fee_today": "5000.00", "fee_month": "11000.00", "other_income_month": "1200.00",
  "income_month": "12200.00", "expense_month": "4300.00", "surplus_month": "7900.00",
  "cash": "6400.00", "bank": "1500.00", "cash_bank": "7900.00",
  "trend": [{"month": "2026-05", "label": "May 2026", "income": "0.00", "expense": "0.00"}, …],
  "pending": 2,
  "vendors": {"due": "7500.00", "overdue": "6000.00"},
  "company": null,
  "companies": [{"id": 1, "name": "St Joseph's School"}, {"id": 2, "name": "St Joseph's RBSE"}]
}
```

- **Company filter** (multi-company Accounts, 2026-11-18). `companies` lists
  the accounts companies this user may open — **empty while there is only one**
  (draw no picker then). `company` is the id the figures are for, or `null` for
  all of `companies` added up. To switch, ask `GET /dashboard?company=<id>`
  again. Admin and super admin may open every company; anybody else the ones
  ticked for them. A user who may open none (a director, say) reads every
  active company added up (2026-12-23); `companies` is then empty.

- Every income and expense figure is the **Income & Expenditure report's**
  own (closing journals left out), so the app never disagrees with Accounts →
  Reports. `fee_*` is the report's lines for the ledgers under "Fee income"
  — what fee receipts credited, net of cancelled receipts; a late fine is
  other income. `fee_month + other_income_month = income_month`.
- `trend` is six months ending with this one (this month so far).
- `cash_bank` is today's balance of the active cash and bank ledgers.
- `vendors.overdue` is the part of the open bills more than 30 days old (a
  bill carries no due date of its own).

- `today.closed` is the school's own sentence — "Sunday — the weekly
  holiday" — or `null`. Never work out holidays in a client.
- `attendance.percent` and `sections[].percent` are **null**, never zero,
  before anything is marked: zero reads as "nobody came".
- `periods.published: false` means the school has published no routine at
  all. That is not a refusal here — the rest of the dashboard is still worth
  drawing. `/timetable/mine` *is* a refusal, because there the timetable is
  the whole page.
- Everything is scoped: a teacher's figures count the classes they teach
  (`TeachingScope`), and the notices are the ones they may read
  (`NoticeService`) — the same answers the dashboard screen gets.
- The last three blocks are **the office's desk**, not a teacher's: no
  teacher carries `students.all`, `attendance.staff.mark` or `leave.approve`,
  so a teacher's home is the same screen with three fewer cards. A clerk who
  may mark the staff register but not decide leave gets the first and not the
  third — each block is the ability that owns its own screen.
- `admissions.recent[].admitted_label` is written by the server ("Today",
  "08/04/2026"). Do not format a date in a client.

### Students `[students.view]`

| | |
|---|---|
| `GET /students` | `?q=` name or admission no · `?class=VI` · `?section=A` · `?status=` (left out: LWTC students — left without a TC — unless `?status=LWTC`) · `?per_page=` (max 100) |
| `GET /students/filters` | what the list may be narrowed by: the classes, and per class the sections, this person may see. Sections belong to an academic session (since 2026-12-05): every class/section list in the API is the sections of the school's current session |
| `GET /students/{id}` | one student |
| `GET /students/{id}/subjects` | what this child actually studies: class core **plus** their own optional choices — of the child's own section only (a subject the school teaches in some sections, like Biology in XI Science, is not listed for XI Arts; the same rule narrows `/students/{id}/exams`) |
| `GET /students/{id}/photo` | the child's photograph (image bytes, private — send the bearer token). A teacher of the class or the child's parent; 404 when none was uploaded |
| `GET /students/{id}/attendance?month=` | one child's month, day by day — see [One child's records](#one-childs-records-studentsview) |
| `GET /students/{id}/timetable` | the week of the child's section |
| `GET /students/{id}/exams` | the exams the child sits, each with its subjects |
| `GET /students/{id}/results` | the child's published results; `…/results/{resultId}/card` the report card PDF |
| `GET /students/{id}/fees` | what is owed and the receipts; `…/fees/receipts/{receiptId}/pdf` a receipt PDF |
| `GET/POST /students/{id}/fees/split`, `GET …/fees/splits`, `POST /fees/splits/{id}/undo` | pay monthly instead of quarterly, staff only `[fees.split]` |
| `GET /students/form` `[students.view:add]` | what the admission form offers: classes with their sections, the school's own lists, the defaults, and the number this admission would carry |
| `GET /students/form/districts?state=WB` `[students.view:add]` | the districts of one state, for the district choice: `[{id, name}]` by name, empty for a missing or unknown state |
| `POST /students` `[students.view:add]` | admit a child |

Lists are paginated: `data`, `links`, `meta`.

#### `GET /students/filters`

What the student list may be narrowed by — Class, then Section, as two
separate pickers. Only the classes and sections this person may see
(TeachingScope): a teacher gets the sections they are class teacher of (a
whole-class class teacher gets every section); the office (`students.all`)
gets the whole school; a parent or somebody who teaches nothing gets `[]`.

```json
{
  "data": {
    "classes": [
      { "id": 6, "code": "VI", "name": "Class VI",
        "sections": [ { "id": 1, "name": "A" } ] },
      { "id": 9, "code": "NUR", "name": "Nursery", "sections": [] }
    ]
  }
}
```

Empty `sections` means the class is not split — offer no section picker. A
split class none of whose sections may be opened is left out. Filter the list
with `GET /students?class={code}&section={name}`.

#### Admitting `[students.view:add]`

The web's admission form is seven steps and some sixty fields, and a thumb in
a corridor is not where the health notes get typed. **Send the short
admission** — who the child is, which class, their parents and where they
live — and leave the rest for the office:

```json
POST /students
{
  "school_class_id": 6, "section_id": 2, "roll_no": "7",
  "first_name": "Ishaan", "last_name": "Bandyopadhyay",
  "dob": "2014-06-11", "gender": "M", "category_code": "GEN",
  "father_name": "Rakesh Bandyopadhyay", "father_mobile": "9810012345",
  "mother_name": "Sunita Bandyopadhyay",
  "permanent_address": "14 Rajouri Garden", "permanent_city": "New Delhi",
  "permanent_district_id": 412, "permanent_state_code": "DL",
  "permanent_pin": "110027"
}
```

- **201**, with the new record in `data` — including the `admission_no` it was
  given. That number is decided under a lock at save, which is why
  `/students/form` calls its own `admission_no_preview` a preview.
- **A field you leave out is not touched.** Everything above is required;
  everything else on the full form is optional here, and the office fills it
  on the web. The rules are the admission form's own (`StudentRequest`), so a
  value a clerk could not save at a desk cannot be saved from a phone, and
  the 422 comes back with the same sentence.
- **The district is a choice from a list**, under the state: send
  `permanent_district_id` from `GET /students/form/districts?state=DL`. A
  district from another state is a 422 on `permanent_district_id`. An app
  built before the list may still send `permanent_district` as text instead
  (and no `permanent_district_id`): it is matched to the list within the state
  — `"west delhi"` is West Delhi, `"South 24 PGNS."` is South 24 Parganas — or
  added as the school's own district, so nothing typed is lost. Records keep
  `permanent_district` as text too, a copy of the district's name.
- Four values are filled in for you when absent: today's `admission_date`, a
  new `admission_type_code`, `nationality: "IN"`, and an active `status_code`.
- The **emergency contact defaults to the father** — `emergency_source`, one
  of `FATHER`, `MOTHER`, `OTHER`. For a parent, the name and mobile are taken
  from the Parents fields rather than typed twice; send `OTHER` and then
  `emergency_name`, `emergency_relationship` and `emergency_mobile` yourself.
- The record, the enrolment and the guardians are one transaction
  (`StudentService::admit`) — the same call the screen makes.

`GET /students/form` gives the lists to draw the form with: `classes`, each
with only the `sections` it actually runs and this person may take; `lists`
(`admission_type`, `gender`, `category`, `blood_group`, `state`,
`relationship`, `board`) as ordered `{code, label}` pairs; and `defaults`. **Never hard
code a code list** — a school that adds a category on Settings → Lists sees it
on the phone without a release.

**Board.** Every student record carries `board` — the code of the board the
child studies under, one of the boards the school offers (System → School
details). `GET /students/form` lists those as `lists.board` and gives
`defaults.board_code` (the school's main board). `POST /students` takes an
optional `board_code` from that list; left out, the child goes on the main
board, and a board the school does not offer is a 422 on `board_code`.

`GET /students/{id}` also carries `parent_id` — the Parent ID brothers and
sisters share, e.g. `SPH-PAR-00001` — and `siblings`: the other children
under it, `[{id, admission_no, name, class, section}]`, empty when there are
none. The list carries neither.

**Aadhaar is never sent in full** — `aadhaar_masked` gives the last four
digits, as the screens do.

### One child's records `[students.view]`

The parent app's child screens. Every one is nested under the student and
rides `students.view`, which a parent's role has by default — so a parent
needs no other page. **Read only**: nothing here marks, pays or changes
anything.

**Who may call — the same for all of them:**

- **A parent** (`is_parent: true`): only their own children (the ids in
  `children`). Any other student id — a classmate included — is
  `403 forbidden`, "This is not one of your children." **And** the screen's
  own tick for the parent role on Settings → Permissions, or
  `403 missing_ability` (since 2026-11-07; parents have all of them by
  default):

  | Endpoint | A parent also needs |
  |---|---|
  | `attendance` | `attendance.child` |
  | `timetable` | `timetable.child` |
  | `exams` | `exams.child` |
  | `results`, `results/{id}/card` | `results.child` |
  | `fees`, `fees/receipts/{id}/pdf` | `fees.child` |
  | `fees/receipts/{id}/pdf` (and receipts in `fees`) | `fees.child-receipts` too (2026-12-21) |
- **Staff**: a student of a class they teach (every student, with
  `students.all`), **and** the ability of the matching desk screen, or
  `403 missing_ability`:

  | Endpoint | Staff also need any of |
  |---|---|
  | `attendance` | `attendance.mark`, `reports.attendance.students` |
  | `timetable` | `timetable.view` |
  | `exams` | `exams.view` |
  | `results`, `results/{id}/card` | `exams.results` |
  | `fees`, `fees/receipts/{id}/pdf` | `fees.collect`, `fees.dues` |

  A student outside their classes is `403 forbidden`, "This student is not in
  a class you teach."
- **Licence**: a module the licence leaves out (attendance, timetable, exams,
  fees) is `403 forbidden` for everybody — "Fees is not part of this school’s
  licence." — not `module_disabled`; the rest of the app carries on. Hide the
  tile.
- An unknown student id is `404 not_found`.

#### `GET /students/{id}/attendance?month=2026-09`

`month` is `YYYY-MM`; omit it for this month. Anything else is
`422 validation_failed`.

```json
{
  "data": {
    "student": { "id": 412, "name": "Riya Das", "admission_no": "ADM-101" },
    "month": "2026-09",
    "days": [
      { "date": "2026-09-01", "weekday": 2, "state": "present", "code": "P", "label": "Present", "note": null },
      { "date": "2026-09-02", "weekday": 3, "state": "absent", "code": "A", "label": "Absent", "note": null },
      { "date": "2026-09-05", "weekday": 6, "state": "holiday", "code": null, "label": null, "note": "Teachers’ Day" },
      { "date": "2026-09-06", "weekday": 7, "state": "sunday", "code": null, "label": null, "note": "Sunday" },
      { "date": "2026-09-07", "weekday": 1, "state": "not_marked", "code": null, "label": null, "note": null },
      { "date": "2026-09-17", "weekday": 4, "state": "future", "code": null, "label": null, "note": null }
    ],
    "totals": {
      "present": 1, "absent": 1, "late": 1, "half_day": 0, "leave": 1, "prep_leave": 0,
      "working_days": 13, "marked": 4, "not_marked": 9, "holidays": 1,
      "attended": 2, "percent": 50
    },
    "status_labels": { "present": "Present", "absent": "Absent", "late": "Late", "half_day": "Half day", "leave": "Leave", "prep_leave": "Preparation leave" },
    "day_labels": { "holiday": "Holiday", "sunday": "Sunday", "out_of_session": "Outside the session", "not_marked": "Not marked", "future": "Not marked yet" }
  }
}
```

- Every day of the month is listed. `state` is one of `present`, `absent`,
  `late`, `half_day`, `leave`, `prep_leave` (a mark was taken), `holiday`,
  `sunday`, `out_of_session` (the school was shut), `not_marked` (an open day
  with no mark yet) or `future`. `weekday` is ISO (1 = Monday).
- `code` is the register's own code (`P`, `A`, `L`, `H`, `LV`, `PL`); `note`
  says why a shut day was shut — the holiday's name.
- `day_labels` (2026-10-21) is the word for each day **with no mark**, keyed by
  `state`, as `status_labels` is for the marks: the legend's Holiday and Not
  marked rows and a tapped day ("Not marked yet" for one still to come). A shut
  day's own `note` (the holiday's name) comes first. Never write these words
  in the client; leave a row out if the word is missing (an older server).
- **Never work the percentage out yourself.** `percent` is the register's: days
  attended over **days marked** (late counts whole, half day half, leave not
  at all); `null` when nothing was marked. `working_days` is the open days up
  to today, marked or not.
- Only students' holidays (and everybody's) shut a child's day; a staff-only
  holiday is a school day here.
- Always show the state in words beside any colour (Present / Absent).

#### `GET /students/{id}/timetable`

The child's section's week, from the **published** routine — the same shape as
`GET /timetable/section`, without having to name a class:

```json
{
  "data": {
    "student": { "id": 412, "name": "Riya Das" },
    "for": { "class": "VI", "section": "A" },
    "timetable": { "id": 3, "name": "Term 1", "effective_from": "2026-06-01", "published_at": "2026-05-30T10:12:00+05:30" },
    "days": [1, 2, 3, 4, 5, 6],
    "week": {
      "1": [
        { "period": 1, "starts_at": "08:00", "ends_at": "08:40", "subject": "English", "subject_code": "ENG", "teacher": "Asha Rao", "room": "R-12" }
      ]
    }
  }
}
```

`week` is keyed by weekday (1 = Monday); a field with no value is left out
(`room`, `teacher`). `days` is the weekdays the school works, in order — draw
these, as for [Timetable](#timetable-timetableview). Nothing published yet, or a child with no class this
session, is `422 domain_refusal` with the sentence to show.

#### `GET /students/{id}/exams`

The exams the child's class sits this session, each with its "date sheet":

```json
{
  "data": [
    {
      "exam": { "id": 7, "name": "Periodic Test 1", "code": null, "kind": null, "kind_code": null, "kind_label": null, "term": null, "term_label": null, "starts_on": null, "ends_on": null, "published_at": null },
      "class": "VI",
      "papers": [
        {
          "subject": { "id": 11, "code": "ENG", "name": "English", "result_as": "MARKS", "either": false },
          "on": null, "starts_at": null, "ends_at": null,
          "marks": { "parts": [ { "title": "Test paper", "source": "WRITTEN", "max": 40 } ], "total": 40, "pass": 14 }
        }
      ]
    }
  ]
}
```

- **What a date sheet is now.** Since 2026-09-23 exams are not dated and there
  is no "put out" step: an exam is listed once it has subjects for the class,
  and its "date sheet" is those subjects with their marks and pass marks. `on`,
  `starts_at`, `ends_at` (and the exam's `starts_on` / `ends_on`) are `null`
  unless set before the change — do not sort or group by them; keep the order
  sent. Each paper is as in [Exams](#exams-examsview).
- **Only the subjects this child takes**: an optional subject they did not
  choose (a third language, say) is left out.
- An exam with no subjects for the class yet is not listed. No exams is `[]`.
  A child with no class this session is `422 domain_refusal`.

#### `GET /students/{id}/results`

Every **published** result of the child, newest session first. "Published" is
what the school has let families see: a result still being made, or taken back
for correction, is not sent at all.

```json
{
  "data": [
    {
      "id": 88, "result": "Annual", "result_setup_id": 4, "title": "Annual Report Card",
      "session": "2026-27", "published_at": "2027-03-20T11:00:00+05:30",
      "student": { "id": 412, "name": "Riya Das", "admission_no": "ADM-101" },
      "obtained": 536, "max": 800, "percent": 67, "grade": "B",
      "status": "PASS", "status_label": "Pass",
      "attendance_percent": 91.5, "remark": "A steady year.",
      "subjects": [
        { "code": "ENG", "name": "English", "part": "Scholastic", "graded": false, "obtained": 84, "max": 100, "percent": 84, "grade": "A", "passed": true, "absent": false }
      ],
      "report_card_url": "https://school.example/api/v1/students/412/results/88/card"
    }
  ]
}
```

- **No rank for a parent.** `rank` and `section_rank` are not sent to a
  parent's token at all (staff get them, here and on `GET /results/…`).
- `status` is `PASS`, `COMPARTMENT`, `FAIL`, `INCOMPLETE` or `NOT_ELIGIBLE`;
  show `status_label`. Figures are stored when the result is made and do not
  move when a mark changes.
- `GET /students/{id}/results/{resultId}/card` is the report card PDF
  (`application/pdf`, send the bearer token) in the school's own design. A
  result that is not this child's, or not published, is `404`. Staff see the
  results of the class the result was made for (last year's class is last
  year's teacher's).

#### `GET /students/{id}/fees`

Every fee assigned this session (paid ones too), what is still owed, and the receipts — all of the current session ([Sessions](#sessions-anyone-signed-in)). Amounts are **two-decimal strings**
(`"11374.00"`), never floats — add them exactly; show with `₹` and lakh
grouping.

`label` names the line: "Instalment 2" for an instalment, or the plan's own name
("One time") for a fee charged once - registration, admission (since 1.31.0). A
fee charged once is never late: its `days_overdue` is 0, it takes no `fine`, and
its `status` is never `OVERDUE`.

```json
{
  "data": {
    "student": { "id": 412, "name": "Riya Das", "admission_no": "ADM-101" },
    "pay_by": "2026-10-20",
    "receipts_shown": true,
    "fees": [
      {
        "demand_id": 900, "head": "Tuition", "instalment": 1, "label": "Instalment 1",
        "period": "April 2026", "due_date": "2026-04-20", "days_overdue": 0,
        "amount": "11374.00", "concession": "0.00", "fine": "0.00",
        "paid": "11374.00", "waived": "0.00", "balance": "0.00",
        "status": "PAID", "status_label": "Paid",
        "receipts": [ { "id": 5521, "receipt_no": "R/2026/0412", "date": "2026-04-20", "amount": "11374.00" } ]
      },
      {
        "demand_id": 901, "head": "Tuition", "instalment": 2, "label": "Instalment 2",
        "period": "July 2026", "due_date": "2026-07-20", "days_overdue": 51,
        "amount": "11374.00", "concession": "0.00", "fine": "250.00",
        "paid": "0.00", "waived": "0.00", "balance": "11624.00",
        "status": "OVERDUE", "status_label": "Overdue", "receipts": []
      }
    ],
    "fees_totals": { "amount": "45496.00", "concession": "0.00", "fine": "250.00", "paid": "11374.00", "waived": "0.00", "balance": "34372.00" },
    "dues": [
      {
        "demand_id": 901, "head": "Tuition", "instalment": 2, "label": "Instalment 2",
        "split": null, "period": "July 2026", "due_date": "2026-07-20", "days_overdue": 51, "overdue": true,
        "amount": "11374.00", "concession": "0.00", "fine": "250.00",
        "paid": "0.00", "waived": "0.00", "balance": "11624.00"
      },
      {
        "demand_id": 1204, "head": "Tuition", "instalment": 3, "label": "October (from Oct-Dec)",
        "split": { "from": "Oct-Dec", "part": 1 }, "period": "October 2026",
        "due_date": "2026-10-20", "days_overdue": 0, "overdue": false,
        "amount": "3791.00", "concession": "0.00", "fine": "0.00",
        "paid": "0.00", "waived": "0.00", "balance": "3791.00"
      }
    ],
    "totals": { "due": "22998.00", "overdue": "11624.00", "advance": "0.00" },
    "receipts": [
      {
        "id": 5521, "receipt_no": "R/2026/0412", "date": "2026-04-20", "session": "2026-27",
        "amount": "11374.00", "fine": "0.00", "advance": "0.00",
        "mode": { "code": "CASH", "name": "Cash" },
        "status": "ISSUED", "status_label": "Issued", "cancelled": false,
        "lines": [ { "head": "Tuition", "instalment": 1, "label": "Instalment 1", "due_date": "2026-04-20", "amount": "11374.00", "fine": "0.00" } ],
        "pdf_url": "https://school.example/api/v1/students/412/fees/receipts/5521/pdf"
      }
    ]
  }
}
```

- `fees` (2026-11-17) is **every fee assigned this session**, oldest due
  first — paid, part paid, due, overdue — the Collect fees counter's "fees
  assigned". `status` is `PAID`, `PART_PAID`, `DUE`, `OVERDUE`, `RTE` (paid
  by the government's RTE share), `WRITTEN_OFF`, `TC_TAKEN` (closed when the student took a TC without paying) or `CARRIED` (moved into next
  year's Previous year dues); show `status_label`. `receipts` on a line are
  the issued receipts that paid it (`amount` = what that receipt put on this
  line, fee + late fee); open one with the receipt PDF below. A quarter made
  monthly shows its months, as in `dues`. `fees_totals` adds the lines up.
  Use `fees` for the full list; `dues` stays for what is owing.
- `dues` is every instalment still owing something **this session**, oldest
  due first — including ones not due yet (`overdue: false`). It is the very
  figure the Collect fees counter opens with: concession and late fee worked
  out **to today**. Opening it never posts a fine. Never compute a balance in
  the client: `balance = amount − concession − paid − waived + fine` is
  already done.
- `period` is the month the instalment falls due in ("July 2026"). `waived`
  is what the school gave up or corrected on that line.
- `label` is how to name the line under its head: `"Instalment 2"`, or for a
  parent the school lets **pay monthly instead of quarterly** (2026-10-13)
  `"October (from Oct-Dec)"`. Show `label`, not `instalment`.
- `split` is `null` on an ordinary line. On a monthly line it is
  `{ "from": "Oct-Dec", "part": n }`: the quarter it came from, and a running
  number (1, 2, 3; it continues 4, 5, 6 if the school put the quarter back and
  made it monthly again — order by `due_date`, not by `part`). The quarter
  itself is **never** in `dues` once it is monthly: its months are, each with
  its own due date, late fee and balance, and several of them share one
  `instalment` number. Receipt `lines` carry the same `label`.
- `totals.due` is the sum of the balances; `overdue` the part of it past due;
  `advance` money paid ahead and held against the next instalment.
- `pay_by` (2026-10-21) — the date to show as "Pay by …": the due date of the
  first instalment still owing that is not yet past due, by the counter's own
  reading of overdue. `null` when nothing owed is still to come. Never pick it
  from `dues` yourself.
- `receipts_shown` (2026-12-21) — `false` for a parent without
  `fees.child-receipts` (Settings → Permissions, "Fee receipts of my
  children"). Then `receipts` is `[]`, every fee's `receipts` is `[]`, and the
  PDF is `403 missing_ability`; paid and due figures stay. Hide the Receipts
  tab and the receipt tags. Always `true` for staff. Missing (older server) =
  `true`.
- `receipts` — the child's receipts **of the current session only**
  (2026-12-06; before, every session), newest first — the same session as
  `fees` and `dues` ([Sessions](#sessions-anyone-signed-in)); each receipt's `session` names
  its year. A
  cancelled one stays in the list (`status: "CANCELLED"`, `cancelled: true`)
  so the series has no gap; show it struck through, never as paid.
- `status_label` on each receipt is the school's word for `status`
  ("Issued", "Cancelled") — show it, not a word of your own.
- `GET /students/{id}/fees/receipts/{receiptId}/pdf` — the printed receipt
  (`application/pdf`), the counter's own, from what was frozen when the money
  was taken. Another child's receipt under this child's id is `404`.
- **No payment from the app.** Paying stays at the school's counter.

#### Pay monthly instead of quarterly (staff) `[fees.split]`

One parent pays a quarter (or any instalment longer than a month) month by
month: the quarter's balance becomes one bill per month, on the same day of
each month as the quarter's due date, rounded to the rupee with the last month
taking the rest (1000 → 333, 333, 334). Nothing paid is touched; a part-paid
quarter has only its balance split; an admission fee, an annual charge, an RTE
student's fees and a line with a late fee still owed are never split. The
total owed does not change, and nothing is posted to accounts.

| Call | What |
|---|---|
| `GET /students/{id}/fees/split?from_instalment=2&with_siblings=1` | what it would do — writes nothing |
| `POST /students/{id}/fees/split` `{from_instalment, with_siblings?, note}` | make it monthly; `201` with one split per student |
| `GET /students/{id}/fees/splits` | what this student pays monthly now, each with `undoable` |
| `POST /fees/splits/{splitId}/undo` `{reason}` | back to the quarter |

```json
{
  "data": {
    "students": [
      {
        "student": { "id": 412, "name": "Riya Das" },
        "lines": [
          {
            "demand_id": 902, "head": "Tuition", "instalment": 3, "range": "Oct-Dec",
            "due_date": "2026-10-20", "balance": "11374.00",
            "months": [
              { "month": "October", "due_date": "2026-10-20", "amount": "3791.00" },
              { "month": "November", "due_date": "2026-11-20", "amount": "3791.00" },
              { "month": "December", "due_date": "2026-12-20", "amount": "3792.00" }
            ]
          }
        ],
        "skipped": []
      }
    ],
    "total": "11374.00",
    "lines": 1
  }
}
```

- `from_instalment`: that instalment and every later one is split.
  `with_siblings` (default false) does the same for every brother and sister
  enrolled this session — each gets a split of their own. `note` (3–200
  characters) is required to save.
- `skipped` says, in plain words, why a line was left out (a late fee owed, too
  little left). A save that splits nothing is `422`.
- A split (POST response, `splits`, undo) is
  `{ id, student_id, from_instalment, note, made_at, undone_at, months: [ { demand_id, head, instalment, label, due_date, amount, cancelled } ] }`.
- Undo is `422` once money, a waiver or a correction is recorded on any of its
  months (cancel that receipt first). A late fee posted on a month is reversed
  with it. `reason` is required.
- Without `fees.split` every call is `403`; another school's student is `404`.

### Holidays `[anyone signed in; a parent: holidays.view]`

Staff are not asked for an ability. A parent needs `holidays.view` (the
Holidays tick for the parent role), or `403 missing_ability`.

`GET /holidays?year=2026` — the school's holidays **for students**:

```json
{
  "data": [
    { "date": "2026-09-05", "weekday": 6, "name": "Teachers’ Day", "past": true, "days_away": -11, "when_label": null, "past_label": "Past" },
    { "date": "2026-10-02", "weekday": 5, "name": "Gandhi Jayanti", "past": false, "days_away": 16, "when_label": "In 16 days", "past_label": null }
  ],
  "meta": { "from": "2026-04-01", "to": "2027-03-31", "session": "2026-27" }
}
```

- Without `year`, the session the school is working in (April to March);
  `year` (2000–2100) narrows to that calendar year. Anything else is `422`.
- Students' holidays and everybody's; staff-only days are left out. Sundays
  are not listed — paint them yourself. A holiday of several days is one row
  per day.
- `days_away` (2026-10-21) counts whole days from the **server's** today — 0
  today, negative once gone. `when_label` words it: "Today", "Tomorrow",
  "In 16 days"; `null` for a day gone. For a holiday of several days, use its
  first day not yet gone ("Today" while it is under way). Never count from the
  phone's clock.
- `past_label` (2026-10-21) — the word for a day gone ("Past", translated);
  `null` while the day is still to come. Show it on a gone holiday as it
  comes; show nothing when it is `null` — the app has no word of its own.
  For a holiday of several days, use its last day's.
- No ability: any token may read it. A licence without **attendance** (where
  holidays are kept) is `403 forbidden`.

### Staff `[staff.view]`

`GET /staff` (`?q=`, `?teaching_only=1`), `GET /staff/{id}`. Each carries
`photo_url` beside `name` — see *Staff photographs* below.

### Staff photographs `[any staff login]`

`GET /staff/{id}/photo` — the staff member's photograph (image bytes, private,
`Cache-Control: private, max-age=3600` — send the bearer token, as for
`GET /students/{id}/photo`). **Any staff login, no ability needed** — a leave
approver without Staff sees the applicant's face. A parent's login gets `403`,
no token `401`, no photograph uploaded `404`.

Wherever the staff app shows a staff member, a `photo_url` (absolute address of
that route, or `null` when there is no photograph) comes beside the name. For a
parent caller it is always `null`. Draw initials when it is `null`.

| Endpoint | Where |
|---|---|
| `GET /staff`, `GET /staff/{id}` | `data[].photo_url`, `data.photo_url` |
| `GET /leave/requests`, `GET /leave/approvals`, apply / approve / reject / cancel answers | `data[].staff.photo_url` (`data.staff.photo_url`) |
| `GET /leave/balances` | `data.staff.photo_url` |
| `GET /dashboard` | `data.leave.list[].staff_photo_url` (beside the `staff` name string) |
| `GET /timetable/section` (class week) | `data.week.{day}[].teacher_photo_url` — left out with `teacher` when there is none |
| `GET /timetable/teacher/{id}`, `GET /timetable/mine` | `data.for.photo_url` |
| `GET /homework`, `GET /homework/{id}` (and save answers) | `data[].set_by_photo_url` (beside the `set_by` name string) |
| `GET /notices`, `GET /notices/{id}`, dashboard `notices` / `events` | `published.by_photo_url` (beside `published.by`) |
| `GET /attendance/staff` | `data.roster[].staff.photo_url` |
| `GET /frontdesk/appointments…`, `GET /appointments…`, dashboard `appointments.today` | `meet_staff.photo_url` |
| `GET /frontdesk/visitors…` | `meet_staff.photo_url` |
| `GET /inventory/still-out` | `data[].staff.photo_url` |

Staff chat keeps its own `photo_url` (`GET /chat/people/{user}/photo`).

**No payroll here, ever.** No salary, bank account, PF or ESI. PAN and Aadhaar
come masked. Payroll gets its own module and its own ability.

### Attendance `[attendance.mark]` / `[attendance.staff.mark]`

| | |
|---|---|
| `GET /attendance/calendar?month=2026-09` | which days can be marked, why not for the rest, and **how far each one has got**. `?register=staff` reads the staff register instead `[attendance.staff.mark]` |
| `GET /attendance/registers?date=…` | the classes this person may take that day, each with the sections it runs and how far each has got |
| `GET /attendance/section?class=VI&section=A&date=…` | the roll, each child's mark, and `refusal` |
| `POST /attendance/section` | mark the section |
| `GET /attendance/staff?date=…` | the staff roll, with `on_leave` where approved leave covers the day |
| `POST /attendance/staff` | mark the staff register |

```json
POST /attendance/section
{
  "class": "VI", "section": "A", "date": "2026-09-09",
  "marks": [ { "student_id": 12, "status": "A", "remark": "Fever" } ]
}
```

**Pick the day, then the class.** The calendar is what a phone opens first,
so every day carries `state` — one word, decided on the server so every
client paints the same square the same colour:

| `state` | |
|---|---|
| `closed` | the school was shut; `closed` carries its own sentence |
| `future` | the day has not come yet |
| `none` | open, and nothing marked |
| `part` | some of the roll marked — the register nobody finished |
| `done` | the whole roll marked |

`marked` beside it is how many of the roll carry a mark, and `roll` on the
month is what they are out of. **`roll` is one figure for the month, not one
a day** — otherwise a child who joined on the 12th would leave the 11th
looking under-marked for ever.

The month also carries (2026-10-21):

- `today` — the school's date (`YYYY-MM-DD`), the day `future` is measured
  against. Ring this square as today; never the phone's clock.
- `pending` — how many days this month are still to take: open, already
  happened, and `state` is `none` or `part`. Counted by the server; show it
  as is.

e.g. `"today": "2026-09-09", "pending": 6` in `data`.

And the marks themselves (2026-12-24):

- `statuses` and `status_labels` — the codes this register offers, in the
  web's order, with their words. Staff has `OD` where students have `PL`.
- `totals` — how many of each code the whole month has, zeros included.
- `counts` on each day — how many carry each code that day, only the codes
  that were used; `{}` when nothing is marked.

e.g. `"totals": { "P": 720, "A": 41, "L": 6, "H": 2, "LV": 11, "PL": 0 }` in
`data`, and `"counts": { "P": 36, "A": 3, "LV": 1 }` on a day.

Then `GET /attendance/registers?date=…` gives the classes to choose from,
each with the sections it actually runs (`section_id: null` means the class
is not split, so there is nothing to pick), `total`, `marked`, `percent` and
`marked_at`. It carries the day's `refusal` too, so a client can say why
before it offers a class to open.

Two things worth knowing:

- **Send only the exceptions.** Every child on the roll gets a row; anyone you
  do not send is marked present. That is the same rule as the grid on screen,
  which opens with everybody present.
- `refusal` on a GET is `null` when the day can be marked and a **sentence**
  when it cannot ("Sunday — the weekly holiday", "Ganesh Chaturthi"). Show it
  and disable the grid; a POST on such a day returns `domain_refusal` with the
  same words.

On the **staff** roll, each row also carries `defaults_to`: what that person
counts as if nobody says otherwise. It is usually present, and **leave** for
somebody whose leave is approved for the day or who is away long term. It is
`AttendanceService`'s own answer and the very one the save will use, so send
your exceptions against it rather than against "present" — and draw the
register you are about to write, not one you guessed. `on_leave` beside it
names the kind of leave, in the school's words, so a client can say why.

Statuses come back in the response (`statuses`) rather than being hard-coded
in your client: `P A L H LV OD` — and `status_labels` gives the word for each
in the reader's language, so a client shows "Half day" without a dictionary of
its own that drifts from ours.

### Attendance by location — staff app `[any staff signed in]`, My attendance `[attendance.own]`

(staff-location-attendance-contract.md 4, 2026-12-12.) The staff app marks
its own user in and out by where the phone is. **Nobody presses a button and
no ability is needed** for the config and the events: every staff member
signed in on the app is marked. Whose events they are comes from the token
alone — never send a staff or user id (one in the body is ignored). The IP
is taken from the request. Licence without the `attendance` module: 403
`module_disabled`.

| | |
|---|---|
| `GET /attendance/location/config` | the switch, the school's point, the distances, today's working window, the server's clock |
| `POST /attendance/location/events` | 1-50 in / out events (the offline queue). **Throttled at 30 calls a minute** on top of the usual limit |
| `GET /attendance/own?month=2026-12` | My attendance: the token's own month, each day's in / out list, the totals `[attendance.own]` |

#### `GET /attendance/location/config`

```json
{ "data": {
  "enabled": true, "location_set": true,
  "school_latitude": 26.9124336, "school_longitude": 75.7872709,
  "allowed_distance_m": 50, "exit_buffer_m": 30, "out_after_minutes": 5,
  "window_start": "00:00", "window_end": "23:59",
  "school_start": "08:00", "school_end": "14:30",
  "server_time": "2026-12-12T08:04:11+05:30",
  "is_staff": true, "closed_today": false, "closed_reason": null
} }
```

- `enabled` is true only when the school's switch is on, the school takes
  attendance **By location** or **Both** (Settings -> Staff attendance
  settings, staff-face-kiosk-contract.md 3, 2026-12-15), **and** its point is
  saved. With **By face** only it is false. False: register no geofence and
  send nothing.
- Geofence radius = `allowed_distance_m`. An **out** counts only beyond
  `allowed_distance_m + exit_buffer_m`, after `out_after_minutes` outside.
- Send only between `window_start` and `window_end` (today's, IST; now the
  whole day — the server decides what counts against `school_start` /
  `school_end`), and nothing when `closed_today` (Sunday, a staff holiday, out of session;
  `closed_reason` says which).
- `is_staff: false` (a parent, or a login with no staff record): do nothing.
- Keep `server_time` as the phone's last known good server time.
  Fetch the config again on app open and when it may have changed.

#### `POST /attendance/location/events`

```json
{ "events": [
  { "kind": "in", "event_time": "2026-12-12T08:04:00+05:30",
    "latitude": 26.9124, "longitude": 75.7873, "accuracy_m": 12.5,
    "is_mock_location": false, "device_model": "Redmi Note 12",
    "os_version": "Android 14", "app_version": "1.40.0",
    "device_id": "a1b2c3", "source": "geofence",
    "nonce": "2b7c0f9e-6c1d-4a51-9a0e-1f2d3c4b5a69" }
] }
```

`kind` is `in` / `out`; `source` is `geofence` / `app_open`; `nonce` is your
own unique id for the event (8-64 characters). All of `kind, event_time,
latitude, longitude, accuracy_m, is_mock_location, source, nonce` are
required; the phone details are optional but always send them.

```json
{ "data": {
  "results": [ { "nonce": "2b7c0f9e-…", "result": "accepted", "reason": null } ],
  "today": { "status": "L", "status_label": "Late", "check_in": "08:24",
             "check_out": null, "early_in": false, "early_out": false, "late_out": false,
             "inside": true, "message": "In since 08:24 · Late" }
} }
```

One result per event, in the order sent: `accepted`, `ignored` or `refused`,
with a `reason` sentence for the last two (and for an accepted event on a day
the office marked by hand: it is only logged). Every event is kept in the
school's in / out log whatever its result — **do not resend** an `ignored` or
`refused` one.

- **Retry with the same nonce.** A nonce already received returns its earlier
  result and saves nothing twice, so a call that timed out can be sent again.
- **Time.** An `in` arriving within 2 minutes of its `event_time` is saved at
  the server's time. An `out` arriving within `out_after_minutes` + 2 minutes
  is on time too and keeps your `event_time` (the first reading beyond the
  buffer). Later than that either kind is "sent late": the phone's time is
  used and the day shows a "sent late" badge. A late event older than 7 days
  is refused, and so is one **earlier than the last on-time event this
  `device_id` already sent** (the phone's clock was set back). So send the
  queue **oldest first, before any new reading**.
- **Refused:** the school's switch off or the school taking attendance by
  face only ("Attendance by location is switched off for the school."), its point not set, a login with no
  staff record or not on the roll, `is_mock_location: true`, `accuracy_m`
  over 100.
- **Ignored:** an `in` after `school_end`; an `out` after `school_end` when
  the day's last accepted event before it is not an in (a staff member
  living near the school); a closed day, approved full-day
  leave, an `in` farther than `allowed_distance_m`, an `out` not beyond
  `allowed_distance_m + exit_buffer_m` ("Still inside the school area").
- The day is rebuilt from its accepted events in time order: check-in = the
  first in, check-out = the last out (cleared by a later in). Present / Late
  / Half day come from the school timings. A day the office marked by hand is
  never changed. Days still "in" are closed at the school's end time by the
  server ("auto").
- **Both** (location and face, 2026-12-15): the face kiosk decides the day.
  An event that passes every check is `accepted` with the reason "Face
  attendance decides the day; this is only logged." — it is kept in the in /
  out log but **never builds or changes the day**; a day with no face scan
  stays unmarked. `today` then shows the face day ("In at 07:52 (face) ·
  Present").

> **Face attendance kiosk** (staff-face-kiosk-contract.md 4) is not part of
> this API: it runs in the ERP's own web page on a phone's browser
> (`/face-kiosk`, session login), so the app needs no change for it.
- `today.message` is ready to show as it is; `inside` says whether the
  server's last accepted event today is an in.

#### `GET /attendance/own?month=2026-12` `[attendance.own]`

Only the token's own staff record (403 `forbidden` for a login with no staff
record). `month` defaults to this month.

```json
{ "data": {
  "month": "2026-12",
  "staff": { "id": 7, "name": "Anita Sharma" },
  "days": [
    { "date": "2026-12-12", "status": "L", "status_label": "Late",
      "check_in": "08:24", "check_out": "14:30", "check_out_auto": true,
      "check_in_sent_late": false, "check_out_sent_late": false,
      "source": "location", "early_in": false, "early_out": false, "late_out": false,
      "closed": null,
      "events": [ { "kind": "in", "time": "08:24", "sent_late": false } ] }
  ],
  "totals": { "P": 18, "L": 2, "H": 0, "LV": 1, "PL": 0, "OD": 0, "A": 0 }
} }
```

Every day of the month is listed; a day with no mark has `status: null`.
`closed` is the reason the school was shut that day (or null). `source` is
`manual`, `location`, `import` or `biometric`. `events` are the day's
accepted ins and outs, oldest first. Read only.

**Time badges** (here, in `today` and in `GET /attendance/staff` roster rows),
against the school timings: `early_in` = check-in before school start;
`early_out` = check-out before school end; `late_out` = check-out after school
end. The automatic check-out is never early or late. Show each as a small
"Early in" / "Early out" / "Late out" badge beside the time.

### Notice board `[notices.view]`

| | |
|---|---|
| `GET /notices?limit=` | what is on the board for **this reader** today, pinned first |
| `GET /notices/upcoming?limit=` | events still to come, soonest first — the app's diary |
| `GET /notices/{id}` | one notice |

A notice carries `event: null` unless it is an event, in which case `event.on`,
`event.at`, `event.venue` and a ready-made `event.label`.

**A link and a document.** A notice may carry one link and one document — a
PDF, a Word file, or a photo of the printed circular (JPG, PNG, WEBP), up to
10 MB. Both keys are always present and `null` when there is none. The
`attachment` object is the same shape as homework's:

```json
GET /notices/7
{
  "data": {
    "id": 7,
    "kind": "NOTICE",
    "title": "Annual day circular",
    "body": "Details in the attached circular.",
    "audience": "CUSTOM",
    "audience_label": "Parent",
    "is_pinned": false,
    "link_url": "https://forms.gle/annual-day",
    "attachment": {
      "name": "annual-day.pdf",
      "mime": "application/pdf",
      "bytes": 245760,
      "label": "PDF · 240 KB",
      "url": "https://…/notice-files/7?expires=…&signature=…"
    },
    "event": null,
    "shows": { "from": "2026-09-26", "until": null },
    "published": { "by": "The Principal", "by_photo_url": null, "at": "2026-09-26T04:30:00+00:00" }
  }
}
```

- **`attachment.url` lives for thirty minutes.** Open it in the phone's
  browser (or an image view) — it needs no token, the signature is the
  permission. Do not keep it: fetch the notice again for a fresh one. Without
  its signature, or past its time, it is `403`; a removed notice's file is
  `404`.
- `attachment.mime` starting `image/` is a photo: show it as a picture with a
  tap-through to the full file, rather than only a chip. `label` is ready to
  show (`"PDF · 240 KB"`, `"JPG · 1.2 MB"`).
- `link_url` always starts `http://` or `https://`. Open it outside the app.
- The same two keys come on `/notices/upcoming` and on the dashboard's
  `notices` / `events`.

**Who it is for.** `audience` is one of:

| `audience` | read by |
|---|---|
| `ALL` | all staff — it always meant staff; parents never read it |
| `TEACHING` | teaching staff |
| `OFFICE` | office (non-teaching) staff |
| `HEADS` | admin, principal, vice principal, coordinators, heads of department |
| `CUSTOM` | chosen people: any mix of roles, members of staff, students and classes (a class's notice is read by its students' parents) |

A `CUSTOM` notice is read by a login whose role was chosen (choosing the
Parent role reaches every parent), by a chosen member of staff, and — since
students do not sign in — by the **parents of a chosen student**.

`audience_label` is the line to show under the title: `"All staff"`,
`"Teaching staff"`, …, or for `CUSTOM` a short summary of the chosen readers —
names when one or two of a kind, counts beyond:
`"Class teacher, Accountant · 3 staff · Tushar Das"`. A **parent** is never
sent other children's names: for them students are always counted
(`"2 students"`). Show the label as sent; do not build your own from
`audience`.

**Parents read notices.** The parent role now has `notices.view` by default.
A parent's `/notices`, `/notices/upcoming` and dashboard `notices` / `events`
hold only `CUSTOM` notices addressed to them — their role, or one of their
children. A parent never sees an `ALL`, `TEACHING`, `OFFICE` or `HEADS`
notice, and `/notices/{id}` for one answers `domain_refusal`. Publishing a
notice for a child rings the bell of each parent login of that child's family
(`notice.published`).

**Read only, on purpose.** There is no endpoint that writes a notice: writing
one is a considered act — audience, dates, wording — done at a desk, and a
phone that could publish to the whole staff is a phone that will.

A notice that exists but is not this reader's — a draft, an expired one, or one
for a different audience — comes back as `domain_refusal`, not `404`. It does
exist; you are simply not its audience.

### Homework `[homework.view]`

A teacher sets homework to **one class-section she teaches** — the class
teacher any subject of her own section, a subject teacher only the subject
she teaches there; a parent reads
the homework of the section each of their children sits in this session.
Once a child has done it and handed it in at school, the parent **marks it
done**, and the teacher who set it gets a notification (see *Done* below).

| | |
|---|---|
| `GET /homework/form` | what the screen is drawn with: `can_assign`, the `classes` this person may set homework to, a parent's `children`, and the file limits |
| `GET /homework` | this person's homework, newest first. `?class_id=` · `?section_id=` · `?subject_id=` · `?student_id=` · `?search=` (title) · `?pending=1` · `?page=` · `?per_page=` (default 20, max 50) |
| `GET /homework/{id}` | one piece of homework |
| `POST /homework` `[homework.view:add]` | set homework — **multipart**, file field `attachment` |
| `POST /homework/{id}` `[homework.view:edit]` | change it — **POST, not PUT**, because the file travels as multipart and PHP does not read a multipart PUT |
| `DELETE /homework/{id}` `[homework.view:delete]` | remove it |
| `POST /homework/{id}/done` | a parent: mark it done for one child — body `{"student_id": 41}` |
| `DELETE /homework/{id}/done?student_id=` | a parent: take "done" back |
| `GET /homework/{id}/done` | staff: every child in the section, done or not |

`?pending=1` (2026-10-21) keeps only the homework still to do — due today or
later, or with no due date and set in the last 7 days. It is the very rule a
child's `pending_count` on `GET /homework/form` counts by, so
`GET /homework?pending=1&student_id=41` lists what that number counts
(`meta.total` equals it). The parent home's "Homework" card shows the
count and the first few of these. Never filter the list for "pending" on the
phone.

Lists are paginated: `data`, `links`, `meta` (`current_page`, `last_page`,
`per_page`, `total`).

```json
GET /homework/form            (a teacher)
{
  "data": {
    "can_assign": true,
    "classes": [
      { "id": 6, "name": "Class VI", "code": "VI",
        "sections": [{ "id": 1, "name": "A",
                       "subjects": [{ "id": 4, "name": "Mathematics" }],
                       "subject_required": false }],
        "subjects": [{ "id": 4, "name": "Mathematics" }] }
    ],
    "children": [],
    "max_attachment_kb": 10240,
    "attachment_types": ["pdf", "doc", "docx"]
  }
}
```

For a parent `can_assign` is `false`, `classes` is `[]`, and `children` is the
child list — `[{id, name, class, section, roll_no, photo_url, school_class_id, section_id, homework_count, pending_count}]`,
only children enrolled in a section this session. `roll_no` is null until the
school numbers the section; `photo_url` is `GET /students/{id}/photo` (send the
bearer token) or null when no photograph was uploaded — draw the initial then.
`homework_count` is every piece set to the child's section this session;
`pending_count` the ones still to do — due today or later, or with no due date
and set in the last 7 days. Show the indicator from these; do not count on the
phone. Pass a child's `id` as
`?student_id=` to see that one child's homework.

`can_assign` is `true` only for staff whose token holds `homework.view:add`
**and** who teach at least one section. Show the Assign button on it; do not
work it out from the role. The `classes` are the only class-sections this
person may set homework to — never offer another.

Each section carries its own `subjects`: the ones this person may set there.
For the section she is class teacher of that is every homework subject of the
class; where she is only a subject teacher, just her subject. **Offer the
chosen section's `subjects`**, not the class's — the class's `subjects` is all
of its sections' together. When `subject_required` is `true` (a section
where she is only a subject teacher) she must send a `subject_id` from that
list — no subject, or another, is `422` on `subject_id`; offer no "No subject"
choice there. Only where it is `false` (her own class) may it be left out. `GET /homework` gives a subject teacher only her own
subject's homework, and `can_edit`/`can_delete` follow the same rule.

```json
GET /homework/12
{
  "data": {
    "id": 12,
    "title": "Fractions worksheet",
    "description": "Do all of page 42.",
    "class": { "id": 6, "name": "Class VI", "code": "VI" },
    "section": { "id": 1, "name": "A" },
    "class_label": "VI / A",
    "subject": { "id": 4, "name": "Mathematics" },
    "assigned_on": "2026-09-26",
    "due_on": "2026-09-30",
    "due_in_days": 4,
    "due_label": "Due 30/09/2026",
    "link_url": "https://youtube.com/watch?v=abc",
    "attachment": {
      "name": "fractions.pdf",
      "mime": "application/pdf",
      "bytes": 245760,
      "label": "PDF · 240 KB",
      "url": "https://…/homework-files/12?expires=…&signature=…"
    },
    "set_by": "Asha Rao", "set_by_photo_url": null,
    "can_edit": true,
    "can_delete": true,
    "created_at": "2026-09-26T04:30:00+00:00"
  }
}
```

- `subject`, `due_on`, `link_url`, `attachment`, `description` and `set_by`
  may be `null`. A homework with no subject is for the class as a whole.
- `due_in_days` and `due_label` (2026-10-21) are counted from the **server's**
  today: `due_in_days` is 0 on the due day, 1 tomorrow, negative once past;
  `due_label` words it — "Due today", "Due tomorrow", "Due 30/09/2026", "Was due
  20/09/2026". Both are
  `null` when no due date is set. Show `due_label` as it is; never compare
  `due_on` with the phone's clock.
- **`attachment.url` lives for thirty minutes.** Open it in the phone's
  browser — it needs no token, the signature is the permission. Do not keep
  it: fetch the homework again for a fresh one. An address without its
  signature, or past its time, is `403`; removed homework's file is `404`.
- `can_edit` / `can_delete` are the server's answer (the token's action and
  whether this person teaches that section). Show the buttons on them.

Every homework also carries "done" fields:

```json
  (a parent, GET /homework?student_id=41)
    "completion": { "done": true, "marked_at": "2026-09-26T09:02:00+00:00", "marked_by": "Subodh Das" },
    "can_mark_done": true,

  (staff)
    "completion": null,
    "can_mark_done": false,
    "done_count": 3,
    "students_count": 30,
```

- `completion` is **one child's** answer, and is there only when the request
  names the child: `?student_id=` on `GET /homework` or `GET /homework/{id}`,
  or the `student_id` of the done endpoints. Otherwise it is `null`. Not done
  is `{"done": false, "marked_at": null, "marked_by": null}`. A parent asking
  about a child who is not theirs gets `null` — never a classmate's answer.
- `can_mark_done` is `true` for a parent with a child in that homework's
  section (that child, when `student_id` is sent). Show the button on it; it
  is always `false` for staff.
- `done_count` / `students_count` are **staff only** — the keys are absent for
  a parent. `students_count` is the children enrolled in that section now;
  `done_count` how many of *them* are marked done ("3 / 30"). A child who
  moves section takes their mark along, so `done_count` never exceeds
  `students_count`.

#### Done

A parent marks homework done **for one child**, once the child has done it
and handed it in at school. Only a parent, only for their own child, and only
homework set to the section that child sits in this session.

- `POST /homework/{id}/done` with `{"student_id": 41}` is **200**:
  `{"message": "Marked as done.", "data": {…the homework, with completion for that child…}}`.
  **Marking again is harmless**: the same 200, the first `marked_at` stands,
  and the teacher is not told twice.
- `DELETE /homework/{id}/done?student_id=41` is **200**:
  `{"message": "Marked as not done.", "data": {…completion.done false…}}`.
  Undo tells nobody; the teacher's earlier notification stays. Marked again
  after an undo, the teacher is told again.
- On the first mark the teacher who **set** the homework gets a notification
  (`kind: "homework.done"`, see *Notifications*) — unless their login has been
  blocked.

```json
GET /homework/12/done        (staff who can see that homework)
{
  "data": [
    { "student_id": 44, "name": "Anil Sen", "roll_no": "2", "done": false, "marked_at": null, "marked_by": null },
    { "student_id": 41, "name": "Tushar Das", "roll_no": "7", "done": true,
      "marked_at": "2026-09-26T09:02:00+00:00", "marked_by": "Subodh Das" }
  ],
  "meta": { "done": 1, "total": 2 }
}
```

Sorted by roll number as a person reads it (2 before 10), children without one
last, then by name. `roll_no` is a string or null. Not paginated — one section.

Errors on the done endpoints:

| | |
|---|---|
| `422 validation_failed`, `errors.student_id` | `student_id` missing or not a number |
| `422 domain_refusal`, `errors.student_id` | "That child is not on the school’s roll." · "You can mark homework done only for your own child." · "This homework was not set to Tushar Das’s class." |
| `422 domain_refusal` | staff trying to mark ("Homework is marked done by the child’s parent."); a parent asking for the section list ("Only the school sees the whole class’s list."); a teacher asking for the list of a section she does not teach ("This homework was set to a class you do not teach.") |
| `403 missing_ability` | the token lacks `homework.view` |
| `404 not_found` | no such homework, or it was removed |

#### Setting and changing `[homework.view:add]` / `[homework.view:edit]`

Send `multipart/form-data`:

| field | |
|---|---|
| `school_class_id`, `section_id` | required when setting. Two separate choices, from `/homework/form` |
| `title` | required, up to 160 characters |
| `subject_id` | optional; one of that class's `subjects` |
| `description` | optional |
| `assigned_on` | `YYYY-MM-DD`; today when left out |
| `due_on` | `YYYY-MM-DD`, optional; not before `assigned_on` |
| `link_url` | optional; `https://` is added when the scheme is missing |
| `attachment` | optional file: **PDF, DOC or DOCX**, at most 10 MB. The type is checked from the file's contents, not its name |
| `remove_attachment` | change only: `1` takes the file off |

- `POST /homework` is **201** with `{"message": "Homework set.", "data": {…}}`.
- `POST /homework/{id}` is **200** with `{"message": "Homework saved.", "data": {…}}`.
  **Only the fields you send change**: send just `title` and the rest stays
  as it was. Send a field empty to clear it. A new `attachment` replaces the
  old file.
- `DELETE /homework/{id}` is **200** with `{"message": "Homework removed."}`.
  The homework disappears from every list and its address becomes `404`.

Errors:

| | |
|---|---|
| `422 domain_refusal`, `errors.section_id` | "You can set homework only to a class you teach." — or the section is not in that class |
| `422 domain_refusal`, `errors.school_class_id` / `errors.title` / `errors.due_on` / `errors.link_url` / `errors.subject_id` | the field named, in the screen's own words ("Choose the class.", "Homework needs a title.", "Homework cannot be due before the day it is set.") |
| `422 domain_refusal`, `errors.attachment` | "Attach a PDF or a Word file." |
| `422 validation_failed`, `errors.attachment` | the file is over 10 MB |
| `422 domain_refusal` | changing or removing homework set to a section you do not teach; a parent trying to set homework ("Homework is set by the teachers."); `GET /homework/{id}` for homework not set for you — it exists, you are not who it was set for |
| `403 missing_ability` | the token lacks `homework.view`, or the `:add` / `:edit` / `:delete` action |
| `404 not_found` | no such homework, or it was removed |

### Notifications `[anyone signed in]`

This person's own notifications — the same rows as the bell on the website,
so one read on the phone is read on the web too. No ability: every signed-in
token may read its own inbox, and only its own.

**Work given to this person is left out** (2026-12-14): the four kinds
`admissions.enquiries.assigned`, `admissions.enquiries.due`,
`complaint.assigned` and `appointment.meeting` are not in `data`, `total` or
`unread` here — the app shows that work on its **Assigned** screen
(`GET /assigned`, below), and opening it (`POST /assigned/seen`) marks those four kinds read. The web
bell still shows them.

**Each view its own list** (2026-12-14): every row's `data` carries
`for: "parent"` or `for: "staff"` — who it was sent to the person as. For a
login with `can_switch: true` the list follows the view it is asked in
(`X-View`, see [Auth](#staff--parent-view--x-view-2026-12-14)): the Parent
view lists only `for: "parent"` rows; the Staff view lists `for: "staff"` and
rows with no `for` (sent before 2026-12-14). `total`, `unread` and
`read-all` follow the same filter. Every other login (a plain parent, staff
not linked) sees all its rows, as before. Treat a missing or unknown `for`
as `"staff"`.

| | |
|---|---|
| `GET /notifications?page=` | newest first, 20 a page (`?per_page=` up to 50) |
| `POST /notifications/{id}/read` | mark one read — `{"message": "Marked as read."}` |
| `POST /notifications/read-all` | mark every unread one in this list read — `{"message": "Marked 3 notifications read."}` (the four Assigned kinds stay unread until `POST /assigned/seen`) |

```json
GET /notifications
{
  "data": [
    {
      "id": "9d3c1f7e-…",
      "kind": "homework.done",
      "icon": "check",
      "title": "Homework done: Fractions worksheet",
      "body": "Tushar Das · Class VI / A · Roll 7 — marked done by Subodh Das on 26/09/2026, 14:32",
      "data": {
        "kind": "homework.done", "icon": "check", "accent": "success",
        "title": "Homework done: Fractions worksheet",
        "body": "Tushar Das · Class VI / A · Roll 7 — marked done by Subodh Das on 26/09/2026, 14:32",
        "url": "/homework?homework=12",
        "homework_id": 12, "student_id": 41, "student_name": "Tushar Das",
        "class_label": "Class VI / A", "roll_no": "7", "parent_name": "Subodh Das",
        "marked_at": "2026-09-26T09:02:00+00:00"
      },
      "read_at": null,
      "created_at": "2026-09-26T09:02:00+00:00"
    }
  ],
  "meta": {
    "current_page": 1, "last_page": 1, "per_page": 20, "total": 1, "unread": 1
  }
}
```

- `data.for` — `"parent"` or `"staff"`, as above. **Every push carries the
  same `for` in its FCM `data`** (attendance, chat, gallery and every bell
  row's push alike), e.g.
  `{"type": "attendance", "route": "…", "id": "412", "for": "parent"}`. On
  tap, a login with `can_switch: true` switches to that view before opening
  `route`. Missing or unknown → `"staff"`. Pushes to a parent name their
  child where the words are about one child ("Riya: New homework",
  "Kabir: New notice" for a notice to the child's class).
- `kind` says what it is about; branch on it, not on the title. Kinds today:
  `homework.done`, `homework.set`, `leave.applied`, `leave.decided`,
  `library.reminder`, `notice.published`, `todo.assigned`, `todo.status`,
  `appointment.requested`, `appointment.cancelled`, `appointment.confirmed`,
  `appointment.rescheduled`, `appointment.declined`, `appointment.reminder`
  (see *Appointments*), `admit_card` (see *Admit cards*), `elibrary.added`
  (see *Smart class / E-library*), and the store's (owner,
  2026-12-13 — each to the people who can act, never to whoever caused it;
  every push has `route: "/home"`, where the `store_waiting` card lists it;
  open the item on `GET /inventory/approvals` by `extra.kind` + `id`):
  `inventory.order.waiting` (an order to a shop waits to be passed — to
  holders of `inventory.approve`; `purchase_order_id`;
  push `type: "inventory.order.waiting"`, `id` the order, `extra.kind: "order"`),
  `inventory.request.asked` (somebody asked the store for items — to holders
  of `inventory.entry`; `stock_request_id`, `needed_by` (`Y-m-d` or null);
  push `type: "inventory.request.asked"`, `id` the request, `extra.kind: "request"`) and
  `inventory.approval.waiting` (a damaged or lost entry above the limit, or a
  stock count, waits to be passed — to holders of `inventory.approve`; `what`
  is `writeoff` (with `stock_entry_id`) or `count` (with `stock_count_id`);
  push `type: "inventory.approval.waiting"`, `id` the entry or count,
  `extra.kind` `write_off` / `count` and `extra.what` `writeoff` / `count`; open any of the three on *Store approvals*).
  The asker hears back with `inventory.request` (the store gave, part gave
  or refused — `stock_request_id`; the refusal's reason is in `body`); its
  push is `type: "inventory.request.decided"`, `id` the request,
  `route: "/my-asks"` (the app's *Ask the store*, `GET /inventory/my-asks`). An unknown kind still has
  `title` and `body` — show those.
- `data` is the whole payload as written, and differs by kind. For
  `homework.set` (new homework, to every parent login of the children in its
  section, only when it is first set - never on a change): `homework_id`
  (open `GET /homework/{id}`); the push beside it has `route: "/more/homework"`,
  `type: "homework.set"`, `id` the homework. For
  `homework.done`: `homework_id` (open `GET /homework/{id}`), `student_id`,
  `student_name`, `class_label`, `roll_no` (string or null — the body leaves
  "Roll" out then), `parent_name`, `marked_at` (ISO 8601, UTC). The time in
  `body` is already on the school's clock (IST).
- For `library.reminder` (see *Library* below): `library_issue_id`,
  `library_id`, `student_id` (null when the book is a member of staff's own),
  `book` (the title), `accession_no` (the book number), `due_on` (`Y-m-d`),
  `days_late` (whole days past `due_on` when it was sent) and `on` (`Y-m-d`,
  the day it was sent).
- For `elibrary.added` (new PDFs in the E-library, to everybody who may open
  them, never the uploader; one notification per upload place, however many
  PDFs): `shelf` (`class` or `general` — note: `shelf`, not `kind`, which is
  always `elibrary.added`), `subject_id`, `class_id`, `chapter_id`,
  `topic_id` (each may be `null`: a general subject has no class; a PDF on a
  general subject itself has no chapter; a PDF on a chapter has no topic),
  `count`, plus `title`, `body`, `url`, `icon`, `accent` as every kind.
  `body` is "5 new PDFs in …", or for a flip book "New flip book in …: title"
  / "3 new flip books in …" (2026-11-20 wording).
  `class_id` is an **E-library class** id (the `id` in the E-library
  picker), the same for every reader — there is no `child_id`. The push
  beside it has `type: "elibrary.added"`, `route: "/smart-class/elibrary"`,
  `id` the subject id, and `extra` = `{ kind: "class"|"general", subject_id,
  class_id, chapter_id, topic_id, count }` with the `null` ids left out. Open
  the topic (`GET /elibrary/topics/{topic_id}/documents`), else the chapter
  (`GET /elibrary/chapters/{chapter_id}/documents`), else the subject — a
  class subject's chapters, a general subject's chapters and own PDFs.
- `data.url` is the **website** address the bell opens; the app should route
  on `kind` and the ids instead.
- `meta.unread` is the badge count, across every page.
- Another person's notification id is `404`, the same as one that never
  existed.

### Assigned `[any staff signed in]`

The app's **Assigned** screen (2026-12-14): the front-office work given to
this member of staff, in three tabs. No ability — like the inbox, it is
theirs by being signed in. A parent's token gets `403`; a login without a
staff record (`staff.user_id`) gets three empty lists.

| | |
|---|---|
| `GET /assigned` | all three lists and their counts; `?tab=enquiries\|appointments\|complaints` is accepted and ignored (always all three). Marks nothing read — the Home tile reads it every minute |
| `POST /assigned/seen` | the screen was opened: this person's unread notifications of the four Assigned kinds are marked read — `{"message": "Marked as read."}` |
| `GET /assigned/enquiries/{id}` and five more | one item given to them, and its action — see *One item and its action* below |

- **enquiries** — admission enquiries where they are "Followed up by", still
  open (`NEW`, `FOLLOW_UP`, `REGISTRATION`), any session. Missed follow ups
  first, then today's, then later ones; no date last.
- **appointments** — parent appointments where they are "Who will meet",
  `waiting` or `confirmed`, for today or later, by day then time (a
  waiting one without a fixed time comes after the timed ones of its day).
- **complaints** — complaints given to them, `OPEN` or `IN_PROGRESS`,
  newest first.

```json
GET /assigned
{
  "data": {
    "enquiries": [
      {"id": 5, "child_name": "Aarav Sharma", "guardian_name": "Rakesh Sharma", "mobile": "9810012345",
       "class_name": "Class 6", "status": "FOLLOW_UP", "status_label": "Follow up",
       "enquired_on": "2026-12-10", "next_follow_up_on": "2026-12-14", "due": "today",
       "last_talk_on": "2026-12-12", "note": "Asked about the bus"}
    ],
    "appointments": [
      {"id": 9, "parent_name": "Sunita Das", "student_name": "Meera Das", "class_label": "Class 4 / A",
       "date": "2026-12-15", "time": "10:30", "status": "confirmed", "status_label": "Confirmed",
       "purpose": "Fees", "is_today": false}
    ],
    "complaints": [
      {"id": 3, "complainant_name": "Ravi Kumar", "type_label": "Transport", "status": "OPEN",
       "status_label": "Open", "complained_on": "2026-12-13", "description": "Bus came late…"}
    ]
  },
  "meta": {"counts": {"enquiries": 1, "appointments": 1, "complaints": 1}, "total": 3}
}
```

- Dates are `Y-m-d`; `time` is `"HH:MM"` (24 hours) or `null`.
- May be `null`: `class_name`, `next_follow_up_on`, `last_talk_on`, `note`,
  `parent_name`, `student_name`, `class_label`, `time`, `purpose`,
  `type_label`.
- `due` — `"today"` (next follow up is today), `"late"` (before today) or
  `null`.
- `note` — what was said at the latest talk (follow up), else the note
  written on the enquiry; at most 300 characters.
- `parent_name` — the parent the appointment is for, else the login that
  asked. `purpose` — the reason written on the appointment, at most 300
  characters. `time` is `null` while the appointment is `waiting` (the parent
  picked only a slot) — the day is then the day asked.
- `description` — what the complaint says, at most 300 characters.
- `status_label` / `type_label` are the server's words; type comes from the
  school's complaint types list.
- **Only `POST /assigned/seen` marks read** this person's unread
  notifications of the four Assigned kinds (see *Notifications*); the app
  sends it when the screen opens, never from the Home tile's refresh.

**One item and its action** (2026-12-14). Six more calls, for the item a
row opens:

| | |
|---|---|
| `GET /assigned/enquiries/{id}` | one enquiry, its talks and the follow up choices |
| `POST /assigned/enquiries/{id}/follow-ups` | write a follow up — answers `200` with the same body as the `GET`, fresh |
| `GET /assigned/appointments/{id}` | one parent meeting |
| `POST /assigned/appointments/{id}/done` | the meeting happened — answers `200` with the same body as the `GET`, fresh |
| `GET /assigned/complaints/{id}` | one complaint, its history and the statuses this person may choose |
| `POST /assigned/complaints/{id}/updates` | a note and/or a new status — answers `200` with the same body as the `GET`, fresh |

- **Only their own item.** The enquiry's "Followed up by", the
  appointment's "Who will meet" or the complaint's "Given to" must be this
  login's staff record — anything else is `404`, the same as an id that
  never existed (also for the admin, and for a login without a staff
  record). The item is found in any status, so a closed one still opens.
- **No module permission is needed** — being given the work is the
  permission. A parent's token, or a member of staff in parent view
  (`X-View: parent`), gets `403`.
- Wrong input is the usual `422` with `errors.<field>`; a refusal by the
  school's rules (`"This child is already admitted…"`, `"Somebody else
  changed this complaint just now…"`) is the usual `422` with `message`.
- After an action the item may leave the open list of `GET /assigned`
  (rejected, done, solved or closed) — the app refreshes the list.
- Each `data` object has **every key of the list row** of its type, with the
  same values, plus the keys below. Dates `Y-m-d`.

```json
GET /assigned/enquiries/5
{
  "data": {
    "id": 5, "child_name": "Aarav Sharma", "guardian_name": "Rakesh Sharma", "mobile": "9810012345",
    "class_name": "Class 6", "status": "FOLLOW_UP", "status_label": "Follow up",
    "enquired_on": "2026-12-10", "next_follow_up_on": "2026-12-14", "due": "today",
    "last_talk_on": "2026-12-12", "note": "Called the father",
    "email": null, "address": null, "children_count": 1,
    "source_label": "Newspaper", "reference_label": null,
    "follow_ups": [
      {"id": 1, "followed_on": "2026-12-12", "mode_label": "Phone call", "note": "Called the father",
       "status_from_label": "New", "status_to_label": "Follow up", "next_follow_up_on": "2026-12-14", "by": "Asha Rao"}
    ],
    "can_follow_up": true
  },
  "options": {
    "modes": [{"code": "PHONE", "label": "Phone call"}],
    "statuses": [{"code": "FOLLOW_UP", "label": "Follow up"}, {"code": "REGISTRATION", "label": "Registered"},
                 {"code": "REJECTED", "label": "Not joining"}],
    "reject_reasons": [{"code": "FEES_HIGH", "label": "Fees too high", "needs_note": false},
                       {"code": "OTHER", "label": "Other", "needs_note": true}]
  }
}
```

- `follow_ups` newest first. May be `null` in a follow up: `followed_on`,
  `mode_label`, `status_from_label`, `status_to_label` (no status change),
  `next_follow_up_on`, `by`.
- `can_follow_up` is `false` once the enquiry is `ADMISSION` (a follow up is
  then refused). A `REJECTED` enquiry can still be followed up.
- `options.modes` and `options.reject_reasons` are the school's own lists
  (active values, in order); `needs_note` is `true` for a reason that works
  as "Other" — `reject_note` is then required. `options.statuses` are the
  statuses staff may choose (`ADMISSION` never is).

`POST /assigned/enquiries/{id}/follow-ups` — the same rules as the
Enquiries page:

```json
{"followed_on": "2026-12-14", "mode_code": "PHONE", "note": "Called the father",
 "status": "FOLLOW_UP", "next_follow_up_on": "2026-12-18",
 "reject_reason_code": null, "reject_note": null}
```

- Required: `followed_on` (today or before) and `note` (`"Write what was
  said."`, at most 1000 characters). Optional: `mode_code`, `status`,
  `next_follow_up_on` (not before `followed_on`).
- Without `status`, the first talk on a `NEW` enquiry makes it
  `FOLLOW_UP`; otherwise the status stays.
- `status: "REJECTED"` needs `reject_reason_code` (`errors.reject_reason_code`),
  and `reject_note` when that reason's `needs_note` is `true`
  (`errors.reject_note`). A rejected enquiry has no next follow up date; the
  reason is added to the talk's note ("… — Reason: Fees too high").

```json
GET /assigned/appointments/9
{
  "data": {
    "id": 9, "parent_name": "Sunita Das", "student_name": "Meera Das", "class_label": "Class 4 / A",
    "date": "2026-12-15", "time": "10:30", "status": "confirmed", "status_label": "Confirmed",
    "purpose": "Fees", "is_today": false,
    "parent_mobile": "9810012345", "reason": "Fees, and the school bus", "admission_no": "A-12",
    "desk_note": null, "can_mark_done": false
  }
}
```

- `reason` is the whole reason (the list's `purpose` is cut at 300
  characters). `desk_note` is the note the desk wrote to the parent when it
  confirmed or moved the meeting. May be `null`: `parent_mobile`, `reason`,
  `admission_no`, `desk_note`.
- `can_mark_done` — `true` when the appointment is `confirmed` and its day
  is today or before (the desk's own rule for marking met).

`POST /assigned/appointments/{id}/done` — body `{"note": "Talked about the
bus."}` (`note` optional, at most 2000 characters, kept in the
appointment's history). The member of staff who meets the parent may mark
it done without the desk's Appointments permission. Only "done": "did not
come" and the visitor book stay on the desk's screen. Refused (`422`,
`errors.status`) when it is still waiting (`"Confirm a time before marking
it done."`), before its day (`"This appointment is on 15/12/2026. Mark it on
that day or after."`), or when it is no longer confirmed (`"Already marked
done by Tara K."`).

```json
GET /assigned/complaints/3
{
  "data": {
    "id": 3, "complainant_name": "Ravi Kumar", "type_label": "Transport", "status": "OPEN",
    "status_label": "Open", "complained_on": "2026-12-13",
    "description": "<the whole complaint>",
    "complainant_mobile": null, "source_label": "Phone",
    "updates": [
      {"id": 4, "at": "2026-12-13 10:30", "by": "Rina Pal", "note": "Given to Asha Rao.",
       "status_from_label": "Open", "status_to_label": "Open"}
    ],
    "can_update": true, "can_resolve": true
  },
  "options": {"statuses": [{"code": "IN_PROGRESS", "label": "Being worked on"},
                           {"code": "RESOLVED", "label": "Solved"}, {"code": "CLOSED", "label": "Closed"}]}
}
```

- Here `description` is the whole complaint (the list's is cut at 300
  characters). `updates` newest first; `at` is `"Y-m-d H:i"` (India time).
  May be `null`: `complainant_mobile`, `source_label`, and in an update
  `by`, `note`, `status_from_label`.
- `options.statuses` — the statuses this person may move it to now (never
  the current one). The person it is given to may update and resolve, so
  normally every other status is listed.

`POST /assigned/complaints/{id}/updates`:

```json
{"note": "Spoke to the driver.", "status": "IN_PROGRESS", "resolution": null, "seen_status": "OPEN"}
```

- `seen_status` (required) is the status the screen showed. When somebody
  changed the complaint meanwhile: `422` with `message` "Somebody else
  changed this complaint just now. It is now Being worked on. Look again
  before you save."
- `status` empty or the same as now = a note alone, which then needs a
  `note` (`errors.note`).
- `RESOLVED` needs `resolution`, what was done (`errors.resolution`); it
  becomes the update's note. `CLOSED` (without a fix) needs a `note`
  (`errors.note`). Moving back from solved / closed opens it again.

**The pushes.** Four kinds of push go to the one member of staff the work is
given to (never to whoever gave it to themselves), all with
`route: "/assigned"` and `extra.tab` naming the tab to open:

| `type` | when | `id` | `extra.tab` |
|---|---|---|---|
| `admissions.enquiries.assigned` | an enquiry is given to them under "Followed up by" | the enquiry | `enquiries` |
| `admissions.enquiries.due` | the morning "N follow ups today" reminder (`extra.staff_id`, `today`, `late`) | — | `enquiries` |
| `complaint.assigned` | a complaint is given to them | the complaint | `complaints` |
| `appointment.meeting` | named under "Who will meet", or their meeting's day or time moved | the appointment | `appointments` |

The bell rows of these kinds keep `data.url` pointing at the website's own
module pages (Enquiries, Complaints, Appointments, or the dashboard).

### Exams `[exams.view]`

| | |
|---|---|
| `GET /exams` | this session's exams that **have their subjects set**, soonest first |
| `GET /exams/{id}/date-sheet?class=VIII` | one class's subjects, in marksheet order |

There is no date sheet to put out any more (2026-09-23): an exam appears as
soon as it has subjects, and one still without any does not. Setting exams up
has no endpoint — it is done at a desk.

Exams are no longer dated: `starts_on` / `ends_on` on an exam, and `on`,
`starts_at`, `ends_at` on a paper, are `null` unless a paper was dated before
the change. Do not sort or group by them; the papers come in marksheet order.

A paper's `subject` carries `result_as` — `MARKS` (marks, shown as marks),
`GRADE` (a grade picked, no marks), `MARKS_TO_GRADE` (marks, shown as the grade
they reach) or `MARKS_OR_GRADE` (marks or a grade per student; marks shown
as the grade they reach when the scale has percentages, else as marks) — and `either`: `true` for `MARKS_TO_GRADE` and `MARKS_OR_GRADE`, whose
students may each be given a grade instead of marks (see
[Marks entry](#marks-entry-exammarksregister)).

Each paper carries `on`, `starts_at`, `ends_at` (usually `null`, see above), and `marks` —
`{parts: [{title, source, max}], total, pass}` for a marked subject, **null for a
graded one** (never a block of zeros). `parts` is the class's marks distribution
("Periodic test 10, Notebook 5, Subject enrichment 5, Term exam 80") with this
subject's own numbers where it differs; a part the subject does not have is left
out. `source` is `WRITTEN`, `PRACTICAL`, `INTERNAL` or `CARRIED`. `pass` is the pass
marks for this subject - the subject's own theory and practical pass marks added up, as set on
Settings → Subjects (a number, not a percentage; since 2026-09-30 an exam no longer sets its own), or `null` when none is set or the subject decides no pass; do not
compute it in the client.

A subject (`GET /students/{id}/subjects`) carries `decides_pass` in place of the
old `pass_percent` / `practical_pass_percent`, which are gone (2026-09-23).

A class that does not sit the exam is `domain_refusal` — not an empty list,
which would read as "no exams". An exam with no subjects for the class yet is
an empty `papers` list.

### Admit cards — a parent's children `[admit-cards.child]`

A child's admit card for an exam, **once the office shows it to the child's
class** on Examination → Admit cards (2026-11-12). The office shows and hides
an exam's cards one class at a time (or for every class at once); until then
there is nothing to list. The card is the very card the school prints — the
same lines, and `pdf_url` opens the same PDF.

| | |
|---|---|
| `GET /admit-cards?student_id=41` | every card shown for this child this session, **the latest shown first**; `{"data": []}` when none is shown yet |
| `GET /admit-cards/{exam_id}?student_id=41` | one card — `404` while it is not shown |

**Which papers (2026-12-02):** `papers` and the PDF list only the subjects ticked
in the exam schedules saved for the child's section, less the optional subjects
the child does not take. Several saved schedules for the child are put together
on the one card; with none saved, every subject is listed. The shape is unchanged.

**Who may call:** a parent's token with `admit-cards.child` (parents have it by
default; a role without it is `403 missing_ability`). `student_id` is required
(`422` without it) and must be one of the parent's own children — any other
student, an exam not shown to the child's class, a card hidden again, or an
exam that does not exist are all the same `404`. Staff do not use these: they
print cards on the website.

```json
GET /admit-cards?student_id=41
{
  "data": [
    {
      "exam": { "id": 3, "name": "Half yearly" },
      "session": "2026-27",
      "released_at": "2026-11-12T14:30:00+05:30",
      "student": { "id": 41, "name": "Aarav Rao", "admission_no": "A-1021", "is_rte": false },
      "class_label": "IV / Diamond",
      "roll_no": "12",
      "father_name": "Mohan Rao",
      "mother_name": null,
      "dob": "2016-05-04",
      "photo_url": "https://school.example/api/v1/students/41/photo",
      "papers": [
        {
          "subject": "English", "code": "ENG",
          "exam_on": "2026-12-02", "exam_on_label": "Wed, 02/12/2026",
          "starts_at": "09:00", "ends_at": "12:00", "time_label": "9:00 am – 12:00 pm",
          "room": "Room 4"
        },
        {
          "subject": "Science", "code": "SCI",
          "exam_on": null, "exam_on_label": null,
          "starts_at": null, "ends_at": null, "time_label": null,
          "room": null
        }
      ],
      "pdf_url": "https://school.example/admit-card-files/3/41?expires=…&user=88&signature=…"
    }
  ]
}
```

- `papers` come in the order the card prints them (marksheet order) — every
  subject of the class in the exam, as on the printed card. A date, time or
  room the school has not set yet is `null`; show the line with a dash, as the
  printed card leaves it blank.
- `exam_on` is `Y-m-d`; `starts_at` / `ends_at` are `HH:MM` (24 h).
  `exam_on_label` and `time_label` are ready to show.
- `roll_no` is a string, or `null` when the child has none yet. `class_label`
  is class code / section (just the class code when it runs no sections).
- `father_name`, `mother_name`, `dob` (`Y-m-d`) and `photo_url` are what the
  printed card shows; `photo_url` is `GET /students/{id}/photo` with the token
  (`null` when no photograph — the printed card has an empty photo box).
  `student.is_rte` is the RTE badge beside the name.
- `released_at` is when the office showed it (ISO 8601, IST).
- `pdf_url` is a **signed address, good for 30 minutes**, for the one-page PDF
  of this card — open it in the phone's browser or download it; it needs no
  token. Read the list again for a fresh one. Once the office hides the card
  again the address answers `404`; after 30 minutes, `403`.

**Notification:** when the office shows an exam's cards to a class, every
parent login of every child in it gets one notification **per child** —
`kind: "admit_card"`, title "Admit card ready", body "Half yearly admit card
for Aarav Rao is ready. Open the app to see it.", and `data.exam_id`,
`data.student_id` (`data.url` is `null`). Showing, hiding and showing again
does not send it twice. The push beside it:

```json
{
  "notification": { "title": "Admit card ready", "body": "Half yearly admit card for Aarav is ready. Open the app to see it." },
  "data": { "type": "admit_card", "route": "/more/admit-card", "id": "3", "exam_id": "3", "student_id": "41" }
}
```

Every `data` value is a string (FCM). On tap, open
`GET /admit-cards/{exam_id}?student_id={student_id}`; if it is `404` (hidden
since), open the child's list.

**Abilities:** `admit-cards.child` — "Admit cards of my children", in the
"Parents' mobile app" box on Settings → Permissions; it travels in the
parent's token like the other `*.child` screens (phones already signed in
were given it). `exams.admit-cards.release` — "Show admit cards to parents" —
is staff-only and website-only (admin, principal and vice principal by
default); there is no API to show or hide.

### Marks entry `[exam.marks.register]`

Since 2026-11-07 these ask for `exam.marks.register` (and `:edit` to save or
submit) — the "Marks register" tick on Settings → Permissions. Marks entry's
own `exam.marks.enter` is hidden there, so it could not be switched off.

| | |
|---|---|
| `GET /marks/classes` | the Marks screen's **first** dropdown (2026-12-09, Class → Section → Stream → Exam → Marks of): every class this person has a subject in, in any exam of the list, in school order, with its running sections. `{"data":[{"code":"VII","name":"Class VII","sections":[{"name":null}]},{"code":"VIII","name":"Class VIII","sections":[{"name":"A"},{"name":"B"}]}]}` — `name: null` is "Whole class" (students with no section). The section is always picked by hand, never auto-picked |
| `GET /marks/streams?class=XI[&section=A \| &whole_class=1]` | the Stream dropdown, after Section (2026-12-09): the streams the class's (or section's) active students are on, by name — `{"data":[{"id":12,"name":"Science"}]}`; `[]` for a class without streams (hide the dropdown). `class` missing → `422` (`errors.class`); unknown class or section → `404` |
| `GET /marks/exams` | the Marks screen's exam picker (2026-12-09): only the exams this person has **at least one list** in — a class, section and subject they teach, or a section they are class teacher of (the same rule as `/marks/sheets`); every exam with subjects for `exam.marks.all`. Same shape as `GET /exams`, newest first as on Examination → Marks entry. **With `class=VIII`** (2026-12-09) — and optionally `section=A` or `whole_class=1`, and `stream=12` — only the exams of that class this person has a subject in, for that section, and with a paper in a subject the stream takes; same shape. Unknown class or section → `404`; a `stream` that is not a number → `422` |
| `GET /marks/parts?exam=3&class=VIII` | the "Marks of" dropdown, as on Examination → Marks register (2026-12-09): the parts the class is marked in — `id`, `title`, `marks`, `carried` (worked out from earlier tests), `grades` (graded subjects' grade goes with this part; id `0` is a "Grades" part of its own when no part is typed) and `label` ("Term exam · out of 80 · with grades"). A list from `/marks/sheets` is under a part when its `parts` holds the id, or it is `graded` and the part has `grades` |
| `GET /marks/sheets?exam=3[&class=VIII][&section=A \| &whole_class=1][&stream=12]` | the subject lists this person fills in. The filters (2026-12-09, optional; none = every list as before) are the Marks screen's criteria, applied on the server: `class` (code), `section` (name) or `whole_class=1` (lists of students with no section), `stream` (lists of a subject that stream takes); unknown class or section → `404`. The lists are their own subjects and sections, or every list with `exam.marks.all` — in school order (class, then the class's Exam subjects order), each with `class` (code), `class_name` ("Class VIII", 2026-12-09), `section` (null = whole class), `graded` and `parts` (the part ids it is marked in, `[]` when graded — for the "Marks of" filter), `students`, `done`, `status` (`NOT_STARTED`, `STARTED`, `COMPLETE`, `SUBMITTED`) and `status_label` (the screen's words: "Not started", "In progress", "Ready to submit", "Submitted") |
| `GET /marks/sheet?exam=3&class=VIII&section=A&subject=ENG` | one list: `status` (`DRAFT`, `SUBMITTED`) and `status_label`, `graded`, `either`, `value_box`, `one_box`, `percent`, `hint`, `absent_code`, `grades`, `parts` (`typed: false` for a part worked out from earlier tests; `best_of`, and `tests` - the test boxes of a part whose tests are typed in it), and every student's `cells`, `carried`, `tests`, `total`, `complete`, `absent`, `below_pass`, `direct`, `grade`, `value` |
| `POST /marks/sheet` | `exam, class, section, subject, rows: {"<student id>": {"<part id>": "32.5"}}` — or, on an `either` list, `{"<student id>": {"value": "62%"}}` (the one typed box, see below) or `{"<student id>": {"grade": "A"}}`. A test box goes as `{"<part id>-<test exam id>": "7"}` (see below). Saved rows come back with `cells`, `carried`, `tests`, `total`, `complete`, `direct`, `grade`, `value` |
| `POST /marks/sheet/submit` | hand the list in; locked after this. Answers `status`, `status_label`, `submitted_at` |

**The Marks screen's order (2026-12-09)** — as Examination → Marks register:
1. Class — `GET /marks/classes`.
2. Section — from that class's `sections` (`null` = "Whole class" → `whole_class=1`). A new class always empties the section; never pick one for the user.
3. Stream — `GET /marks/streams?class=…&section=…`; shown only when it is not empty; optional ("All streams").
4. Exam — `GET /marks/exams?class=…&section=…&stream=…`; pick it for the user when there is exactly one. Keep the exam on a class, section or stream change only if it is still in the new list.
5. Marks of — `GET /marks/parts?exam=…&class=…`; pick it when there is only one.

Then `GET /marks/sheets?exam=…&class=…&section=…&stream=…` gives the lists under those criteria.

Every exam with subjects has lists — nothing is put out first. A cell is `"32"` or
`"32.5"`, `"A"` for absent (it comes back as `"AB"`), or `""` to clear it. Never
send a part with `typed: false`: it is calculated from the tests it comes from.

**Each row is saved or refused on its own.** If any row is refused, the answer
is `422 domain_refusal` with `errors` keyed `rows.<student id>.<part id>` — and
`data.saved` still lists the rows that were stored. A list someone else teaches
is `403`. A submitted list refuses changes until the principal or super admin reopens it on the
screen.

A **graded** subject's list has one part, `"grade"`: send a grade on its scale
(any case) or `"AB"`. A closed exam (Marks entry → Close marks entry) refuses
every change.

What a box takes comes with the list, so the app never assumes it.
`absent_code` (`"AB"`) is what to send for absent, in marks and grades alike.
A **graded** list (`graded: true`) has the one part
`{"id": "grade", "title": "Grade", "max": 0, "typed": true}`, and `grades`
holds the scale in force, in its order:
`[{"code": "A1", "label": "A1 · Outstanding", "remark": "Outstanding", "is_fail": false}, …]`.
Send a `code` from that list, `absent_code`, or `""`; nothing else is taken.
For a marks list `grades` is `[]`, and each part's `max` is what it is out of.

**Tests typed in a part** (2026-12-05, tests-typed-in-part-plan.md). A part
brought in from earlier tests (`source: "CARRIED"`, `typed: false`) may have
"Tests' marks are typed in this part" switched on (Exams → Marks distribution).
Its tests are then not listed on their own for that class (not in
`/exams`, not in `/marks/sheets`); their marks are typed on this list, a box
per test, and saved into the tests. Every part carries two new fields:

- `best_of` — for a `CARRIED` part, how many of its tests count (`null`: all,
  or not a carried part);
- `tests` — `[]`, except for such a part: one entry per test, in exam order:
  `{"key": "41-12", "exam_id": 12, "exam_name": "PT-1", "out_of": 10, "typed": true}`.
  `key` is `"<part id>-<test exam id>"`; `out_of` is that test's own marks for
  the subject. `typed: false` means the test has more than one part for the
  subject: its total is only shown, never sent.

Every row (and every saved row) has `tests`: `{"<key>": "7" | "6.5" | "AB" | ""}`
— the test boxes, or a `typed: false` test's total. The part itself stays
`typed: false`: its worked-out value (each test scaled to the part's `max`,
the best `best_of` averaged, two decimals, never rounded further) is in
`carried["<part id>"]`, and `total` adds it. A row on such a list is
`complete` only once that value is there.

To save a test box, send its `key` among the row's cells — any mix with the
list's own parts:
`rows: {"<student id>": {"41-12": "7", "41-13": "A", "42": "60"}}`.
A test box takes what any box takes (up to `out_of`, two decimals, `A` for
absent, `""` to clear). A box sent unchanged is left alone. A refused box
comes back in `errors` as `rows.<student id>.<key>`. The list being submitted
locks its test boxes too.

```json
"parts": [
  {"id": 42, "title": "Annual Exam", "source": "WRITTEN", "max": 80, "typed": true, "best_of": null, "tests": []},
  {"id": 41, "title": "PT", "source": "CARRIED", "max": 5, "typed": false, "best_of": 2, "tests": [
    {"key": "41-12", "exam_id": 12, "exam_name": "PT-1", "out_of": 10, "typed": true},
    {"key": "41-13", "exam_id": 13, "exam_name": "PT-2", "out_of": 80, "typed": true},
    {"key": "41-14", "exam_id": 14, "exam_name": "PT-3", "out_of": 10, "typed": true}
  ]}
],
"rows": [
  {"student": {"id": 501, "name": "Aarav Sharma", "roll_no": "1", "admission_no": "2026/001"},
   "cells": {"42": "60"}, "carried": {"41": 4}, "tests": {"41-12": "7", "41-13": "50", "41-14": "9"},
   "total": 64, "complete": true, "absent": false, "below_pass": false, "direct": false, "grade": null}
]
```

Every row also carries `grade` — the grade shown for the student, or `null`:
the grade picked on a graded or `either` list, or, for a `MARKS_TO_GRADE`
subject, the grade the student's complete marks reach. `direct` is `true` when
the grade was picked instead of marks.

#### Marks or grade (`either: true`)

A subject whose `result_as` is `MARKS_OR_GRADE` or `MARKS_TO_GRADE` takes, for
each student, **either marks or a grade picked directly**:

- `parts` are the marks parts, as on a marks list (there is no `"grade"` part).
  Every row's `cells` also has the key `"grade"`: `""` (none picked), a grade
  `code`, or `"AB"`.
- `grades` holds the scale in force for the subject, as on a graded list. It is
  `[]` when no scale applies — then only marks can be given, and a grade sent is
  refused under `rows.<student id>.grade`.
- **One clears the other.** Send `{"grade": "A"}` and the student's marks are
  wiped; send marks (`{"<part id>": "32"}`) and the picked grade is wiped. Send
  one or the other in a row, never both. `{"grade": ""}` clears a picked grade.
- A row given a grade has `direct: true`, `grade` the code (`null` for `"AB"`),
  `total: 0`, `complete: true`, `absent` true for `"AB"`, and `below_pass` true
  for a failing grade.
- A row given marks has `direct: false`. For `MARKS_TO_GRADE`, `grade` is the
  grade the marks reach once complete. For `MARKS_OR_GRADE` too, when its
  scale says where each grade starts (A from 62% ...); else `null` — the
  report card then shows the marks as marks.
- Errors keep the usual pattern: `rows.<student id>.<part id>` for a mark,
  `rows.<student id>.grade` for a grade, `rows.<student id>.value` for the
  typed box.

##### One typed box (`value_box: true`, simple grades 2026-12-05)

On an `either` list (a **Grade** subject) the app shows **one text box a
student** that reads what the teacher types - the same reading as the web
screen and the marks register (`MarkEntryService::readTyped`):

| typed | read as | stored |
|---|---|---|
| `45`, `32.5` (up to 2 decimals, at most the part's `max`) | marks | the part's marks; a picked grade is cleared |
| `a`, `A1`, `good` - a grade `code` of `grades`, any case | that grade | a picked grade; the marks are cleared |
| `62%`, `62.5 %` (0-100) | the grade that percentage reaches on the scale | a picked grade (the row comes back with `value` = that grade's code); refused when `percent` is false |
| `AB`, `absent` (and an `a…` that is not a grade of the scale) | absent | every marks part `AB`; the picked grade is cleared |
| `""` | nothing | marks **and** grade cleared |
| anything else | refused | nothing changes for that student |

GET fields of the list:

- `value_box` - `true` on an `either` list: rows take `{"value": "..."}`.
  `false` on any other list (Number subjects stay as they are: numbers, `A`/`AB`
  absent, one key a part).
- `one_box` - `true` when the paper has **one** marks part: draw ONE box a
  student and send everything as `value` (marks too). `false` with several
  parts: draw the part boxes for marks (`{"<part id>": "32"}`) and one Grade box
  sent as `value`; a number in `value` is then refused
  ("Type the marks in each part’s box. This box takes a grade or a percentage.").
- `percent` - `true` when every grade of the scale says where it starts, so a
  percentage is taken. `false`: `"62%"` is refused with "This scale has no
  percentages. Type marks or a grade."
- `hint` - the words to show above the boxes, e.g. "Type marks, a grade (A), or
  a percentage (62%). AB for absent." (`null` on other lists).
- every row's `value` - what the box shows now: the picked grade's code (or
  `"AB"` for a grade "absent"), else, on a one-part paper, the marks (`"38"`,
  `"AB"`, `""`). With several parts it is the picked grade or `""`. `null` on
  other lists.

POST: `{"rows": {"41": {"value": "62%"}, "42": {"value": "38"}, "43": {"value": "ab"}, "44": {"value": ""}}}`.
Each saved row comes back with `value` as stored - `"62%"` comes back as the
grade code it reached (`"A"`), `"ab"` as `"AB"`. A refused box answers `422`
with `errors["rows.<student id>.value"]` (the rest of the rows are still saved
and listed under `data.saved`). Messages a box can get:

- `Type marks, a grade (A, B, C) or a percentage (62%). AB for absent.` (scale
  with percentages) / `Type marks or a grade (A1, A2). AB for absent.` (without)
- `<part> is out of 50.` - marks above the part's maximum
- `This scale has no percentages. Type marks or a grade.`
- `A percentage is at most 100%.`
- `No grade scale applies to <subject> here. ...` - no scale in force: marks only

The old keys still work: `{"grade": "A"}` (now also takes `"62%"`; `"AB"`
there is a grade "absent", `""` clears only the grade) and `{"<part id>": "32"}`
(a grade code or a percentage typed there is read as the grade too).

```json
{
  "data": {
    "out_of": 50, "pass": 17, "status": "DRAFT", "status_label": "Not submitted",
    "graded": false, "either": true, "value_box": true, "one_box": true, "percent": true,
    "hint": "Type marks, a grade (A), or a percentage (62%). AB for absent.",
    "absent_code": "AB",
    "grades": [
      { "code": "A", "label": "A · Outstanding", "remark": "Outstanding", "is_fail": false },
      { "code": "B", "label": "B · Very good", "remark": "Very good", "is_fail": false }
    ],
    "parts": [ { "id": 12, "title": "Term exam", "source": "WRITTEN", "max": 50, "typed": true } ],
    "rows": [
      {
        "student": { "id": 41, "name": "Asha Verma", "roll_no": "1", "admission_no": "A-101" },
        "cells": { "12": "", "grade": "A" }, "carried": {},
        "total": 0, "complete": true, "absent": false, "below_pass": false,
        "direct": true, "grade": "A", "value": "A"
      },
      {
        "student": { "id": 42, "name": "Ravi Kumar", "roll_no": "2", "admission_no": "A-102" },
        "cells": { "12": "38", "grade": "" }, "carried": {},
        "total": 38, "complete": true, "absent": false, "below_pass": false,
        "direct": false, "grade": "A", "value": "38"
      }
    ]
  }
}
```

### Results `[exams.results]`

| | |
|---|---|
| `GET /results` | this session's **published** results: `id`, `name`, `title`, `published_at`, `classes` |
| `GET /results/{result}/students/{student}` | one student's published result (for a parent's own child use `GET /students/{id}/results`, which never sends the rank): `obtained`, `max`, `percent`, `grade`, `rank`, `section_rank`, `status` (`PASS`, `COMPARTMENT`, `FAIL`, `INCOMPLETE`, `NOT_ELIGIBLE`), `attendance_percent`, `remark`, `subjects[]` and `report_card_url` |
| `GET /results/cards/{id}` | the report card as a PDF |
| `GET /results/{result}/filters` | the classes this result covers, in school order, each with its sections — below |
| `GET /results/{result}/students?class_id=&section_id=` | every student on roll in that class-section, by roll number, with their result in it — below |

An unpublished result is `404`. Results are stored when they are made, so these
answers do not change when a mark changes — until the school makes the result
again.

**The staff Results screen without the Students permission.** `filters` and
`students` need only `exams.results` — a Director, who has Results but not
Students, picks a class and section and sees the list. Do not call
`/students` or `/students/filters` for this screen.

```json
GET /results/12/filters
{ "data": { "classes": [
  { "id": 5, "name": "Class 5", "sections": [ { "id": 1, "name": "A" }, { "id": 2, "name": "B" } ] }
] } }
```

- Only the classes the result covers, in school order; sections are the ones
  each class runs in the result's session (the school's current session
  for every result `GET /results` lists), by name.
- A teacher or class teacher sees only the sections they are class teacher of;
  a class with none of theirs is left out. Every other staff role sees all.

```json
GET /results/12/students?class_id=5&section_id=1
{ "data": [
  { "student_id": 301, "name": "Dev Kumar", "roll_no": "2", "admission_no": "ADM-104", "is_rte": true,
    "result_id": 88, "percentage": 90.0, "grade": "A1", "rank": 1 },
  { "student_id": 302, "name": "Tara Kumar", "roll_no": "10", "admission_no": "ADM-117", "is_rte": false,
    "result_id": null, "percentage": null, "grade": null, "rank": null }
] }
```

- Every student on roll (left, transferred and LWTC students are not), by roll
  number as a number (2 before 10), no roll number last. Not paged.
- `result_id`, `percentage`, `grade`, `rank` are `null` for a student with no
  result in it. `rank` is the class rank. Open one with
  `GET /results/{result}/students/{student_id}`.
- `is_rte` — show the RTE badge beside the name, as on every student list.
- `class_id` and `section_id` are both required (`422` otherwise); a class the
  result does not cover, or a section the class does not run, is `422` on that
  field. A teacher asking for a section that is not theirs gets `403`.

### Transfer certificates `[students.tc]`

| | |
|---|---|
| `GET /transfer-certificates` | the TC register, drafts first and then by number, newest first. Filters: `?status=DRAFT\|ISSUED\|CANCELLED` · `?class=VIII` · `?q=` TC no., name or admission no. · `?per_page=` (max 100) |
| `GET /transfer-certificates/{id}` | one TC |
| `GET /transfer-certificates/{id}/pdf` | the PDF. An issued TC returns the file made at issue, byte for byte, and each call after the first counts as a reprint. A draft returns a preview marked *Draft*. A cancelled TC returns `422` |
| `POST /students/{id}/transfer-certificate` `[students.tc:add]` | prepare the student's TC, filled in from their record: `201` for a new draft, `200` with the draft they already have |
| `PUT /transfer-certificates/{id}` `[students.tc:edit]` | save corrections to a draft: `{"values": {...}}` |
| `POST /transfer-certificates/{id}/issue` `[students.tc:edit]` | issue it: `{"values": {...}, "override_reason": null}` |
| `POST /transfer-certificates/{id}/cancel` `[students.tc:delete]` | cancel an issued TC: `{"reason": "..."}` |

A TC carries `id`, `number` (`null` until issued), `status`, `status_label`,
`format`, `student {id, name, admission_no}`, `class {code, name}`, `section`,
`application_date`, `issue_date`, `issued_at`, `cancelled_at`, `cancel_reason`,
`dues_at_issue`, `dues_override_reason`, `reprint_count`, `values` and, once
issued, `items`. `items` is the printed list: `no`, `label`, `value`, plus
`list` for the subjects and `words` for the date of birth. Show those as they
are and do not rebuild them. `pdf_url` is `null` once cancelled.

`values` is keyed by item: `pen`, `pupil_name`, `mother_name`, `father_name`,
`nationality`, `category`, `first_admission`, `dob` (`Y-m-d`), `last_class`,
`last_exam`, `failed`, `subjects` (a list of names), `promotion`,
`dues_paid_upto`, `concession`, `working_days`, `days_present`, `ncc`, `games`,
`conduct`, `application_date`, `issue_date` (both `Y-m-d`), `reason`, `remarks`.

Rules the server enforces (see `docs/rules/transfer-certificate.md`):

- One live TC (draft or issued) per student.
- Issuing refuses a missing name, date of birth, class, date or reason, and any
  date in the future.
- Issuing refuses fees due by today with a `422` whose `code` is `tc_dues`. The
  message gives the amount. With `students.tc.dues` the TC can be issued anyway
  by sending `override_reason`.
- An issued TC never changes. Correcting one means cancelling it (its number is
  kept and never reused) and issuing another.

### Appearance `[anyone signed in]`

| | |
|---|---|
| `GET /appearance` | this person's `brand` (`copper`, `forest`, `royal`), `mode` (`light`, `dark`), `sizes` — px for each kind of text: `display, title, heading, lead, body, base, small, label, button, input, nav, figure, card`, and `weights` — `true` for each of the same kinds of text made bold (700), `false` where it is as built |
| `PUT /appearance` | `brand`, `sizes: {role: px}` and/or `weights: {role: true/false}` — only what is sent changes; out of range, an unknown role in `weights` or a bold value that is not on/off is `422` |
| `PUT /appearance/mode` | `mode: light` or `dark` — the same choice the top bar's moon saves |
| `PUT /appearance/everyone` `[settings.appearance.everyone]` | `brand`, `sizes: {role: px}`, `weights: {role: true/false}`, `mode` — makes this the **school's look** and clears every person's own theme, sizes and light or dark. What is not sent is taken from the caller's own look. Returns `data: {brand, sizes, weights, mode, users_updated}` |

**The first three are the person's own** — the same choices as Project settings → Theme & fonts, and nobody else's look changes. The app maps `brand` to its own palette.

What a person sees is **their own look if they chose one, else the school's, else copper and light at the shipped sizes** — `GET /appearance` already answers with that, so a client never resolves it itself.

`PUT /appearance/everyone` is the "For everyone" card on the same page. Only the admin (and super admin) has it by default; anyone else gets `403 missing_ability`. A bad `brand`, size or `mode` is `422 domain_refusal` and changes nothing. Afterwards anyone can still set their own look, which overrides the school's for them only; new accounts follow the school's look.

```json
PUT /api/v1/appearance/everyone
{ "brand": "forest", "sizes": { "body": 17 }, "mode": "dark" }

200 OK
{
  "message": "Applied to 42 people.",
  "data": { "brand": "forest", "sizes": { "display": 40, "body": 17, … }, "mode": "dark", "users_updated": 42 }
}
```

### Timetable `[timetable.view]`

| | |
|---|---|
| `GET /timetable/classes` | the classes, and per class the sections, this person may open a week for |
| `GET /timetable/section?class=VI&section=A` | one section's week |
| `GET /timetable/teacher/{staffId}` | one teacher's week |
| `GET /timetable/mine` | the signed-in teacher's own week |

Always the **published** routine, never a draft. `week` is keyed by weekday
(1 = Monday), and each period carries **clock times**, not only a period
number — two bells run in one school, so period 3 is not the same hour in the
pre-primary wing as in the main school.

If nothing has been published you get `domain_refusal`, not an empty week.

**`GET /timetable/section`** (2026-10-21) opens only a class-section this
person may open — the same rule as `GET /timetable/classes` (class teacher of
it, or `students.all` for the office). Anything else is
`403 forbidden` with `"message": "This is not a class you teach."` — show the
message as sent. A teacher's own week (`/timetable/mine`) and a parent's
child (`/students/{student}/timetable`) are not limited by it.

**`days`** (2026-10-21) on `/timetable/section`, `/timetable/mine`,
`/timetable/teacher/{staff}` and `/students/{student}/timetable` — the
weekdays the school works (ISO, 1 = Monday), in order: the class's bell (the
default bell for a teacher's week), plus any day the routine has periods on.
Draw these days — never an assumed Monday–Saturday. Monday–Saturday only when
no bell has been set up. e.g. `"days": [1, 2, 3, 4, 5, 6]`.

**`GET /timetable/classes`** — the classes, and per class the sections, this
person may open a week for: the same list and rules as
[`GET /students/filters`](#get-studentsfilters). Same shape:
`{ "data": { "classes": [ … ] } }`. Open one with
`GET /timetable/section?class={code}&section={name}`; a split class has no
whole-class week, so pick a section (the app opens the first).

### Leave `[leave.apply]`, deciding `[leave.approve]`

| | |
|---|---|
| `GET /leave/types` | what the school gives. `days_per_year: null` means **no limit**. Beside `data`: `half_days` — the form's half-day choices, in order — and `attachment` — whether you may send a file, and the limit per kind |
| `POST /leave/types` | `{ "name": "Marriage leave" }` — add a kind that is not on the list, while applying (2026-12-24). See below |
| `GET /leave/balances` | given / taken / left, kind by kind. `left: null` where unlimited |
| `GET /leave/requests?status=PENDING` | `ALL`, `PENDING`, `APPROVED`, `REJECTED`, `CANCELLED` |
| `POST /leave/requests` | apply — multipart when a file goes with it (`attachment`, optional, needs `leave.attach`) |
| `POST /leave/requests/{id}/cancel` | take back |
| `POST /leave/requests/{id}/approve` · `/reject` | `{ "note": "…" }` — needs `leave.approve` |
| `GET /leave/approvals?status=PENDING` | **the approver's list** — everybody's applications this session `[leave.approve]`. `status` = `PENDING` (default), `APPROVED`, `REJECTED` or `ALL` (`ALL` includes taken-back ones); anything else → `422` on `status` |

**`GET /leave/approvals`** answers with exactly the same shape as
`GET /leave/requests` — `{ "data": [ … ] }`, one application per item, not
paged (one session's applications), waiting first and then by first day, latest
first. The applications are the school's current session's (`LeaveService::requests`). Each item:

```json
{
  "id": 42,
  "staff": { "id": 7, "name": "Bikram Sen", "employee_code": "T-007", "photo_url": "https://…/api/v1/staff/7/photo" },
  "type": { "id": 1, "code": "CL", "name": "Casual leave" },
  "from_date": "2026-09-14", "to_date": "2026-09-14", "half_day": null,
  "days": 1.0,
  "reason": "Fever",
  "attachment": null,
  "status": "PENDING", "status_label": "Waiting",
  "dates_label": "14/09/2026",
  "can_cancel": false,
  "can_decide": true,
  "decision": null
}
```

- **`can_decide`** (on every application, here and on `GET /leave/requests`)
  — show Approve / Refuse only when it is `true`: the application is still
  waiting and the caller holds `leave.approve`. The school does not bar
  deciding one's own application (the web Staff leave page does not either).
- **`decision`** — `null` until decided, then `{ "by": "Head", "at": "…ISO…", "note": "…" | null }`.
- **`attachment.url`** is signed for approvers too (see below).

Decide with `POST /leave/requests/{id}/approve` or `/reject`, then fetch the
list again.

**Without `leave.manage` you act for yourself only.** Omit `staff_id` and it
is you. Send somebody else's and you get a `403`, not a silent swap.

**Never count the days yourself.** `days` in the response is what the leave
actually costs — working days only, a half day as 0.5. A Friday-to-Monday
leave over a Sunday is 3 days, not 4.

**Whether it can be taken back is `can_cancel`**, on every application —
`LeaveService`'s answer for the caller: their own (or anybody's with
`leave.manage`), while it is not refused or already taken back. An approved
leave can still be taken back. Never work it out from `status`.

```json
GET /leave/types
{
  "data": [ { "id": 1, "code": "CL", "name": "Casual leave", "days_per_year": 12, "half_day_allowed": true, … } ],
  "half_days": [
    { "code": null, "label": "Full day" },
    { "code": "FIRST", "label": "First half" },
    { "code": "SECOND", "label": "Second half" }
  ],
  "attachment": {
    "can_attach": true,
    "limits": [
      { "kind": "photo", "label": "Photo", "types": ["jpg", "jpeg", "png", "webp"], "max_kb": 2048, "max_label": "2 MB" },
      { "kind": "pdf", "label": "PDF", "types": ["pdf"], "max_kb": 3072, "max_label": "3 MB" }
    ]
  }
}
```

**Adding a kind.** Offer it only when `GET /leave/types` says
`"can_add_type": true` (an older server sends nothing). `POST /leave/types`
takes the **name only** (60 letters at most) and answers `201` with the new
kind in `data`, the same shape as in the list; choose it on the form. The kind
is **unpaid, with no yearly limit** (`is_paid: false`, `days_per_year: null`)
until the office changes it on the Staff leave page — `is_paid` or anything else you
send is ignored. A name already on the list, in any letter case, answers `200`
with that kind. One the school has stopped giving → `422` on `name`.

Show the `half_days` choices only for a kind with `half_day_allowed`. Send the
chosen `code` as `half_day`; `code: null` is the whole day — send no `half_day`.

**A document with the leave (optional, one file).** Offer the file box only
when `attachment.can_attach` is `true` — the school switches it on and off per
role on Settings → Permissions ("My leave: attach a document",
`leave.attach`). The file goes as `attachment` in a multipart
`POST /leave/requests`. One photo (any of the `photo` types) **up to 2 MB**, or
one PDF **up to 3 MB** — check against `limits` before uploading, and read
the numbers from there, never your own. The server checks again:

- a file sent **without `leave.attach`** → `403 forbidden`, message
  *"You are not allowed to attach a document to a leave. Send it without the
  file, or ask the school."* Nothing is saved — send it again without the file;
- a photo over 2 MB → `422 domain_refusal` on field `attachment`:
  *"This photo is 3.4 MB. A photo can be at most 2 MB."*; a PDF over 3 MB:
  *"This PDF is 4.1 MB. A PDF can be at most 3 MB."*;
- anything that is not a photo or a PDF (sniffed, not by its name) → `422` on
  `attachment`: *"Attach a photo or a PDF."*

Every application carries `attachment` — `null` without a file, otherwise the
same shape as a child's leave request:

```json
"attachment": { "name": "doctor-note.pdf", "mime": "application/pdf", "bytes": 2621440, "label": "PDF · 2.5 MB", "url": "https://…/leave-files/9?expires=…&signature=…" }
```

`url` is a signed address that works for 30 minutes, without a login — open
it in the phone's browser or viewer; fetch the list again for a fresh one.
It is given only to the applicant and to those with `leave.manage` or
`leave.approve`; for anybody else `url` is `null`.

### Leave for a child — asking `[attendance.child-leave.ask]`, deciding `[attendance.child-leave]`

A parent sends a leave request for one of their own children; the **class
teacher** of the child's section approves it or not. Somebody with "See every
class" (`students.all` — the principal, the admin) decides for every section.
The web's Attendance → **Student leave** page is the same list and the same
rules (`ChildLeaveService`).

| | |
|---|---|
| `GET /child-leave?status&student_id&class_id&section_id&q` | a parent: their own children's notes (all statuses by default). Staff: the notes they may decide (`PENDING` by default). `status` = `PENDING` `APPROVED` `REJECTED` `CANCELLED` `ALL`. Paged, with `counts` per status `[either ability]` |
| `GET /child-leave/{id}` | one note, for its details page — `{ "data": <note> }` as below. A parent: their own child's; staff: a note they may see on the list (their section, or every section with `students.all`). Anybody else's is `404 not_found`, never `403`, so an id tells nobody a note exists `[either ability]` |
| `GET /child-leave/form` | the limits a note is written and decided within — whether you may attach a file and its limits, words, dates, statuses `[either ability]` |
| `POST /child-leave` | send a note — multipart when a file goes with it (`attachment`, optional, needs `attendance.child-leave.attach`) `[attendance.child-leave.ask]` |
| `POST /child-leave/{id}/cancel` | the parent takes back a note that is still waiting `[attendance.child-leave.ask]` |
| `POST /child-leave/{id}/approve` | `{ "note": "…" }` optional `[attendance.child-leave]` |
| `POST /child-leave/{id}/reject` | `{ "reason": "…" }` **required** — the parent reads it `[attendance.child-leave]` |

```json
POST /child-leave
{ "student_id": 12, "from_date": "2026-10-10", "to_date": "2026-10-13", "reason": "Fever, the doctor said rest." }
```

`student_id` is one of the parent's children (from `GET /students`).
`to_date` may be left out for one day. `attachment` is optional, `reason` is
required. Dates are `YYYY-MM-DD`. **The limits are the server's — read them,
never keep your own:**

```json
GET /child-leave/form
{
  "data": {
    "can_attach": true,
    "attachment_limits": [
      { "kind": "photo", "label": "Photo", "types": ["jpg", "jpeg", "png", "webp"], "max_kb": 2048, "max_label": "2 MB" },
      { "kind": "pdf", "label": "PDF", "types": ["pdf"], "max_kb": 3072, "max_label": "3 MB" }
    ],
    "max_attachment_kb": 3072,
    "attachment_types": ["jpg", "png", "webp", "pdf"],
    "max_reason_length": 500,
    "max_decision_note_length": 500,
    "dates": { "earliest": "2026-04-01", "latest": "2027-03-31", "max_days": 31 },
    "statuses": [
      { "code": "PENDING", "label": "Waiting" },
      { "code": "APPROVED", "label": "Approved" },
      { "code": "REJECTED", "label": "Not approved" },
      { "code": "CANCELLED", "label": "Taken back" },
      { "code": "ALL", "label": "All" }
    ]
  }
}
```

**A document with the note (optional, one file).** Offer the file box only
when `can_attach` is `true` — the school switches it on and off for the parent
role on Settings → Permissions ("Attach a document to their child's leave
note", `attendance.child-leave.attach`). One photo **up to 2 MB** or one PDF
**up to 3 MB**, per `attachment_limits` — check before uploading. The server
checks again:

- a file sent **without the ability** → `403 forbidden`, message *"You are
  not allowed to attach a document to a leave request. Send the request without it,
  or ask the school."* Nothing is saved;
- a photo over 2 MB → `422 domain_refusal` on field `attachment`:
  *"This photo is 3.4 MB. A photo can be at most 2 MB."*; a PDF over 3 MB:
  *"This PDF is 4.1 MB. A PDF can be at most 3 MB."*;
- anything else → `422` on `attachment`: *"Attach a photo or a PDF."*

`max_attachment_kb` (now the largest limit, 3072) and `attachment_types` are
kept for app builds made before `attachment_limits`; new code reads
`attachment_limits`.

`dates` is the rule `POST /child-leave` refuses by: inside this school year
(`earliest` … `latest`, null when no year is set), and at most `max_days`
calendar days from the first day to the last. A day already gone is allowed.
`max_decision_note_length` bounds the teacher's approve `note` and reject
`reason`.

`GET /child-leave` sends `statuses` (the same list, in tab order, `ALL` last)
beside `counts`; `counts` is keyed by the same codes and has no `ALL`. Build
the filter from `statuses`, and show each note's `status_label` as it is.

```json
{
  "data": {
    "id": 7,
    "student": { "id": 12, "name": "Tushar Das", "admission_no": "2026/0012", "is_rte": false },
    "class": { "id": 3, "code": "VI", "name": "Class VI" },
    "section": { "id": 1, "name": "A" },
    "class_label": "VI / A",
    "from_date": "2026-10-10", "to_date": "2026-10-13", "days": 3,
    "reason": "Fever, the doctor said rest.",
    "attachment": { "name": "doctor-note.jpg", "mime": "image/jpeg", "bytes": 48213, "label": "JPG · 47 KB", "url": "https://…signature=…" },
    "status": "PENDING", "status_label": "Waiting",
    "asked_by": "Subodh Das", "asked_at": "2026-10-14T03:30:00+00:00",
    "decided_by": null, "decided_at": null, "decision_note": null,
    "can_cancel": true, "can_decide": false
  }
}
```

`student.is_rte` is whether the RTE badge goes beside the child's name —
ticked as RTE on the student's form, or given RTE as the fee concession (the
Students page's own rule). Show it on the list and the details page alike.

The list is the same rows under `data`, with `links`, `meta` and
`"counts": { "PENDING": 1, "APPROVED": 4, "REJECTED": 0, "CANCELLED": 1 }`.
`approve` also answers `"meta": { "attendance_days_marked": 1 }`.

Rules the server keeps — do not repeat them in the app:

- **Only your own child.** A parent naming somebody else's child, cancelling
  somebody else's note, or a teacher deciding a note of a section they are
  not class teacher of, gets `403 forbidden`. A token without the ability
  gets `403 missing_ability`.
- **`days` is school days only** — Sundays and student holidays inside the
  dates do not count. A note that holds no school day, crosses the end of
  the school year, runs longer than 31 days, or overlaps another waiting or
  approved note for the same child is `422 domain_refusal` with the sentence
  to show. A note for days already gone is allowed ("he was ill yesterday").
- **Taking back** works only while the note is `PENDING`. A decided note
  cannot be decided again (`422`).
- **Approving writes attendance.** On each school day of the note up to
  today, the child is put on **Leave** (`LV`) — only where that day's
  register for the section was already taken, and only over **Absent** or a
  missing mark. Present, Late, Half day stay as they are. Days still to be
  marked are not written: `GET /attendance/section` gives such a child
  `"defaults_to": "LV"` and `"leave_note": { "id", "from_date", "to_date", "reason" }`
  (`"P"` and `null` for everybody else), and a `POST /attendance/section`
  that does not send the child marks them Leave.
- **Who is told** (`GET /notifications`): the class teacher(s) of the section
  get `kind: "child-leave.asked"` when a note arrives (with no class teacher
  set, whoever decides for every section); the parent gets
  `kind: "child-leave.decided"` with `data.status` and `data.child_leave_request_id`
  when it is decided.
- A parent signed in before this feature arrived must sign in again once —
  a token carries the abilities it was given at sign-in.

### Appointments — a parent asking `[appointments.child]`, the desk answering `[frontdesk.appointments]`

A parent asks to meet the **front office, the accounts or the principal** on a
day and in a time slot; whoever holds `frontdesk.appointments` (by default the
receptionist, the principal and the admin — the school can tick it for
anybody on Settings → Permissions) is told, and confirms a time, moves it,
declines, and afterwards marks it met or "did not come". The web's Front desk
→ **Appointments** page is the same list and the same rules
(`AppointmentService`), so the phone and the desktop can both act — whichever
acts first wins (see *Two people at once* below).

**Parent (`appointments.child`)**

| | |
|---|---|
| `GET /appointments/options` | what the form is built from — the children, whom to meet, the slots, the first and last day, and the closed days between |
| `GET /appointments?page=` | their own children's appointments, the latest day first, 20 a page (`?per_page=` up to 50) |
| `POST /appointments` | ask — `201` with the appointment |
| `POST /appointments/{id}/cancel` | `{ "note": "…" }` optional — a waiting or confirmed one, today or later |

```json
GET /appointments/options
{
  "data": {
    "children": [{ "id": 12, "name": "Tushar Das", "first_name": "Tushar", "admission_no": "2026/0012", "class_label": "VI / A" }],
    "meet_with": [{ "id": 801, "code": "FRONT_OFFICE", "name": "Front office" }, { "id": 802, "code": "ACCOUNTS", "name": "Accounts" }, { "id": 803, "code": "PRINCIPAL", "name": "Principal" }],
    "slots": [{ "id": 804, "code": "S09_10", "name": "9–10" }, { "id": 805, "code": "S10_11", "name": "10–11" }, …],
    "closed_dates": ["2026-11-14", "2026-11-15", "2026-11-22"],
    "min_date": "2026-11-11",
    "max_date": "2026-11-25",
    "max_reason_length": 500
  }
}
```

- `meet_with` and `slots` are the school's own lists (Settings → Lists →
  Front desk) — never keep your own. Send back the `id` (or the `code`).
- The calendar opens from `min_date` (today) to `max_date` (the school's "book
  up to N days ahead", 14 by default). `closed_dates` are the Sundays and the
  Holiday-list days in between — grey them out. One child: pick them and hide
  the child box.

```json
POST /appointments
{ "student_id": 12, "meet_with_id": 803, "slot_id": 805, "asked_on": "2026-11-13", "reason": "About his maths marks." }
```

`meet_with` / `slot` (the codes) may be sent in place of `meet_with_id` /
`slot_id`. All five are required; `reason` up to 500 letters. Answer:
`{"message": "Request sent. The school will confirm the time.", "data": {…}}`.

**Desk (`frontdesk.appointments`; acting needs `frontdesk.appointments:edit`)**

| | |
|---|---|
| `GET /frontdesk/appointments?status&from&to&meet_with_id&q&page` | every appointment. `status` = `waiting` (default) `confirmed` `declined` `cancelled` `done` `no_show` `all`; `from` / `to` (`YYYY-MM-DD`) on the day it is for; `meet_with_id` (or `meet_with`, the code); `q` = student name or admission no, parent name or mobile. Paged, with `counts`, `statuses` and `decline_reasons` (`[{id, code, name}]`) `[frontdesk.appointments]` |
| `GET /frontdesk/appointments/{id}` | one, with its `history`; `decline_reasons` beside `data` `[frontdesk.appointments]` |
| `POST /frontdesk/appointments/{id}/confirm` | `{ "confirmed_on": "2026-11-13", "confirmed_time": "10:30", "meet_staff_id": 7, "note_to_parent": "…", "seen_status": "waiting" }` — the last three optional. On a confirmed one it **moves** it `[frontdesk.appointments:edit]` |
| `POST /frontdesk/appointments/{id}/decline` | `{ "decline_reason_id": 811, "decline_note": "…", "seen_status": "waiting" }` — or `decline_reason` (the code). The note is required when the reason is *Other* `[frontdesk.appointments:edit]` |
| `POST /frontdesk/appointments/{id}/done` | `{ "no_show": false, "add_to_visitor_book": true, "seen_status": "confirmed" }` — all optional `[frontdesk.appointments:edit]` |
| `DELETE /frontdesk/appointments/{id}` | take it off the list (soft delete, history kept, the parent is **not** told — Decline is the answer to a parent). Each appointment carries `can_remove` `[frontdesk.appointments:delete]` — admin and principal by default |

The list comes with `"counts": { "waiting": 3, "today": 5 }` (the strip's
"3 waiting · 5 today") and `"statuses": [{ "code": "waiting", "label": "Waiting" }, …, { "code": "all", "label": "All" }]`.
Waiting and confirmed lists are the nearest day first; the others the latest
first. The decline reasons are the `appointment_decline_reason` list
(codes `NOT_AVAILABLE`, `ANOTHER_DAY`, `OTHER` built in); the staff to pick
for "Who will meet" is `GET /staff`.

One appointment, for either side:

```json
{
  "data": {
    "id": 41,
    "student": { "id": 12, "name": "Tushar Das", "first_name": "Tushar", "admission_no": "2026/0012" },
    "class_label": "VI / A",
    "parent": { "id": 30, "name": "Subodh Das", "mobile": "9804349062" },
    "asked_by": "Subodh Das",
    "meet_with": { "id": 803, "code": "PRINCIPAL", "name": "Principal" },
    "slot": { "id": 805, "code": "S10_11", "name": "10–11" },
    "asked_on": "2026-11-13",
    "reason": "About his maths marks.",
    "status": "confirmed", "status_label": "Confirmed",
    "day": "2026-11-13",
    "confirmed_on": "2026-11-13", "confirmed_time": "10:30", "time_label": "10:30 AM",
    "meet_staff": { "id": 7, "name": "Meera Roy", "photo_url": null },
    "note_to_parent": "Please bring the report card.",
    "decline_reason": null, "decline_note": null,
    "source": "app",
    "in_visitor_book": false,
    "decided_by": "Rina Pal", "decided_at": "2026-11-11T04:10:00+00:00",
    "created_at": "2026-11-11T03:30:00+00:00",
    "can_cancel": true,
    "can_act": false,
    "history": [
      { "status_from": null, "status_to": "waiting", "status_label": "Waiting", "note": null, "by": "Subodh Das", "at": "2026-11-11T03:30:00+00:00" },
      { "status_from": "waiting", "status_to": "confirmed", "status_label": "Confirmed", "note": "Confirmed for 13/11/2026, 10:30 AM.", "by": "Rina Pal", "at": "2026-11-11T04:10:00+00:00" }
    ]
  }
}
```

- `status`: `waiting` → `confirmed` (again on a move) → `done` | `no_show`;
  `waiting` | `confirmed` → `declined` (the desk) | `cancelled` (the parent).
  Show `status_label` as it is ("Did not come" for `no_show`).
- `day` is the day it is for — `confirmed_on` once confirmed, else `asked_on`.
  `time_label` is the confirmed time, else the slot's name. `confirmed_time`
  is `HH:MM`, 24 hours. `source` is `app` or `desk` (written in by the desk
  for a parent who phoned — confirmed straight away, `asked_by` null).
- `can_cancel` (the parent) and `can_act` (the desk may confirm, move,
  decline or mark it) are the server's answer. `history` is sent to the desk
  only, oldest first.

Rules the server keeps — do not repeat them in the app:

- **Only your own child** (`403 forbidden` otherwise); a token without the
  ability is `403 missing_ability`. An id the desk cannot see is `404`.
- **The day**: today up to `max_date`, not a Sunday, not on the Holiday list —
  else `422` on `asked_on` with the sentence to show. **One open request per
  person to meet per day, per family**: a second waiting or confirmed one to
  meet the principal on the same day is `422` on `asked_on`.
- **Confirming** takes today or a later day. **Done / did not come** only for
  a confirmed appointment, on its day or after (`422` on `status`).
  `add_to_visitor_book` writes the visit into the visitor book (needs
  `frontdesk.visitors:add`, else `422` on `add_to_visitor_book`); ignored with
  `no_show`.
- **Two people at once.** Every action re-reads the appointment under a lock.
  One that has moved on is `422` with `errors.status`: *"Already confirmed by
  Rina Pal."* (or declined / cancelled / marked done …). **Send `seen_status`
  — the status your screen showed — on confirm, decline and done**: without
  it a Confirm pressed on a screen that still showed *waiting* would move the
  time somebody else just gave. On that `422`, reload the appointment.
- Refusals are `422 validation_failed` keyed by the field (`student_id`,
  `meet_with_id`, `slot_id`, `asked_on`, `reason`, `confirmed_on`,
  `confirmed_time`, `meet_staff_id`, `note_to_parent`, `decline_reason_id`,
  `decline_note`, `add_to_visitor_book`) or `status`.
- **Who is told** (`GET /notifications` and a push):
  - the desk — every active login holding `frontdesk.appointments` — when a
    parent asks (`kind: "appointment.requested"`) or cancels
    (`appointment.cancelled`); push `route: "/more/appointments"`, `type` the
    same as `kind`, `id` the appointment;
  - the parent who asked (for one written in at the desk, the family's parent
    logins) when it is confirmed (`appointment.confirmed`), moved
    (`appointment.rescheduled`) or declined (`appointment.declined`), and on
    the morning of the day (`appointment.reminder` — once; not for one
    confirmed on its own day, whose confirmation is the reminder); push
    `route: "/appointments"`;
  - `data.appointment_id` and `data.student_id` are in every one. The push
    carries the child's first name at most — never the reason or the note.
- Phones signed in before this feature arrived were given the new abilities
  on the server; read them again from `GET /auth/me`.

### Visitor book — the gate `[frontdesk.visitors]`, writing in `[frontdesk.visitors:add]`, marking out `[frontdesk.visitors:edit]`

The gatekeeper writes visitors in from the phone: a photo (camera only, one
clear face — checked on the phone), who the visitor is, why they came, whom
they came to meet and a note; the server writes the time. Whoever the school
gives the Visitor book page and its Add / Edit (Settings → Permissions; the
**security** role has all three by default) can use it. It is the web's
Front desk → **Visitor book** — the same `VisitorService`, so a visitor
written at the gate is on the page at once and the other way round.

| | |
|---|---|
| `GET /frontdesk/visitors?tab=inside\|today&from=&to=&q=&page=&per_page=` | `inside` (default): today's visitors not marked out; `today`: everyone who came today, or between `from` and `to` (Y-m-d, school dates, not after today, at most a year; one alone = that day to today). The reply's `range` = `{from, to, is_today, count}`; a bad date is a 422 on `from`/`to`. `q` = name, or 3+ digits of the mobile. Newest first, 20 a page (`per_page` up to 50), with `counts` `[frontdesk.visitors]` |
| `GET /frontdesk/visitors/form-options` | what the "Visitor in" form picks from `[frontdesk.visitors]` |
| `GET /frontdesk/visitors/sections?class_id=` | the sections the class runs now `[frontdesk.visitors]` |
| `GET /frontdesk/visitors/students?class_id=&section_id=` | the active children of the class this session (`section_id` optional = every section), by name `[frontdesk.visitors]` |
| `GET /frontdesk/visitors/returning?mobile=9876543210` | the newest visit with this mobile, or `null` `[frontdesk.visitors]` |
| `GET /frontdesk/visitors/{id}/photo` | the photo itself (`image/webp`), with the bearer token; `404` without one `[frontdesk.visitors]` |
| `POST /frontdesk/visitors` | write a visitor in — `multipart/form-data`, `201` `[frontdesk.visitors:add]` |
| `POST /frontdesk/visitors/{id}/out` | mark them out now `[frontdesk.visitors:edit]` |

```json
GET /frontdesk/visitors?tab=inside
{
  "data": [ { …Visitor… } ],
  "links": { … }, "meta": { "current_page": 1, "last_page": 1, "per_page": 20, "total": 1, … },
  "counts": { "inside": 1, "today": 4 }
}
```

`counts` is never narrowed by `q` — the guard always sees how many are inside.

```json
GET /frontdesk/visitors/form-options
{
  "visitor_types": [
    { "id": 901, "code": "PARENT", "label": "Parent", "is_parent": true },
    { "id": 902, "code": "VENDOR", "label": "Vendor / Delivery", "is_parent": false },
    { "id": 903, "code": "GUEST", "label": "Guest", "is_parent": false },
    { "id": 904, "code": "JOB", "label": "Job applicant", "is_parent": false },
    { "id": 905, "code": "OFFICIAL", "label": "Government official", "is_parent": false },
    { "id": 906, "code": "OTHER", "label": "Other", "is_parent": false }
  ],
  "purposes": [ { "id": 640, "code": "ADMISSION", "label": "Admission" }, { "id": 641, "code": "MEETING", "label": "Meeting" }, … ],
  "staff": [ { "id": 7, "name": "Asha Rao", "designation": "PGT" }, { "id": 9, "name": "Ravi Das", "designation": null } ],
  "classes": [ { "id": 5, "name": "Class V" }, … ]
}
```

- `visitor_types` and `purposes` are the school's own lists (Settings → Lists
  → Front desk → "Who the visitor is", "Visit purposes") — never keep your
  own; only active values are sent. **Branch on `is_parent`, never on the
  code or the label**: a school can add "Grandparent" that works as a parent.
- `staff` is every active member of staff, by name.

```json
GET /frontdesk/visitors/sections?class_id=5
{ "data": [ { "id": 1, "name": "A" }, { "id": 2, "name": "B" } ] }

GET /frontdesk/visitors/students?class_id=5&section_id=1
{ "data": [ { "id": 412, "name": "Riya Sharma", "roll_no": "7", "class": "Class V", "section": "A", "is_rte": true } ] }

GET /frontdesk/visitors/returning?mobile=9876543210
{ "data": { "name": "Ramesh Kumar", "visitor_type_id": 903, "purpose_id": 641, "last_visit_on": "2026-11-03" } }
```

Show the RTE badge beside a child whose `is_rte` is `true`. `returning` is
`{ "data": null }` for a number never seen; `visitor_type_id` is `null` for a
visit written before visitor types existed. Fill the name (and the type and
purpose, if the guard has not picked them) — never overwrite what was typed.

**Writing a visitor in** — `POST /frontdesk/visitors`, `multipart/form-data`:

| Field | Rule |
|---|---|
| `photo` | file, **required**, jpg / png / webp, up to 10 MB. Kept as WebP on the private disk |
| `name` | required, up to 120 |
| `mobile` | optional, 10 digits starting 6–9 (no `+91`) |
| `people_count` | required, 1–500 |
| `visitor_type_id` | required, an id from `visitor_types` (or `visitor_type`, the code) |
| `purpose_id` | required, an id from `purposes` (or `purpose`, the code) |
| `meet_staff_id` | required, an id from `staff` |
| `note` | required, up to 500 — "why they came to meet" |
| `class_id`, `section_id`, `student_id` | **required only when the visitor type `is_parent`**; ignored otherwise — the server keeps no child for any other type, whatever is sent |

The date and in time are the **server's clock**; a date or time sent is
ignored. No ID number is asked. The child must be in the class and section
sent, this session (`422 domain_refusal` on `student_id` otherwise).

```json
201 Created
{ "message": "Visitor is in.", "data": { …Visitor… } }

422
{
  "message": "The details sent are not valid.",
  "code": "validation_failed",
  "errors": {
    "photo": ["Take the visitor’s photo."],
    "student_id": ["A parent: pick the child."]
  }
}
```

Errors are named after the field you sent (`visitor_type_id`, `purpose_id`).

**Marking out** — `POST /frontdesk/visitors/{id}/out`, no body:

```json
200 { "message": "Marked out at 4:35 pm.", "data": { …Visitor… } }
422 { "message": "Already marked out at 4:35 pm.", "code": "domain_refusal", "errors": {} }
```

Two guards pressing at once: the first marks them out, the second is told
when. Another school's id, or one that was removed, is `404`.

**One Visitor:**

```json
{
  "id": 88,
  "name": "Ramesh Kumar",
  "mobile": "9876543210",
  "people_count": 2,
  "visitor_type": { "id": 901, "code": "PARENT", "label": "Parent", "is_parent": true },
  "purpose": { "id": 642, "code": "PARENT_MEETING", "label": "Parent meeting" },
  "meet_staff": { "id": 7, "name": "Asha Rao", "photo_url": null },
  "student": { "id": 412, "name": "Riya Sharma", "roll_no": "7", "class": "Class V", "section": "A", "is_rte": true },
  "note": "About the report card.",
  "academic_session": { "id": 4, "name": "2026-27" },
  "visited_on": "2026-11-11",
  "in_at": "2026-11-11T10:00:00+05:30",
  "out_at": null,
  "inside": true,
  "minutes_inside": 35,
  "photo_url": "https://school.example/api/v1/frontdesk/visitors/88/photo?v=1762835400",
  "created_by": { "id": 14, "name": "Gate Guard" }
}
```

Every visit is kept with its school, its academic session (the one its date falls in), who wrote it in (`created_by`) and the server's time (`in_at`). A parent's class, section and child (`/sections`, `/students`, and the check on POST) are always the school's **current** session, even when the signed-in user has another session open on the website.

- `visitor_type` is `null` on a visit written before visitor types existed;
  `student` is `null` unless the visitor is a parent. The child's class is
  the current session's.
- `minutes_inside` counts to **now** while `inside` is `true`.
- `photo_url` needs the bearer token (load it with the `Authorization`
  header); `null` when no photo was kept. The `v` changes when the photo does.
- Every visit and every report is also on the web: Front desk → Visitor book
  and Front desk → **Visitor report** (`frontdesk.visitors.report`, a web
  page only — not the gate's).

### Library `[staff: library.own; a parent: library.child]`

A parent needs `library.child` (the "Library books of my children" tick for
the parent role); staff need `library.own` ("My library books", 2026-12-31 —
every staff role starts with it). Without it: `403 missing_ability`.

| | |
|---|---|
| `GET /library/my-issues` | a parent: **each child**, with the books they have out. Staff: **themself**, with their own |
| `GET /library/books?q=&library_id=&per_page=` | search the catalogue of the library they borrow from (20 a page, at most 50) |

A parent gets **all** their children in one call;
for one child's screen, pick the entry whose `id` is that child's id (the same
`id` as in `children` on `/auth/me`) — there is no per-child library route. A parent's role has no library page and does not
need one. Every lookup is limited to the token's own children (the family the
parent login belongs to) or the token's own staff record, so there is no id to
send and nothing to tamper with. The librarian's own work (counter, books,
reports) stays on the web.

`GET /library/my-issues`:

```json
{
  "data": [
    {
      "type": "student", "id": 412, "name": "Riya Das", "member_id": "ADM-101", "class": "V / A",
      "is_member": true, "late_count": 1,
      "issues": [
        {
          "id": 9031, "title": "Panchatantra", "author": "Vishnu Sharma", "book_no": "P-0001",
          "library": { "id": 1, "name": "Primary Library" },
          "issued_on": "2026-10-01", "due_on": "2026-10-16",
          "days_late": 9, "is_late": true,
          "due_in_days": null, "due_soon": false, "due_label": "9 days late",
          "renew_count": 0
        }
      ]
    },
    { "type": "student", "id": 415, "name": "Arjun Das", "member_id": "ADM-102", "class": "VI / A", "is_member": false, "late_count": 0, "issues": [] }
  ]
}
```

- **Every child is listed, with or without books.** An empty `issues` means
  "No library books" under that child's name. A staff token gets one entry,
  `type: "staff"`, `member_id` its employee code and `class: null`.
- **`is_member`** (2026-12-31): whether this child, or the member of staff, is
  a member of a school library now. **Show the Library button only when it is
  true** — for a parent, by the chosen child — or when `issues` still has a
  book. A member stopped from taking books is still a member.
- Only books **still out**. Returned, lost-and-settled or cancelled ones are
  not sent. Soonest due first.
- `days_late` is 0 until the due date has passed; `is_late` is the same fact
  as a flag. Show it as "9 days late" in words, not only in red. `late_count`
  is how many of that borrower's books are late, for a badge.
- `due_in_days` (2026-10-21) counts down to `due_on` from the server's today —
  0 is due today, `null` once late. `due_soon` is true within the library's
  due-soon window (3 days, today included). `due_label` is the words to show:
  "9 days late" (red), "Due today" / "Due tomorrow" / "Due in 2 days" (amber
  when `due_soon`), or `null` when the book has time to spare. Never count days
  on the phone.
- `issued_on` and `due_on` are dates (`Y-m-d`), the school's day (IST).
- The library is named on each book: a family with a child in Nursery and one
  in Class 8 borrows from two libraries.
- Renewing or returning happens at the library counter, not in the app.

`GET /library/books?q=panch`:

```json
{
  "data": [
    {
      "id": 77, "title": "Panchatantra", "author": "Vishnu Sharma", "publisher": null, "published_year": 2019,
      "category": { "code": "STORY", "name": "Story" },
      "language": { "code": "ENGLISH", "name": "English" },
      "library": { "id": 1, "name": "Primary Library" },
      "copies": 2, "available": 0
    }
  ],
  "libraries": [ { "id": 1, "name": "Primary Library" }, { "id": 2, "name": "Senior Library" } ],
  "links": { … }, "meta": { "current_page": 1, "total": 1, … }
}
```

- **Which libraries:** a parent's are the libraries serving their children's
  classes this session. Staff get every active library that lends to staff,
  and any they run as librarian. `libraries` lists them; send one's `id` as
  `library_id` to narrow the search. A `library_id` that is not one of them
  returns an empty list, not an error.
- `q` matches the title, the author or the exact ISBN (at most 100
  characters). Without `q` it is the whole catalogue, by title.
- `copies` is how many copies the library holds (lost and withdrawn ones are
  gone); `available` is how many are on the shelf now. `available: 0` means
  "all out - ask the librarian". Book numbers and racks are the librarian's
  and are not sent.
- `category.code` / `language.code` come from the school's lists (Settings →
  Lists → Library); show `name`.

Failures:

- An account that is **neither a parent nor staff** (an office login with no
  staff record, a parent login not linked to a family) gets `403 forbidden`:
  "This account is not linked to a child or a staff record, so it has no
  library books." Hide the Library entry for it.
- A school whose licence leaves out the **library** module gets `403
  forbidden`: "The library is not part of this school’s licence." This is not
  `module_disabled`; the rest of the app carries on. (The License Admin cannot
  switch the library off yet; plan for it anyway.)
- `per_page` above 50 or `q` longer than 100 characters is `422`.

**Reminders.** When the librarian sends a reminder from Late books, each
parent of the child (or the member of staff who has the book) gets a
notification of `kind: "library.reminder"` in `GET /notifications` — at most
one per person per book per day. Its `data`:

```json
{
  "kind": "library.reminder", "icon": "library", "accent": "error",
  "title": "Library book to return: Riya Das",
  "body": "“Panchatantra” (P-0001) from Primary Library was due back on 16/10/2026 — 9 days late. Please return it to the library.",
  "url": "/notifications",
  "library_issue_id": 9031, "library_id": 1, "student_id": 412,
  "book": "Panchatantra", "accession_no": "P-0001",
  "due_on": "2026-10-16", "days_late": 9, "on": "2026-10-25"
}
```

- `library_issue_id` is the `issues[].id` of `GET /library/my-issues`: open
  that child's books and highlight it. If it is no longer listed, the book
  has come back since — say so rather than showing an error.
- `student_id` is the child (`id` of the `type: "student"` entry); it is
  `null` on a staff member's own reminder.
- `days_late` is as it was on the day it was sent; the live figure is in
  `my-issues`.

### Smart class / E-library `[elibrary.view]`; a parent `[elibrary.child]`

Read only — no uploads from the phone. The app has **no words and no lists of
its own** for Smart class: every label, tab name, picker label, empty-screen
message, "Coming soon" badge and message comes from these answers, already in
the reader's language (the server's language — see below). The app keeps only
icons and layout.

Who may use it is two switches: the licence (`smart_class` and
`smart_elibrary` — the License Admin's) and the role's tick (`elibrary.view`
for staff and students, `elibrary.child` for a parent).

**E-library classes** are the E-library's own list, typed in by the school on
Manage E-library — **not** the ERP's classes. Every reader (staff, parent,
student) sees every active E-library class and picks one; `class_id` is always
an E-library class id. **Class books** belong to one E-library class:
Class → Book → Chapter → Topic, PDFs on a topic or on the whole chapter.
**General books** (Novel, Story book …) have no class and are for everybody
with access: Book → optional Chapter → optional Topic, PDFs on any of the
three.

**Words (2026-11-20):** on screen the E-library container is called a
**book** (it was "subject"), and a scanned book uploaded as a zip is a
**flip book**. Only the words changed: every path (`/elibrary/subjects…`),
JSON key (`subjects`, `subject_id`, `empty_subjects`, `subject_pdfs`,
`open_in_book`, `format: "book"` …) and notification field stays as it was.
Show the label values the server sends; the app holds no words of its own. Each PDF also says whether staff, parents and students may read it; a
list never shows one the reader may not open, and every count counts only
those.

| | |
|---|---|
| `GET /smart-class/modules` | the Smart class tile: the sub-modules this person may use |
| `GET /elibrary/home` | labels, tabs, the class picker, `can_download` |
| `GET /elibrary/classes` | the E-library classes alone (the same as `picker.options` in `/elibrary/home`) |
| `GET /elibrary/subjects?kind=class&class_id=` | an E-library class's subjects |
| `GET /elibrary/subjects?kind=general` | general subjects (no class) |
| `GET /elibrary/subjects/{id}/chapters` | a subject's chapters with their topics — class or general subject |
| `GET /elibrary/chapters/{id}/documents` | the PDFs on the chapter with no topic ("whole chapter") |
| `GET /elibrary/topics/{id}/documents` | the topic's PDFs |
| `GET /elibrary/subjects/{id}/documents?q=&page=&per_page=` | a general subject's own PDFs (on no chapter), paged (`per_page` up to 50, default 20) |
| `GET /elibrary/documents/{id}/file` | the PDF, `application/pdf`, inline |
| `GET /elibrary/documents/{id}/cover` | the cover image, or `404` when it has none |
| `GET /elibrary/documents/{id}/book` | a flip book's manifest: its pages and contents (2026-11-20) |
| `GET /elibrary/documents/{id}/pages/{n}` | one page of a flip book, `image/webp` (2026-11-20) |
| `GET /elibrary/subjects/{id}/icon?v=` | the subject's picture: its logo (WebP) or the default flat book (PNG) — always an image |

**`GET /smart-class/modules`** — needs no ability and never answers a licence
error: a sub-module the person may not use (licence off, or no tick) is simply
not in the list. An **empty list means no Smart class tile at all**.

```json
{ "data": {
  "title": "Smart class",
  "modules": [
    { "code": "elibrary", "label": "E-library", "status": "ready", "badge": null, "message": null }
  ] } }
```

- The whole of Smart class (E-library, Games, Quiz) is **out of the ERP and the
  app** since 2026-12-30 (ERP config `erp.withdrawn_modules`): `modules` is
  always empty, every `/elibrary/*` and `/games/*` call answers
  `403 module_disabled`, and the app draws no Smart class even if an older
  server lists it. The rest is kept for the day it comes back.

- `status` is `ready` or `coming_soon`. A `coming_soon` tile shows `badge`,
  and on tap `message` — no other buttons. `badge` and `message` are `null`
  when `ready`.

**`GET /elibrary/home`**

```json
{ "data": {
  "labels": {
    "title": "E-library", "search": "Search", "subjects": "Books", "chapters": "Chapters",
    "topics": "Topics", "whole_chapter": "Whole chapter", "open": "Open", "pages": "pages",
    "author": "Author", "language": "Language", "loading": "Opening the PDF…",
    "empty_subjects": "No books yet.", "empty_documents": "No PDFs here yet.",
    "error_open": "This PDF could not be opened. Please try again.", "download": "Download",
    "subject_pdfs": "PDFs of this book",
    "contents": "Contents", "open_in_book": "Open in flip book", "page": "Page",
    "loading_book": "Opening the flip book…",
    "error_book": "This flip book could not be opened. Please try again.",
    "zoom_in": "Zoom in", "zoom_out": "Zoom out", "fit_page": "Show the whole page"
  },
  "tabs": [ { "code": "class", "label": "Class books" }, { "code": "general", "label": "General books" } ],
  "picker": { "kind": "class", "label": "Class",
              "options": [ { "id": 3, "label": "Class V" }, { "id": 4, "label": "Class VI" } ],
              "selected_id": 3 },
  "can_download": false
} }
```

- `picker` is the same for everybody: `kind` is always `class`, `options`
  are the active E-library classes in the school's order (`id` the E-library
  class id, `label` its name); send the chosen one as `class_id`.
  `selected_id` is the first option (`null` when the school has no E-library
  class yet).
- `labels.subject_pdfs` is the heading over a general book's own PDFs
  (`/subjects/{id}/documents`) when the book also has chapters.
- Flip-book words (2026-11-20): `contents` (the Contents button and the drawn
  Contents page's heading), `open_in_book` and `page` (a chapter or topic's
  "Open in flip book · Page 18" — join them yourself), `loading_book` and
  `error_book` (as `loading` / `error_open`, for a flip book); `zoom_in`,
  `zoom_out` and `fit_page` are the tooltips of the flip view's zoom buttons.
- A tab with nothing in it is left out of `tabs` — no class subject in an
  active E-library class: only `general`; no general book: only `class`.
  No tabs at all: show `labels.empty_subjects`.
- `can_download` is the school's setting (E-library settings). When `false`,
  show no download, share or print button in the viewer; when `true`, label
  the button with `labels.download`.

**`GET /elibrary/classes`** — `data` is `picker.options`; `meta` carries
`label` and `selected_id`. The app does not need it (the home has the same);
it is kept for a picker refresh.

**Lists**

| Call | `data` |
|---|---|
| `GET /elibrary/subjects?kind=class&class_id=` | `[ { id, name, short_name, colour, icon_url, chapters_count, documents_count } ]` |
| `GET /elibrary/subjects?kind=general` | `[ { id, name, short_name, colour, icon_url, chapters_count, documents_count, subject_documents_count } ]` |
| `GET /elibrary/subjects/{id}/chapters` | `[ { id, number, name, label, whole_chapter_count, book_links, topics: [ { id, name, documents_count, book_links } ] } ]` |
| `GET /elibrary/chapters/{id}/documents` | `[ document ]` — the chapter's PDFs with no topic |
| `GET /elibrary/topics/{id}/documents` | `[ document ]` |
| `GET /elibrary/subjects/{id}/documents?q=&page=` | `[ document ]`, with `links` and `meta` (`current_page`, `last_page`, `per_page`, `total`) as other paged lists |

- `short_name` and `colour` (the card colour) may be `null`.
- `icon_url` is **never `null`**: always
  `https://<host>/api/v1/elibrary/subjects/{id}/icon?v=<version>`, and that
  call always answers an image (same Bearer token and checks as the other
  E-library calls; `404` only for a subject the reader may not open):
  - the school's **subject logo** (`image/webp`, 256 × 256, the picture kept
    whole on a see-through background) when one was uploaded on Manage
    E-library;
  - otherwise the **default flat book**, drawn by the server
    (`image/png`, 256 × 256, see-through background) in the subject's
    `colour`, or the theme copper when `colour` is `null`. The app draws
    nothing itself.
  - `v` changes whenever the subject changes (a new or removed logo, a new
    colour), so a new picture comes with a new URL — cache by the full URL.
    The answer carries `Cache-Control: private, max-age=86400` and an
    `ETag`; send `If-None-Match` with it to get `304 Not Modified`.
- `documents_count` is every PDF of the subject the reader may open (on the
  subject, its chapters and topics). A general subject's
  `subject_documents_count` is those straight on the subject — the
  `/subjects/{id}/documents` list. A general subject with `chapters_count` 0
  is just that list; with chapters, show the chapters and then the subject's
  own PDFs under `labels.subject_pdfs` (when `subject_documents_count` > 0).
- `label` is the chapter as the app shows it: `"Ch 3 · Fractions"`, or the name
  alone when the chapter has no number. `number` is a string (may be `null`).
- `whole_chapter_count` is the PDFs straight under the chapter; open them with
  `GET /elibrary/chapters/{id}/documents`. Show a "Whole chapter" row
  (`labels.whole_chapter`) above the topics only when it is above 0.
- `book_links` (2026-11-20), on every chapter and every topic, is never
  `null` — `[]` when nothing links there:
  `[ { "document_id": 12, "title": "Maths — Class 5", "page": 18 } ]`. Each is
  a ready flip book this reader may open whose contents line is linked to
  this chapter (a chapter's list leaves out lines linked to one of its
  topics) or topic; `page` is the image number the line opens. Show
  "`labels.open_in_book` · `labels.page` 18" and open the book's manifest
  (`/elibrary/documents/{document_id}/book`) at that page. One entry per book.
- No game counts here (2026-11-20, owner): E-library and Games are separate
  modules, and games open only from the Games tile and screens (see *Games*).
- Subjects, chapters and topics come in the school's order; keep it.
- `q` searches a general subject's PDFs by title, author and language.
- `kind=class` needs `class_id` (an E-library class id), else
  `422 validation_failed` on `class_id`; `kind` must be `class` or `general`
  (`422` on `kind`). An E-library class that is unknown, switched off or
  removed is `404 not_found`. `child_id` is gone — it is not read.
- `/subjects/{id}/chapters` needs no `class_id`. If one is sent for a class
  subject it must be that subject's class (`404` otherwise); for a general
  subject it is ignored.

**Document object** (every document list — PDFs and flip books together):

```json
{ "id": 77, "title": "Adding fractions", "author": null, "language": null,
  "format": "pdf",
  "cover_url": "https://<host>/api/v1/elibrary/documents/77/cover",
  "page_count": 12, "size_label": "2.4 MB", "added_label": "Added on 14 Nov 2026",
  "file_url": "https://<host>/api/v1/elibrary/documents/77/file", "book_url": null,
  "can_download": false }
```

A flip book (2026-11-20) — a scanned book uploaded as a book zip:

```json
{ "id": 12, "title": "Maths — Class 5", "author": "", "language": "English",
  "format": "book",
  "cover_url": "https://<host>/api/v1/elibrary/documents/12/cover",
  "page_count": 180, "size_label": null, "added_label": "Added on 20 Nov 2026",
  "file_url": null, "book_url": "https://<host>/api/v1/elibrary/documents/12/book",
  "can_download": false }
```

- `format` is `pdf` or `book` (2026-11-20). Both open in the app's flip view: a
  `pdf` from `file_url` (the app draws each page itself), a `book` from
  `book_url` (the manifest, below). A `book` has `file_url` and `size_label`
  `null` and `can_download` always `false`.
- A list only ever holds **ready** books — one still uploading or waiting for
  its contents check is never listed or counted.

- `cover_url` is always there; it answers `404` when the PDF has no cover —
  show a PDF icon then.
- `page_count` may be `null` (not counted). `size_label` and `added_label`
  are made by the server, in the reader's language; show them as they are.
- `file_url` and `cover_url` need the same `Authorization: Bearer` header as
  every call. Keep the PDF for the session only (do not store it on the
  phone).

**The file** — `GET /elibrary/documents/{id}/file` streams
`application/pdf` (`Content-Disposition: inline`, `Cache-Control: no-store`).
Each open is logged for the school's E-library report as opened from the app
— the same person opening the same PDF again within 30 minutes counts once,
so retries and range reads are safe.

**A flip book** (2026-11-20) — `GET /elibrary/documents/{id}/book`:

```json
{ "data": { "id": 12, "title": "Maths — Class 5", "page_count": 180,
  "pages": [
    { "n": 1, "url": "https://<host>/api/v1/elibrary/documents/12/pages/1",
      "width": 1600, "height": 2263, "is_contents_page": false },
    { "n": 3, "url": "…/pages/3", "width": 1600, "height": 2263, "is_contents_page": true }
  ],
  "contents": [
    { "title": "Chapter 1 — Numbers", "printed_page": "1", "page": 7, "level": 1 },
    { "title": "1.1 Place value", "printed_page": "2", "page": 8, "level": 2 }
  ] } }
```

- `pages` are in order; `n` is the image number (the page's place in the
  book, from 1). Only pages already on the server are listed, and
  `page_count` is how many are listed — while the school adds a second part
  to a book, its new pages appear only once they have arrived.
- `width` / `height` are the picture's pixels: keep that space before the
  picture loads. Fetch `url` (same Bearer header) only for pages near the
  one shown (±3) and keep them for the session only.
- `is_contents_page: true` — draw the app's own Contents page there instead of
  the picture: `contents`, `level` 2 indented, `printed_page` on the right
  (may be `null`), every line tappable → the page whose `n` is its `page`.
  The **Contents** button jumps to the first such page; no contents page
  and no `contents` → no Contents button.
- `contents` holds only lines the school has checked, and only lines whose
  page is listed.
- The manifest logs the open for the E-library report (from the app; the same
  person opening the same book again within 30 minutes counts once). Pages
  log nothing.

**A page** — `GET /elibrary/documents/{id}/pages/{n}` streams `image/webp`
with `Cache-Control: private, max-age=86400`. A page not on the server (yet)
is `404`.

**Not found.** An E-library class, subject, chapter, topic or PDF the person
may not open — one not meant for their audience (staff / parents / students),
one switched off or removed, or one under an E-library class switched off —
answers `404 not_found`, exactly as one that never existed. So does a PDF
whose file is missing on the server, and a class subject asked for
`/documents`. A flip book's `/book` and `/pages/{n}` follow the same rules,
and are also `404` for a PDF and for a book not ready yet; a book's `/file`
is `404` (it has no PDF).

**Errors.** With `smart_class` or `smart_elibrary` off in the licence, every
`/elibrary/*` call answers `403 module_disabled` with `details.module` the
switch that is off (`smart_class` before `smart_elibrary`) — hide the
E-library; `/smart-class/modules` just leaves it out. Without the tick —
`elibrary.view`, or `elibrary.child` for a parent, on the token **and** the
role — `403 missing_ability`.

**Language.** Words come in the server's language (`APP_LOCALE`, English by
default, Hindi `hi` where a school sets it). There is no per-person language
on the API yet; the app sends nothing for it.

**Notification** `elibrary.added` — see *Notifications* above for `data` and
the push.

### Games `[games.view]`; a parent `[games.child]`

**Switched off since 2026-12-30** (ERP config `erp.withdrawn_modules`): every
`/games/*` call answers `403 module_disabled`, for every school. What follows
is kept for the day it comes back.

Smart class games (2026-11-20): a game is a zip the school uploads (one HTML
start page plus pictures, sounds, CSS/JS). It is played **in the app only**:
the app downloads the zip, unzips it on the phone and opens the start page in
a WebView. Games hang on the E-library tree — E-library class → book →
chapter → topic (a general book may hold games on the book itself) — and the
same "who can play it" ticks decide (staff / parents / students). A parent
plays as the chosen child.

| Call | Gives back |
|---|---|
| `GET /games/home` | `{ data: { classes: [ { id, name } ], has_general } }` |
| `GET /games/books?class_id=` | `{ data: [ book ] }` — a class's books with games |
| `GET /games/books?general=1` | `{ data: [ book ] }` — general books with games |
| `GET /games/books/{id}/chapters` | `{ data: [ { id, number, name, label, game_count, games_total, topics: [ { id, name, game_count } ] } ] }` |
| `GET /games/books/{id}/icon` | the book's picture (the same as the E-library's) |
| `GET /games?subject_id=&chapter_id=&topic_id=` | `{ data: [ game ] }` — the games at exactly that level |
| `GET /games/{id}` | `{ data: game to play }` |
| `GET /games/{id}/zip` | the zip |
| `GET /games/{id}/cover` | the cover picture |
| `POST /games/{id}/plays` | `201 { data: { id } }` saved, or `204` not kept |

**Home.** `classes` are the E-library classes (school order) holding at least
one game this person may play; `has_general` says whether any general book
does. Show a class picker plus "General books" when `has_general`.

**Book** (`/games/books`):

```json
{ "id": 7, "name": "Mathematics",
  "icon_url": "https://<host>/api/v1/games/books/7/icon?v=1763616000.2",
  "game_count": 3, "book_game_count": 0 }
```

- Only books holding a playable game are listed, in the school's order.
- `game_count` is **every** playable game of the book — on the book, its
  chapters and topics together. `book_game_count` is the ones straight on the
  book (no chapter; only general books have these) — the same number as
  `game_count` minus the chapter and topic counts.
- `icon_url` is never `null`; fetch it with the Bearer header.
- One of `class_id` or `general=1` is needed (`422 validation_failed` on
  `class_id` otherwise). An E-library class that is unknown or switched off is
  `404`; a class with no games is `{ "data": [] }`.

**Chapters** (`/games/books/{id}/chapters`): only chapters holding a playable
game, each with only its topics holding one.

- chapter `game_count` = the games on the **whole chapter** (no topic) — the
  set `GET /games?subject_id=&chapter_id=` (no `topic_id`) returns;
- `games_total` = the chapter and its topics together;
- topic `game_count` = that topic's games;
- `label` is `"Ch 3 · Fractions"`, or the name alone without a number.

A book that is unknown, switched off or under a switched-off class is `404`.

**Game in a list** (`/games?...`):

```json
{ "id": 41, "title": "Add them up",
  "cover_url": "https://<host>/api/v1/games/41/cover?v=1763616000",
  "book": { "id": 7, "name": "Mathematics" },
  "chapter": { "id": 12, "name": "Fractions" },
  "topic": { "id": 30, "name": "Adding" },
  "updated_at": "2026-11-20T11:00:00+05:30" }
```

- `subject_id` is required. `chapter_id` and `topic_id` pick the level:
  none → the games on the book itself; `chapter_id` → the whole chapter;
  `chapter_id` + `topic_id` → the topic. A `topic_id` without `chapter_id` is
  `422`.
- `chapter` / `topic` are `null` when the game is not on one.
- `cover_url` is `null` when the game has no cover — show the app's own
  picture.
- `updated_at` is ISO 8601 in IST.

**Game to play** (`/games/{id}`):

```json
{ "data": { "id": 41, "title": "Add them up", "cover_url": null,
  "zip_url": "https://<host>/api/v1/games/41/zip",
  "sha256": "9f2c…(64 hex)…",
  "file_size": 1834221,
  "entry_path": "index.html",
  "school": { "name": "Test School",
              "logo_url": "https://<host>/api/v1/sign-in/logo?v=1763600000" },
  "updated_at": "2026-11-20T11:00:00+05:30" } }
```

- `sha256` is the hex SHA-256 of exactly the bytes `/games/{id}/zip` sends —
  cache the unzipped game by it; a new `sha256` means a new file.
- `file_size` is the zip's size in bytes.
- `entry_path` is the start page, relative to the zip root.
- `school` is for `window.SchoolGame.school`: `logo_url` is the school logo
  on this server (fetch it with the Bearer header and hand the game a data
  URI), `null` when the school has none — the game then shows its own header.
- There is no `labels`: the app uses its own words.

**The zip** — `GET /games/{id}/zip` streams `application/zip`
(`Content-Disposition: attachment`, `Cache-Control: private`,
`X-Content-Type-Options: nosniff`). When unzipping, refuse `..` and absolute
paths, and skip junk (`__MACOSX/`, `.DS_Store`, `Thumbs.db`, `desktop.ini`,
`._*`).

**The cover** — `GET /games/{id}/cover` streams the picture (`image/webp`,
`Cache-Control: private, max-age=3600`, `nosniff`); `404` when the game has
none.

**The SchoolGame bridge** (in the app, not the API). Before the start page
runs, the app adds a `<script>` at the top of `<head>`:

```js
window.SchoolGame = {
  school: { name, logo },     // from `school`; logo = a data URI
  student: { name },          // the chosen child (parent) or the person
  start() { … },              // the game calls it when play begins
  finish({ score, max, stars }) { … }   // the game calls it at the end
};
```

`start()` and `finish()` go to the JavaScript channel `SchoolGameChannel`;
on `finish` the app posts the play (below). A game that never calls
`finish` still plays — the school's Game report shows "No score from this
game" for it. Also add the Content-Security-Policy `<meta>` (games plan
9.2a) and give the WebView no token or cookie.

**A play** — `POST /games/{id}/plays`:

```json
{ "student_id": 501, "score": 8, "max": 10, "stars": 4,
  "started_at": "2026-11-20T10:05:09" }
```

- Every field may be left out (send only what the game gave). `student_id`
  integer; `score`, `max` numbers; `stars` integer; `started_at` local IST
  with no zone. A wrong type is `422 validation_failed`. Nothing else in the
  body is read.
- **Saved** — `201 { "data": { "id": 9001 } }` — only for a parent playing as
  their **own** child (`student_id` one of their children). The server cleans
  the numbers: below 0 → 0, `score` above `max` → `max`, `stars` 0–5,
  `started_at` in the future or not a date is dropped. Every play is its own
  row.
- **Not kept** — `204`, no body — staff, a student login, or a parent who
  sent no `student_id`. Only parents need to post.
- Another family's child is `403 forbidden`. A game the person may not play
  is `404`.
- Throttled to **30 a minute per login** (`429` after).

**Not found.** A class, book, chapter, topic or game the person may not play
— not for their audience, switched off, removed, or under something switched
off — answers `404 not_found`, exactly as one that never existed. So does a
game whose zip is missing on the server.

**Errors.** With `smart_class` or `smart_games` off in the licence, every
`/games/*` call answers `403 module_disabled` with `details.module` the switch
that is off (`smart_class` before `smart_games`) — hide Games;
`/smart-class/modules` leaves it out. Without the tick — `games.view`, or
`games.child` for a parent, on the token **and** the role —
`403 missing_ability`.

**Notification** `games.added` — "New game", opens `/smart-class/games`; the
same `data` keys as `elibrary.added`.

### Accounts `[accounts.view]`, reports `[accounts.reports]`, vendors `[accounts.vendors]`

Read only, for the principal's and the accountant's app (M10-08). Entering,
approving and cancelling vouchers stays at the desk. Accounts belong to the
**fees** licence module: a school whose licence switches fees off loses every
`accounts.*` ability, and these routes answer `403 missing_ability`.

| | |
|---|---|
| `GET /accounts/summary` | today's cash and bank balances, this month's income against expense, vouchers waiting for approval, what vendors are owed `[accounts.view]` |
| `GET /accounts/vouchers?from&to&type&status&ledger` | the day book, newest first, paged `[accounts.view]` |
| `GET /accounts/vouchers/{id}` | one voucher with its lines `[accounts.view]` |
| `GET /accounts/reports/{report}?from&to&ledger` | one account report, in the shape the screen draws `[accounts.reports]` |
| `GET /accounts/vendors?q` | vendors with what is still owed and the oldest bill's age, paged `[accounts.vendors]` |

**Dates follow the school's current academic session**. With no `from`/`to` sent: a report runs
from the session's first day to today; the voucher list shows today; the
summary's `as_of` is today (the session's last day once it is over). Any `from`/`to` may
still be sent, inside or outside the session.

**Money is a two-decimal string** (`"41600.00"`), never a number: add it with
a decimal type, not a float. Balances are **debit positive** — cash, bank,
assets and expenses come out positive; income, liabilities and what the school
owes a vendor negative. Where a balance is shown, `side` (`Dr` / `Cr`) is sent
beside it; show the magnitude with its side, as an account book does.

**Summary.** `pending_approvals` counts vouchers that are `pending`; their
amounts are in no balance until they are approved. `this_month` runs from the
1st to today. `vendors.payable` is open bills less advances paid ahead.

```json
{
  "data": {
    "as_of": "2026-10-02",
    "money": {
      "cash": "800.00", "bank": "41600.00",
      "ledgers": [ { "id": 41, "name": "Cash", "kind": "cash", "balance": "800.00", "side": "Dr" },
                   { "id": 43, "name": "SBI Current A/c", "kind": "bank", "balance": "41600.00", "side": "Dr" } ]
    },
    "this_month": { "label": "October 2026", "income": "1500.00", "expense": "700.00", "surplus": "800.00" },
    "pending_approvals": 1,
    "vendors": { "payable": "40000.00", "open_bills": "40000.00", "advances": "0.00", "owed_to": 1 }
  }
}
```

**Vouchers.** With no `from`, the day book is **today**; `to` defaults to
`from`. `type` is `RV` receipt, `PV` payment, `CV` contra, `JV` journal, `PU`
purchase, `SV` sales; `status` is `posted`, `pending`, `rejected` or
`cancelled`; `ledger` is a ledger id the voucher touches. Dates are
`YYYY-MM-DD` (anything else is `422 validation_failed`). Every status is
listed: a cancelled voucher stays in the book, marked, and so does the
reversal that undid it.

```json
{
  "data": {
    "id": 812, "number": "PV/2026-27/0042", "type": "PV", "type_label": "Payment",
    "date": "2026-09-10", "status": "cancelled", "narration": "September bill", "amount": "8400.00",
    "party": null, "source_type": null, "reversal_of_id": null,
    "reversed_by": { "id": 815, "number": "PV/2026-27/0043" },
    "created_by": { "id": 3, "name": "R. K. Gupta" }, "approved_by": null, "approved_at": null,
    "cancelled": { "at": "2026-10-02T04:30:00+00:00", "reason": "Entered twice" },
    "lines": [
      { "ledger": { "id": 57, "name": "Electricity" }, "debit": "8400.00", "credit": "0.00", "narration": null },
      { "ledger": { "id": 43, "name": "SBI Current A/c" }, "debit": "0.00", "credit": "8400.00", "narration": null }
    ],
    "created_at": "2026-09-10T05:12:00+00:00"
  }
}
```

`lines`, `reversed_by` and `approved_by` come on the single read only. Another
school's voucher is `404`. A mistake is never edited: it is cancelled (a
reversal voucher with its own number) and entered again.

**Reports.** `{report}` is one of `income-expenditure`, `receipts-payments`,
`trial-balance`, `balance-sheet`, `cash-book`, `bank-book`,
`ledger-statement`, `month-wise`, `expense-by-category`, and Tally's own
(M10-72 .. M10-76): `group-summary`, `group-vouchers`, `columnar`,
`outstanding-payables`, `outstanding-receivables`, `cash-flow`, `funds-flow`,
`ratio-analysis`; anything else is `404`. `group` (a group id) is
**required** for `group-summary` and `group-vouchers`; `columnar` takes
`group` or `ledger` and, like `cash-flow`, at most twelve months.
`outstanding-*` are as of `to`.

`balance-sheet`, `income-expenditure` and `trial-balance` come in Tally's
layout: rows nest under groups. A row may carry `group_id` (open that
group's `group-summary`), `depth` (0 = a primary group; indent by it),
`node` and `parents` (fold a group: hide rows whose `parents` hold a closed
node), `voucher_id` and `date` (the voucher a line belongs to) and `note`.
A column with `"balance": true` holds a debit-positive amount to show as
`12,500.00 Dr` / `Cr`. A two-sided report (balance sheet, income &
expenditure, funds flow) also sends `sides`: a list of parts, each
`{left: {label, rows, total}, right: {label, rows, total}}` - the same rows
as `rows`, laid out the way Tally prints them. `from` / `to` default to this financial year so far (1 April to
today). The trial balance and the balance sheet are **as of `to`**; the
month-wise comparison is the financial year `from` falls in. `ledger` picks
the cash or bank ledger of a book (all cash ledgers together when omitted) and
is **required** for `ledger-statement` (`422 domain_refusal`, "Pick a
ledger."). A range over ten years, or `from` after `to`, is `domain_refusal`
with the field in `errors`.

The answer is the same table the screen, its Excel sheet and its PDF are drawn
from — draw it, do not recompute it:

```json
{
  "data": {
    "report": "trial-balance", "from": "2026-04-01", "to": "2026-10-02", "ledger_id": null,
    "title": "Trial balance", "period": "As of 02/10/2026",
    "summary": [ { "label": "Debit total", "amount": "150300.00", "text": null, "tone": "ink", "side": false } ],
    "columns": [ { "label": "Ledger", "align": "left", "money": false }, { "label": "Group", "align": "left", "money": false },
                 { "label": "Debit", "align": "right", "money": true }, { "label": "Credit", "align": "right", "money": true } ],
    "rows": [
      { "kind": "heading", "cells": ["Assets", null, null, null], "ledger_id": null, "status": null },
      { "kind": "row", "cells": ["Cash", "Cash in hand", "800.00", null], "ledger_id": 41, "status": null },
      { "kind": "total", "cells": ["Total", null, "150300.00", "150300.00"], "ledger_id": null, "status": null }
    ]
  }
}
```

- `rows[].kind` is `heading` (a section), `group` (a group inside it), `row`,
  `subtotal`, `total` or `note`. A money cell is a two-decimal string or
  `null` for an empty cell; `cells` lines up with `columns`.
- `ledger_id` on a row is the ledger it names — open its
  `ledger-statement` for a drill-down. `status` is `cancelled` on a book line
  of a cancelled voucher.
- **The books page** (`cash-book`, `bank-book`, `ledger-statement`): `rows`
  is the opening balance, one page of lines (`page`, `per_page`, 100 at most),
  then the period's totals and the closing balance; `meta` carries
  `current_page`, `last_page`, `per_page` and `total` (lines in the period).
  The other reports come whole, with no `meta`.

**Vendors.** Removed vendors are left out; `q` searches the name.

```json
{
  "data": [
    {
      "id": 88, "name": "Sharma Stationers", "phone": "9876543210", "gstin": "08ABCDE1234F1Z5",
      "outstanding": { "bills": "40000.00", "advances": "0.00", "net": "40000.00" },
      "oldest_bill": { "date": "2026-02-15", "age_days": 229 }
    }
  ],
  "links": { … }, "meta": { … }
}
```

`outstanding` counts open items — bills not yet paid in full and advances not
yet adjusted — from **every** financial year. `oldest_bill` is `null` when no
bill is open; its age counts from the bill's own date, so a new financial year
does not reset it.

### Store `[inventory.view]`, still out and still to give `[inventory.entry]`, asking `[inventory.request]`

The school's store (inventory) on the app (M19-14): what each store holds,
what is running low, what staff still have out, the sets still to give to
students — read only — and a teacher asking the store for items. Stock in,
stock out, selling and handing over stay at the desk, where the size is
chosen against what is on the shelf. The store has its own **inventory**
licence module: without it every `inventory.*` ability goes, and these
routes answer `403 missing_ability`.

| | |
|---|---|
| `GET /inventory/stock?store&category&low&q` | every item size in every store, low stock first, paged; the summary tiles and the filter lists ride along `[inventory.view]` |
| `GET /inventory/stock/low?store&category&q` | only the rows at or below "Remind me below", paged `[inventory.view]` |
| `GET /inventory/stock/items/{item_variant_id}/movements?store` | one size in one store, with its latest 20 movements `[inventory.view]` |
| `GET /inventory/still-out?store&staff&department&late&q` | things that come back (lab, sports) not all back yet, late first, paged `[inventory.entry]` |
| `GET /inventory/still-to-give?class&section&set&item&flagged&q` | items of a set a student paid for in fees and has not been given, paged `[inventory.entry]` |
| `GET /inventory/my-asks` | what this person asked the store for, newest first (the last 30) `[inventory.request]` |
| `GET /inventory/my-asks/items?q` | items that may be asked for, by name or code (two letters or more) `[inventory.request]` |
| `POST /inventory/my-asks` | ask the store for items `[inventory.request]` |
| `POST /inventory/my-asks/{id}/cancel` | take one's own request back, before anything is given `[inventory.request]` |

**Quantities are three-decimal strings** (`"8.000"`) in the item's own unit
(`unit`: `pcs`, `box` …); add them with a decimal type. **Money comes only
with `inventory.reports`**: `value` (two decimals, at average cost) is on a
stock row and in `summary` for such a token, and the key is simply not there
for anybody else — a store keeper never sees what stock is worth. Dates are
`YYYY-MM-DD`.

**Stock.** `store` and `category` are ids (the lists come back as `stores`
and `categories`, the screen's own); `low=1` keeps only the low rows; `q`
searches the item name, code and size. `per_page` is 50 by default, 100 at
most. A size never stocked anywhere still shows, at zero, with `store: null`.
`low` is true at or below `remind_below` (null when not set).

```json
{
  "data": [
    {
      "item_variant_id": 31, "item": { "id": 12, "name": "Chalk", "code": null },
      "size": null, "category": "Stationery", "unit": "pcs",
      "store": { "id": 1, "name": "Main store" },
      "qty": "8.000", "remind_below": "10.000", "low": true, "last_moved_on": "2026-10-08",
      "value": "160.00"
    }
  ],
  "links": { … }, "meta": { … },
  "summary": { "items": 3, "low": 1, "out_of_stock": 0, "value": "410.00" },
  "stores": [ { "id": 1, "name": "Main store" }, { "id": 2, "name": "Lab room" } ],
  "categories": [ { "id": 4, "name": "Stationery" } ]
}
```

`summary` is the Stock screen's tiles for the store chosen (all stores
without one): `items` set up, rows `low`, rows `out_of_stock`. `/stock/low`
is the same rows with `low=1`, without the summary and lists.

**Movements.** `store` is **required** (`422` without it). A store that has
never held that size, or a size that does not exist, is `404`. The answer is
the row as above plus `movements`, newest first: `qty` is signed (`"12.000"`
in, `"-4.000"` out), `balance_after` is what the store held after it, `type`
is the screen's own word (`Stock in`, `Stock out`, `Sold`, `Returned`,
`Damaged or lost` …). A mistake is never edited: it is corrected with an
opposite entry, and **both** stay in the list — `corrected: true` marks the
entry that was undone.

```json
{
  "data": {
    "item_variant_id": 31, "item": { "id": 12, "name": "Chalk", "code": null }, "qty": "8.000",
    "movements": [
      { "date": "2026-10-08", "number": "OUT/2026-27/0001", "type": "Stock out", "qty": "-4.000", "balance_after": "8.000", "corrected": false },
      { "date": "2026-10-08", "number": "IN/2026-27/0001", "type": "Stock in", "qty": "12.000", "balance_after": "12.000", "corrected": false }
    ]
  }
}
```

**Still out.** One row per thing given out that comes back. It is held by a
member of staff (`staff`) or a department (`department`, its code and name) —
one of the two, the other `null`. `late=1` keeps only those past
`due_back_on`; `staff` is a staff id, `department` a department code, `q`
searches the item. No money.

```json
{
  "data": [
    {
      "id": 7, "item": { "id": 14, "name": "Beaker" }, "item_variant_id": 33, "size": null, "unit": "pcs",
      "store": { "id": 2, "name": "Lab room" },
      "staff": { "id": 5, "name": "Asha Verma" }, "department": null,
      "given_on": "2026-10-08", "due_back_on": "2026-10-10", "late": true,
      "qty_given": "2.000", "qty_back": "0.000", "still_out": "2.000",
      "entry": { "id": 41, "number": "OUT/2026-27/0003" }
    }
  ],
  "links": { … }, "meta": { … }
}
```

**Still to give.** One row per item of a paid-for set. **`class` and
`section` are two separate filters** (ids, this session's enrolment) — send
either or both; `section` alone is that section of every class. `set` and
`item` are ids, `flagged=1` keeps the rows the school should look at, `q`
finds a student by name or admission number. `size` is the size noted for
the child, `null` until one is noted. `flag` is `receipt_cancelled` or
`refunded` (with `flag_note`), else `null`. A set paid for last session and
not yet given **stays listed** after the rollover, under the student's new
class. No money: it was paid in fees.

```json
{
  "data": [
    {
      "id": 90,
      "student": { "id": 201, "name": "Riya Sharma", "admission_no": "2026/014",
                   "class": { "id": 5, "name": "Class V" }, "section": { "id": 1, "name": "A" } },
      "set": { "id": 3, "name": "Class 5 kit" }, "item": { "id": 18, "name": "School shirt" }, "unit": "pcs",
      "item_variant_id": null, "size": null,
      "qty_due": "2.000", "qty_given": "0.000", "still_to_give": "2.000",
      "fee_receipt_no": "R/2026-27/0007", "flag": null, "flag_note": null
    }
  ],
  "links": { … }, "meta": { … }
}
```

**Asking for items.** Only the person's own requests, ever. The school
switches asking on or off (Store setup → Settings): `GET /inventory/my-asks`
says which in `asking_is_on`, and gives `department_code`, the department of
their staff record, to start the form with. `/my-asks/items?q` is the item
picker: each item's `sizes` (`item_variant_id`, `size`) are listed only when
it has more than one. No stock, no money.

```
POST /inventory/my-asks
{ "department_code": "SCIENCE", "needed_by": "2026-10-12", "note": "For the 7-B practical",
  "lines": [ { "item_id": 14, "item_variant_id": null, "qty": "3" } ] }
```

`department_code` may be left out by somebody with a staff record (they ask
for themselves); `needed_by` cannot be in the past; 1 to 30 lines; `qty` more
than zero, up to three decimals, in the item's unit. A broken field is
`422 validation_failed` with the field (`lines.0.qty`); asking switched off,
an item no longer on the list or a department that does not exist is
`422 domain_refusal`. The answer is `201` with the request:

```json
{
  "data": {
    "id": 12, "number": "ASK/2026-27/0001", "status": "waiting", "status_label": "Waiting",
    "asked_on": "2026-10-08", "needed_by": "2026-10-12",
    "department": { "code": "SCIENCE", "name": "Science" }, "note": "For the 7-B practical",
    "refused_reason": null, "can_cancel": true,
    "lines": [ { "id": 30, "item": { "id": 14, "name": "Beaker" }, "item_variant_id": null, "size": null, "unit": "pcs",
                 "qty": "3.000", "qty_given": "0.000", "still_to_give": "3.000" } ]
  }
}
```

`status` is `waiting`, `part_given`, `given`, `refused` or `cancelled`; show
`status_label`. The store may give part now and the rest later. The asker
gets a notification (`/notifications`), and a push with the app on a phone
(`inventory.request.decided`), when it is given or refused. On the app the
screen is **Ask the store**, shown with the `inventory.request` tick. Cancel is
only for their own request while nothing has been given (`can_cancel`);
anything else is `422 domain_refusal`.

### Store approvals `[inventory.approve]` and/or `[inventory.entry]`

What waits in the store for this person, and acting on it from the phone
(owner, 2026-12-13). Who may approve is the same two ticks on Settings →
Permissions, on both tabs: **Store approvals** (`inventory.approve` — orders
to a shop, write-offs, stock counts) and **Give items asked for**
(`inventory.entry` — items staff asked the store for). With the Inventory
module off in the licence every call is `403 module_disabled`; a token with
neither ability is `403 missing_ability`. Every action is the website's own
— no rule of the phone's — and a rule that says no (already decided, the
stock is no longer there) is `422 domain_refusal` with a plain sentence.

| | |
|---|---|
| `GET /inventory/approvals` | everything waiting, oldest first, a section per kind |
| `POST /inventory/approvals/orders/{id}/pass` | `[inventory.approve]` |
| `POST /inventory/approvals/orders/{id}/refuse` | `[inventory.approve]`; body `reason` (required, up to 300) |
| `POST /inventory/approvals/requests/{id}/give` | `[inventory.entry]`; body optional `lines: [{line_id, qty}]` |
| `POST /inventory/approvals/requests/{id}/refuse` | `[inventory.entry]`; body `reason` (required) |
| `POST /inventory/approvals/write-offs/{id}/approve` | `[inventory.approve]` |
| `POST /inventory/approvals/write-offs/{id}/reject` | `[inventory.approve]`; body `reason` (required) |
| `POST /inventory/approvals/counts/{id}/approve` | `[inventory.approve]` |
| `POST /inventory/approvals/counts/{id}/reject` | `[inventory.approve]`; body `reason` (required) |

```json
GET /inventory/approvals
{
  "data": {
    "orders": [
      {
        "id": 12, "kind": "order", "title": "Order to Sharma Stationers", "subtitle": "ORD/2026-27/0012 · 1 item",
        "by": { "id": 7, "name": "Ravi Kumar", "photo_url": null },
        "at": "2026-12-13T10:02:00+05:30", "amount": 1500.0, "store": "Main store",
        "needed_by": "2026-12-20", "note": "Before the exams",
        "lines": [ { "item": "Chalk", "size": null, "qty": 300.0, "unit": "pcs", "rate": 5.0, "amount": 1500.0, "in_stock": 20.0 } ],
        "can_approve": true, "can_refuse": true
      }
    ],
    "requests": [
      {
        "id": 30, "kind": "request", "title": "Asha Verma asked for 2 items", "subtitle": "ASK/2026-27/0030 · Waiting",
        "by": { "id": 41, "name": "Asha Verma", "photo_url": "https://…/api/v1/staff/9/photo" },
        "at": "2026-12-12T09:15:00+05:30", "amount": null, "store": null, "needed_by": "2026-12-15", "note": "For the lab",
        "lines": [
          { "line_id": 55, "item": "Chalk", "size": null, "qty": 5.0, "unit": "pcs", "rate": null, "amount": null, "in_stock": 20.0 },
          { "line_id": 56, "item": "Shirt", "size": null, "qty": 1.0, "unit": "pcs", "rate": null, "amount": null, "in_stock": null }
        ],
        "can_approve": true, "can_refuse": true
      }
    ],
    "write_offs": null,
    "counts": null
  }
}
```

- A section is **`null`** when the token may not act on it (`orders`,
  `write_offs`, `counts` need `inventory.approve`; `requests` needs
  `inventory.entry`), else a list — `[]` when nothing waits.
- `kind` is `order`, `request`, `write_off` or `count`; `title` and
  `subtitle` are ready to show ("Write-off: 3 items", "Stock count: Main
  store"). `at` is when it started waiting (an order: placed; a request:
  asked; a write-off: entered; a count: sent), ISO 8601 on the school's clock.
  `amount` is rupees as a number (`null` for requests and counts). `store` is
  `null` for a request (it is given from the default store). `needed_by` is a
  request's date needed, an order's "send by" date, else `null`.
- `lines[]`: `qty` and `in_stock` in the line's `unit` — `in_stock` is what
  the store holds now (for a count, what the books said when the count began,
  and `qty` is what was found; only the lines counted differently are
  listed). A **request** line also carries `line_id`, and its `qty` is what
  is **still to give** on it; `size: null` with `in_stock: null` means the
  teacher did not pick a size of an item that has several.
- `can_approve` / `can_refuse`: whether this person may act on it now.
- **Give**: with no `lines`, every line still to give is given exactly as
  asked, from the default store, today — one Stock out, as on the website's
  Asked for page. With `lines: [{line_id, qty}]` only those lines, `qty` in
  the item's own unit (part now, the rest stays waiting). A line whose size
  was not picked: `422` "Choose the size on the website: Shirt comes in more
  than one size." More than is left on a line, or than the store holds: `422`.
- Every action answers `{"message": "…", "data": <the item, as it is now>}`
  — after an action `can_approve` / `can_refuse` are `false` unless part of a
  request is still to give.
- A write-off id that is any other kind of entry is `404`.
- The notifications `inventory.order.waiting`, `inventory.request.asked` and
  `inventory.approval.waiting` (see *Notifications*) carry `extra.kind`
  (`order`, `request`, `write_off`, `count`) and `id` in their push, to open
  the item here.

### School assistant `[chatbot.use]`

The Help chat (the chatbot): the same answers as the web's chat window, from
the same server code, under the same role and classes. A parent's questions
are answered about their own children only. A student's login is `403`.
The licence module **chatbot** off is `403 module_disabled`.

`POST /chatbot/ask` — `{ "text": "who was absent in 5 A yesterday" }`
(required, at most 300 letters; any language):

```json
{
  "data": {
    "type": "table",
    "outcome": "answered",
    "language": "en",
    "text": "3 students were absent in 5 A on 27 Nov 2026.",
    "summary": "3 students were absent in 5 A on 27 Nov 2026.",
    "columns": ["name", "roll_no", "is_rte"],
    "rows": [["Aarav Sharma", "4", "0"], ["Diya Verma", "11", "1"], ["Kabir Singh", "19", "0"]],
    "total": 3,
    "truncated": false,
    "steps": [],
    "links": [],
    "tips": [],
    "suggestions": [],
    "related": [],
    "corrected_to": null,
    "log_id": 812,
    "can_vote": true
  }
}
```

- `type` (2026-11-28) — `"table"` for a data answer, `"text"` for every other
  reply. Only a `"table"` reply carries `summary`, `columns`, `rows`, `total`
  and `truncated`; ignore them otherwise.
- `summary` — one line above the table, in the language asked (the same as
  `text`). `columns` are English names (`roll_no`, `class_name`, `section_name`) in
  every language — show them with `_` as a space, first letter capital.
- `rows` — one list per row, in the order of `columns`; every value is a
  string (`""` for none). Dates come as `dd/mm/yyyy`. At most 500 rows. Draw
  the first 50 and offer **Show all**; scroll the table sideways, never wrap
  it into cards.
- A column named **`is_rte`** is not a column to draw: `"1"` puts the RTE
  badge beside that row's student name (the first column with `name` in it).
- `total` — rows found; `truncated` `true` when there may be more than were
  sent (ask about one class to see fewer).
- `language` (2026-11-28) — on **every** reply: the language its text is
  written in — `en`, `hi-Latn` (Hindi in English letters), `hi` (Hindi), or
  another code. Table headers, page names and links stay English.
- `outcome` — `answered`, `suggested` ("Did you mean": pick one of
  `suggestions`), `clarify` (the bot asks back — which class, which student),
  `denied` (not in this person's role), `unanswered`.
- `steps` (`text`, `url` or `null`), `links` (`label`, `url`), `tips`,
  `related` (`key`, `label`) — a how-to answer, as the web shows it. `url`s are
  the web's own pages (`/students/...`); open them in the browser or ignore them.
- `log_id` — this reply's question, for `pick` and `feedback`. `can_vote` —
  show 👍 / 👎 only when `true`.

`POST /chatbot/pick` — `{ "log_id": 812, "key": "attendance-mark" }`: the
person tapped a "Did you mean" choice (`suggestions[].key`) or a related
answer (`related[].key`). Answers as `/chatbot/ask`. Another person's
`log_id` is `404`.

`POST /chatbot/feedback` — `{ "log_id": 812, "helpful": true }` →
`{ "data": { "log_id": 812, "helpful": true } }`. Once per reply. 👍 on a data
answer lets the bot answer the same question again without asking the AI.

- `ask` and `pick` allow 30 a minute per person; more is `429`.
- Never cache an answer on the phone and show it again later — figures
  change, and so may what this person may see.

### Staff chat `[chat.use]`; groups `[chat.create_group]`; files `[chat.send_files]`

WhatsApp-style chat between members of staff — one-to-one and groups, with
ticks, unread counts, reply, edit, delete and files. The same chats as the
website's **Chat** page: one sent on the phone shows on the web, and one read
on the web is read on the phone. Everything is under `/chat`.

**Who.** Every route needs `chat.use`, which only staff roles have (all staff
roles by default; a person's own Login access can block it). A parent's or
student's token never carries it: `403 missing_ability`. A token signed in
before `chat.use` was taken away still gets `403` — the role decides, not the
token. A chat the person was never in is `403` (`"You are not in this chat."`).
Somebody who **left** a group (or was removed) still opens it and reads up to
the moment they left, but cannot send (`can_send: false`, `why_not` says why).
The licence has its own `staff_chat` module; without it every `chat.*`
ability goes.

**No WebSocket.** The live server has none. While a chat screen is open, call
`GET /chat/poll` every **3 seconds**; in the background rely on the push. The
rate limit (120 requests a minute per login) leaves room for that and for
sending.

| | |
|---|---|
| `GET /chat/conversations` | my chats, pinned first, then newest message first; `meta.badge` and `meta.cursor` |
| `GET /chat/conversations/{id}` | one chat's list entry |
| `POST /chat/conversations/direct` | `{"user_id": 12}` — open the chat with this person (made if there is none) — `201` new, `200` existing |
| `GET /chat/conversations/{id}/messages` | the newest 50, oldest first; `?before={message_id}` the 50 before it (scrolling up); `?after={message_id}` up to 50 after it (catching up); `meta.has_more`, `meta.ticks` |
| `POST /chat/conversations/{id}/messages` | send text `{"body", "client_uuid", "reply_to_id"?}` — `201` saved, `200` this `client_uuid` was saved before |
| `POST /chat/conversations/{id}/files` | send files (multipart) `[chat.send_files]` |
| `POST /chat/conversations/{id}/read` | `{"up_to": 340}` — I have read up to message 340 |
| `POST /chat/delivered` | `{"deliveries": [{"conversation_id": 12, "message_id": 340}]}` — my phone has received up to these — `204` |
| `GET /chat/poll?after=&since=&ev=&open=&typing=` | everything new for me since the last poll |
| `GET /chat/messages/{id}/info` | Read by / Delivered to / not yet, for my own message |
| `PATCH /chat/messages/{id}` | `{"body": "…"}` — change my own text message (time limit) |
| `DELETE /chat/messages/{id}?for=me` | off my screen only — `204` |
| `DELETE /chat/messages/{id}?for=everyone` | "This message was deleted" for everybody (my own, time limit) |
| `POST /chat/conversations/{id}/mute` | `{"on": true}` — no push, not in the badge (still bold in the list) |
| `POST /chat/conversations/{id}/pin` | `{"on": true}` — at the top of the list |
| `POST /chat/conversations/{id}/unread` | `{"on": true}` — "Mark as unread" (bold until opened) |
| `POST /chat/conversations/{id}/clear` | every message so far off my screen (the others keep theirs) |
| `GET /chat/staff?search=&role=` | the staff picker for a new chat or group |
| `GET /chat/limits` | what this person may do: file size and types, edit / delete minutes, `can_send_files`, `can_create_group` |
| `GET /chat/files/{id}` | download a file (`?thumb=1` its preview, `?download=1` always as a download) |
| `GET /chat/people/{user_id}/photo` | a staff member's photo — what every person's `photo_url` in these answers points to |

Groups:

| | |
|---|---|
| `POST /chat/conversations/group` | make a group (multipart if it has a photo) `[chat.create_group]` — `201` |
| `GET /chat/conversations/{id}/members` | group info: name, rules, the people in it now, whether I am an admin |
| `GET /chat/conversations/{id}/candidates?search=&role=` | staff an admin may add (not in the group yet) — admins only |
| `POST /chat/conversations/{id}/members` | `{"user_ids": [5, 9]}` — add people — admins only |
| `DELETE /chat/conversations/{id}/members/{user_id}` | take somebody out — admins only (yourself = leave) |
| `POST /chat/conversations/{id}/admins/{user_id}` | make an admin — admins only |
| `DELETE /chat/conversations/{id}/admins/{user_id}` | no longer an admin — admins only; the last admin cannot step down |
| `POST /chat/conversations/{id}/leave` | leave the group |
| `PATCH /chat/conversations/{id}` | `{"title"?: "…", "only_admins_send"?: true}` — rename, "Only admins can send" — admins only |
| `POST /chat/conversations/{id}/photo` | new group photo (multipart `photo`) — admins only |
| `DELETE /chat/conversations/{id}/photo` | no group photo — admins only |
| `GET /chat/conversations/{id}/photo` | the group photo (WebP), for anybody who is or was in it; `404` when none |

#### A chat in the list

```json
GET /chat/conversations
{
  "data": [
    {
      "id": 12, "type": "direct",
      "title": "Ravi Kumar", "name": "Ravi Kumar", "initials": "RK",
      "photo_url": "https://…/api/v1/chat/people/41/photo?v=3f2a9c1e7b", "other_user_id": 41,
      "members": 2, "admin": false, "only_admins_send": false, "current": true,
      "can_send": true, "why_not": null,
      "last": { "id": 340, "mine": false, "sender_name": "Ravi Kumar", "type": "text", "text": "PT marks by Friday please", "deleted": false },
      "sort_at": "2026-11-13T10:42:05+05:30", "time": "10:42 AM",
      "unread": 2, "marked": false, "muted": false, "pinned": false, "pinned_at": null,
      "ticks": { "delivered": 338, "read": 337 }
    }
  ],
  "meta": {
    "badge": 2,
    "cursor": { "after": 340, "ev": 77, "since": "2026-11-13T10:42:09+05:30" }
  }
}
```

- `type` is `direct` or `group`. `title` is what to show (a direct chat with
  somebody who has left says "Ravi Kumar (left school)" or "(no chat access)").
- `last` is `null` for a chat with nothing (or after Clear chat). `last.text`
  is `null` when it was deleted for everyone — show "This message was
  deleted". A file shows as "Sent a file"; a group change (`type: "system"`) as
  its grey line.
- `unread` — bold with a green count while above 0, **or** while `marked` is
  true. `muted` chats stay bold but are left out of `meta.badge`, the number
  for the Chat tab.
- `ticks` — my own messages up to `delivered` have reached everybody else in
  the chat now (✓✓ grey), up to `read` have been read by all of them (✓✓
  blue). Anything of mine above `delivered` is ✓ (sent). In a group, blue
  only when every current member has read it.
- For a group, `photo_url` is the website's address; on the phone load
  `GET /chat/conversations/{id}/photo` with the token instead (`null` = no
  photo — show `initials`). For a direct chat it is the other person's
  photo (see **People's photos** below).
- Keep the list in this order when the poll changes it: pinned first (newest
  `pinned_at` first), then newest `sort_at` first.
- `meta.cursor` is where to start polling from.

#### People's photos

Every `photo_url` of a **person** in a `/chat` answer — a direct chat in the
list, the staff picker, group members and candidates, message info — is

```
GET /chat/people/{user_id}/photo?v=3f2a9c1e7b
```

on this API: load it with the `Authorization: Bearer` header. `null` means
no photo — show `initials`. It is the staff member's profile photo (JPG, PNG
or WebP), for anybody with `chat.use`; it does not need `staff.view`. `v`
changes when the photo does, so the URL is a safe image-cache key; the answer
is sent `Cache-Control: private, max-age=86400`. A parent, a student, a login
with no staff record, or no photo: `404`. Without `chat.use`: `403`.

#### Paging messages

```json
GET /chat/conversations/12/messages?before=291
{
  "data": [ { …message 241… }, …, { …message 290… } ],
  "meta": { "has_more": true, "ticks": { "delivered": 338, "read": 337 } }
}
```

- `data` is oldest first, at most 50.
- `meta.has_more` — `true`: there are older messages (with `before`, or no
  cursor) — show "Load earlier" / keep scrolling up with
  `?before=<first id in data>`. With `?after=`, `true` means more than 50 came
  after: ask again with `?after=<last id in data>`.
- `meta.ticks` — the chat's ✓✓ pointers now, the same as `ticks` in the
  list entry: draw my messages' ticks from it.

#### A message

```json
{
  "id": 341, "conversation_id": 12,
  "sender_id": 7, "sender_name": "Meena Sharma", "mine": true, "sender_can_chat": false,
  "type": "text", "body": "Sending now", "deleted": false, "edited": false,
  "file": null,
  "reply": { "id": 340, "sender_name": "Ravi Kumar", "body": "PT marks by Friday please", "deleted": false },
  "client_uuid": "7b0c6f0e-…",
  "at": "2026-11-13T10:43:10+05:30", "time": "10:43 AM", "day": "2026-11-13", "day_label": "Today",
  "edit_until": "2026-11-13T10:58:10+05:30", "delete_until": "2026-11-13T11:43:10+05:30"
}
```

- `type` is `text`, `file`, `image` or `system` (a grey line: "Meena added
  Ravi" — centred, no bubble, no menu).
- `sender_can_chat` — true when the message is somebody else's (not a grey
  line) and they can still use chat. In a **group**, show **Message
  privately** in the long-press menu only then: it opens the one-to-one chat
  with `sender_id` through `POST /chat/conversations/direct`.
- `body` is `null` once `deleted` — show "This message was deleted". Its text
  is never sent again.
- `edit_until` / `delete_until` (my own messages only) — show **Edit** and
  **Delete for everyone** in the long-press menu only until then; `null` means
  not any more (or turned off by the school). The server checks again.
- `client_uuid` comes back on my own messages only — match it to the bubble
  you drew with a clock.
- `file` on a file message (`null` once deleted):
  `{"id", "name", "size", "size_label", "mime", "extension", "is_image",
  "width", "height", "url", "thumb_url"}`. `url` / `thumb_url` are the
  website's addresses; on the phone load `GET /chat/files/{id}` (and
  `?thumb=1` for the preview, when `is_image`) with the token.
- Draw a day line where `day` changes, with `day_label` ("Today",
  "Yesterday", "Monday", "03/11/2026"). Times are on the school's clock (IST).

#### Sending — no double messages

Make a fresh **UUID v4** for each message as the person presses Send, draw the
bubble at once with a 🕓, and POST it. If the network fails, retry with the
**same** `client_uuid`: the server saves it once and answers `200` with the
message it already has. Never make a new uuid for a retry.

```json
POST /chat/conversations/12/messages
{ "body": "Sending now", "client_uuid": "7b0c6f0e-6a3e-4b8e-9b3e-1f2d3c4b5a69", "reply_to_id": 340 }

201
{ "data": { …the message… } }
```

| Refusal | When |
|---|---|
| `422 validation_failed`, `errors.body` | empty, only spaces, or over 4,000 characters |
| `422 validation_failed`, `errors.client_uuid` | missing or not a UUID |
| `422 domain_refusal`, `errors.reply_to_id` | the message replied to is not in my part of this chat |
| `422 domain_refusal` | "Only the group admins can send messages here."; "Ravi Kumar can no longer use chat. You can still read your old messages." |
| `403` | not in this chat now (left, removed, never) |

#### Files `[chat.send_files]`

```
POST /chat/conversations/12/files       (multipart/form-data)
files[]=@report.pdf  files[]=@photo.jpg
client_uuids[]=…uuid for report.pdf…   client_uuids[]=…uuid for photo.jpg…
reply_to_id=340                          (optional; goes on the first file)
```

Up to 10 files, **one uuid per file**, in the same order; each file becomes
its own message. Every file is checked before any is kept, so one wrong file
sends none. Answers `201` with `data` = the messages, in order. Ask
`GET /chat/limits` for the size limit and the allowed types before letting the
person pick (program and script files — exe, apk, php, js, html, svg … — are
never allowed, whatever the settings say). A refusal names the file:
`422 domain_refusal`, `errors.files` — "“setup.exe” cannot be sent. Program
and script files are never allowed in chat.", "“video.mp4” is 12 MB. A file can
be at most 5 MB.". Without `chat.send_files`: `403 missing_ability`.

`GET /chat/files/{id}` — for somebody who is or was in that chat and could see
that message. A picture (or `?thumb=1`, a WebP preview) comes back inline;
anything else as a download with its original name. Deleted for everyone:
`404`.

```json
GET /chat/limits
{
  "data": {
    "max_length": 4000,
    "edit_minutes": 15, "delete_minutes": 60,
    "can_send_files": true, "can_create_group": true,
    "files": { "max_bytes": 5242880, "max_label": "5 MB", "extensions": ["jpg", "png", "pdf", "docx", "xlsx"], "max_per_send": 10 }
  }
}
```

#### Reading, receiving, ticks

- **Delivered (✓✓ grey for the sender).** Every message the poll or
  `GET …/messages` hands out is delivered to you there and then. When a push
  arrives with the app in the background, report it:
  `POST /chat/delivered {"deliveries": [{"conversation_id": 12, "message_id": 341}]}`
  — the newest message id per chat (up to 200 chats). Chats you are not in are
  skipped, not refused. `204`.
- **Read (✓✓ blue).** While a chat is open **and the app is in front**, after
  each new message appears call `POST /chat/conversations/{id}/read
  {"up_to": <newest message id on screen>}`. It answers the chat's list entry
  (now `unread: 0`) and `meta.badge`. Opening a chat does not mark it read by
  itself — the call does.
- **Message info** (long-press on my message → Info):

```json
GET /chat/messages/341/info
{
  "data": {
    "message_id": 341, "body": "Sending now", "sent_at": "2026-11-13T10:43:10+05:30",
    "read":      [ { "user_id": 41, "name": "Ravi Kumar", "photo_url": null, "at": "2026-11-13T10:44:02+05:30" } ],
    "delivered": [ { "user_id": 41, "name": "Ravi Kumar", "photo_url": null, "at": "2026-11-13T10:43:12+05:30" } ],
    "waiting":   []
  }
}
```

  `delivered` includes the readers. `waiting` is everybody it has not reached
  yet. Someone else's message: `422 domain_refusal`.

#### The poll

```json
GET /chat/poll?after=340&since=2026-11-13T10:42:09%2B05:30&ev=77&open=12
{
  "data": {
    "now": "2026-11-13T10:43:12+05:30",
    "after": 341, "ev": 77, "more": false,
    "messages": [ { …message 341, in the open chat… } ],
    "updated":  [ ],
    "ticks":    { "12": { "delivered": 341, "read": 340 } },
    "unread":   { "12": 0, "15": 3 },
    "badge": 3,
    "conversations": [ { …list entry of each chat that changed… } ],
    "typing": [ "Ravi Kumar" ]
  }
}
```

Send back what the last answer said: `after` ← `data.after`, `since` ←
`data.now`, `ev` ← `data.ev` (the first time, from `meta.cursor` of
`GET /chat/conversations`). `open` is the chat on screen, if any; `typing` is
the chat the person is typing in right now (send it at most every 3 seconds
while they type; "typing" lasts 6 seconds).

- `messages` — new messages in the **open** chat only. New messages in other
  chats show up as their entry in `conversations` (new `last`, `unread`).
- `updated` — messages in the open chat edited or deleted for everyone since
  `ev`: replace the bubble.
- `ticks` — chats where somebody else's pointers moved; redraw my ticks.
- `unread`, `badge` — per chat and the Chat tab's number.
- `more: true` — over 200 new messages: poll again at once.
- `typing` — names typing in the open chat: show "Ravi is typing…".

#### Edit and delete

- `PATCH /chat/messages/{id} {"body": "…"}` — my own text message, within the
  school's edit limit (default 15 minutes; `0` = turned off). Answers the
  message with `edited: true`. Too late: `422 domain_refusal` "A message can
  be changed only within 15 minutes of sending it.".
- `DELETE /chat/messages/{id}?for=everyone` — my own message, within the
  delete limit (default 1 hour). Answers the message with `deleted: true` and
  `body: null`. Somebody else's: `422`.
- `DELETE /chat/messages/{id}?for=me` — any message I can see; `204`. Missing
  `for`: `422`, `errors.for`.

#### Groups

```
POST /chat/conversations/group          (JSON, or multipart with a photo)
{ "title": "Class X teachers", "members": [41, 52, 63], "only_admins_send": false }
photo=@group.jpg                         (optional, JPG / PNG / WebP)
```

As multipart (with a photo), send each member as its own `members[]` field
and the rule as `1` / `0`:

```
POST /chat/conversations/group          (multipart/form-data)
title=Class X teachers
members[]=41  members[]=52  members[]=63
only_admins_send=1                       (optional; 1 or 0, default 0)
photo=@group.jpg                         (optional)
```

`members` are user ids from `GET /chat/staff`, not counting me; I am the
first admin. Answers `201` with the new chat's list entry. Refusals:
`422 validation_failed` (`errors.title`, `errors.members`, `errors.photo`),
`422 domain_refusal` — over the school's group size, or somebody who cannot
chat. Without `chat.create_group`: `403 missing_ability`.

```json
GET /chat/conversations/20/members
{
  "data": {
    "id": 20, "title": "Class X teachers", "has_photo": true, "only_admins_send": false,
    "created_by": 7, "created_by_name": "Meena Sharma", "created_at": "2026-11-13T09:00:00+05:30",
    "max_members": 100,
    "me": { "admin": true, "current": true },
    "members": [
      { "user_id": 7, "name": "Meena Sharma", "label": "Meena Sharma", "photo_url": null, "initials": "MS", "admin": true, "me": true, "has_chat": true, "left": false, "joined_at": "2026-11-13T09:00:00+05:30" }
    ]
  }
}
```

- **Message** beside a member (not `me`) opens a one-to-one chat with them:
  `POST /chat/conversations/direct {"user_id": …}`, then open that chat.
  Show it only when `has_chat` is true and `left` is false; otherwise show
  "Cannot use chat". The server refuses anyway: `422 domain_refusal`
  ":name cannot use chat." — show it as the normal error toast.
- Show the admin buttons only when `me.admin`. The server refuses a
  non-admin anyway: `422 domain_refusal` "Only the group admins can change
  the group." (also for `GET …/candidates`).
- Adding, removing, making / unmaking an admin, renaming, the photo and the
  send rule each answer the group info again (`data` as above); leaving
  answers `{"data": {"new_admin_user_id": 52 | null}}`.
- When the last admin leaves, the member in the group longest becomes admin.
  The last admin cannot step down without making somebody else admin first
  (`422`).
- A new member sees only what is sent after joining. Somebody removed or who
  left reads up to that moment and cannot send.
- Every change is a grey `system` line in the chat, arriving through the poll
  like any message.

#### The push

A new message pushes to every other person in the chat now who still has
`chat.use`, **unless they muted it**. Not to the sender; not for grey lines.

```json
{
  "notification": { "title": "Meena Sharma", "body": "PT marks by Friday please" },
  "data": { "type": "chat.message", "route": "/chat", "id": "12", "message_id": "341", "for": "staff" }
}
```

In a group the title is "Meena Sharma in Class X teachers"; a file says
"Sent a file". `id` is the **conversation** id: on tap open that chat
(`GET /chat/conversations/{id}/messages`). On receiving it, report
`POST /chat/delivered` with `conversation_id = id`, `message_id`. Every value
is a string (FCM).

#### Staff picker

```json
GET /chat/staff?search=ra&role=teacher
{
  "data": [ { "user_id": 41, "name": "Ravi Kumar", "role": "Teacher", "photo_url": null, "initials": "RK" } ],
  "meta": { "more": false, "roles": [ { "code": "teacher", "name": "Teacher" } ] }
}
```

Active staff with a login that is not blocked and who hold `chat.use` — never
me. At most 50; `meta.more` says type more of the name. `meta.roles` fills the
role filter. `GET /chat/conversations/{id}/candidates` answers the same shape,
less the people already in the group.

### Gallery `[gallery.view]`

The school's photos and YouTube videos, as an Instagram-style feed — the same
posts as the website's **Front desk → Gallery** page. Read and save only:
posting, editing and removing stay on the website (`gallery.manage`).

**Who.** Every post goes to everybody: parents, students and staff all have
`gallery.view` by default (the school can take it away on Settings →
Permissions: `403 missing_ability`). What one person saved is theirs alone;
nobody else sees it.

**Is it on? (the module flag).** Gallery is a paid add-on with its own licence
module, `gallery`, like Smart class: on only when the licence names it.
Show the Gallery tab **only when `abilities` in `/auth/login` / `/auth/me`
contains `gallery.view`** — the licence takes the ability away when the
module is off, exactly as `chat.use` goes with `staff_chat`. Re-read
`/auth/me` as usual (coming back to the app, pull to refresh) and hide the tab
when it is gone. A phone that still calls a Gallery route after the module was
switched off gets `403 module_disabled` with `details.module: "gallery"` —
hide the tab and return to Home; do **not** draw the full-screen licence page
(that is for `mobile_app` only).

| | |
|---|---|
| `GET /gallery` | the feed, newest first (post date, then newest added). `?from=` · `?to=` (both `Y-m-d`, both included, either may be left out; `to` before `from` is `422`) · `?page=` · `?per_page=` (default 12, max 50) |
| `GET /gallery/saved` | only my saved posts, newest first. `?from=` · `?to=` · `?page=` · `?per_page=` (same rules as the feed) |
| `POST /gallery/{id}/save` | save a post. Saving it again is not an error — `200` with the post, `is_saved: true` |
| `DELETE /gallery/{id}/save` | take the save off. Unsaving one never saved is not an error — `200` with the post, `is_saved: false` |

A removed post (or an id that never existed) is `404 not_found` on save and
unsave — drop it from the list. A removed post never appears in either list.

A post can have a last day (set on the website, since 2026-12-30). After it the
post is in neither list and save / unsave answer `404`, like a removed one. The
app needs no change.

**`GET /gallery?from=2026-11-01&to=2026-11-30`**

```json
200 OK
{
  "data": [
    {
      "id": 42,
      "kind": "photos",
      "title": "Annual Sports Day 2026",
      "caption": "The relay finals.",
      "posted_at": "2026-11-24",
      "is_saved": true,
      "is_group": true,
      "school": { "name": "Sophia Senior Secondary School", "logo_url": "https://school.example/api/v1/sign-in/logo?v=1732350000" },
      "media": [
        {
          "id": 101, "type": "image",
          "url": "https://school.example/storage/gallery/2026/11/9b1c...e2.webp",
          "thumb_url": "https://school.example/storage/gallery/2026/11/9b1c...e2_thumb.webp",
          "width": 1600, "height": 1067,
          "youtube_id": null, "youtube_url": null,
          "player_id": null
        },
        {
          "id": 102, "type": "image",
          "url": "https://school.example/storage/gallery/2026/11/4f0a...7c.webp",
          "thumb_url": "https://school.example/storage/gallery/2026/11/4f0a...7c_thumb.webp",
          "width": 1200, "height": 1600,
          "youtube_id": null, "youtube_url": null,
          "player_id": null
        }
      ]
    },
    {
      "id": 41,
      "kind": "video",
      "title": null,
      "caption": null,
      "posted_at": "2026-11-20",
      "is_saved": false,
      "is_group": false,
      "school": { "name": "Sophia Senior Secondary School", "logo_url": "https://school.example/api/v1/sign-in/logo?v=1732350000" },
      "media": [
        {
          "id": 100, "type": "youtube",
          "url": "https://www.youtube.com/watch?v=dQw4w9WgXcQ",
          "thumb_url": "https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg",
          "width": null, "height": null,
          "youtube_id": "dQw4w9WgXcQ",
          "youtube_url": "https://youtu.be/dQw4w9WgXcQ",
          "player_id": "dQw4w9WgXcQ"
        }
      ]
    }
  ],
  "links": { "first": "…?page=1", "last": "…?page=3", "prev": null, "next": "…?page=2" },
  "meta": { "current_page": 1, "last_page": 3, "per_page": 12, "total": 30 }
}
```

- `kind` — `photos` (1 to 10 images) or `video` (one video: `youtube` or, since 1.52.0, `video` - an MP4).
- `is_group` — `true` when a post has more than one photo: draw the slider
  with dots and a "2/5" counter. One photo or a video: `false`.
- `media` — in the order the school put them. Every key is always present
  (`null`, never missing).
  - `image`: `url` is the photo (WebP, longest side 1600px), `thumb_url` a small
    square-ish one (480px) for grids; `width` / `height` let you size the
    slider before the photo loads.
  - `youtube`: play `youtube_id` in the in-app player (never open the YouTube
    app). `youtube_url` is the link the school pasted; `thumb_url` is
    YouTube's own picture. `width` / `height` are the video's shape (a Short
    is tall, e.g. 113 x 200; a normal video wide, e.g. 200 x 113): size the
    player and thumbnail by `width / height`. `null` on older posts: use 16:9.
  - `video` (since 1.52.0): an MP4, the school's own or on another site.
    `url` is the file, `thumb_url` a picture of it or `null` (draw
    plain black), `width` / `height` its shape or `null` (use 16:9). The
    `youtube_*` keys are `null`.
  - `player_id` (since 1.52.0): what to put after `/gallery/player/` to play
    either kind of video (below); `null` for a photo. Without it (an older
    ERP) use `youtube_id`.
  - Photos and MP4s may be on the school's media server (Cloudflare R2 or
    Cloudinary): use `url` / `thumb_url` as given, never build one.
- Order: the school's own order (set by dragging posts on the website), a new post first. Show the posts in the order given; do not sort them.
- `title` — optional, may be `null`; up to 150 characters. The event the post is about (photos or video); show it in bold above the caption.
- `caption` — may be `null`; up to 2,000 characters (show "more" when long).
- `posted_at` — the date the school gave the post (`Y-m-d`), not the upload
  time.
- `school` — the card header: the same name and logo as `GET /sign-in`.
  `logo_url` is `null` when the school has no logo; draw its initial. It needs
  no token.
- `meta` is the usual list paging (`current_page`, `last_page`, `per_page`,
  `total`); load the next page while `current_page < last_page`.

**`POST /gallery/42/save`** (and `DELETE`) answer the post itself:

```json
200 OK
{ "data": { "id": 42, "kind": "photos", "...": "…", "is_saved": true } }
```

Fill the bookmark at once, call the server, and put it back if the call fails.

**The video player page (since 1.34.3).** YouTube refuses its player inside
an app when the app builds the player page itself (error 153, "API Client
Identity"), so play a `youtube` item by opening the ERP's own page in a web
view. It is **not under `/api/v1`**: take the API address, drop `/api/v1`,
and add `/gallery/player/{youtube_id}`.

| | |
|---|---|
| `GET /gallery/player/{youtube_id}` | a page with only YouTube's player, full size, no YouTube buttons, no touches. `?mute=1` starts it muted · `?start=` seconds to start from. No token, no cookie, no sign-in. An id that is not 11 letters, digits, `-` or `_` is `404` |
| `GET /gallery/player/file/{id}/{token}` | the same page for an MP4: `player_id` is `file/{id}/{token}`. Same `?mute=1` and `?start=`, same calls and messages. A wrong token, or a post that was removed or is over, is `404` |

The page starts playing by itself (turn off "tap before sound" in the web
view). Drive it with JavaScript: `galleryPlayer.play()`, `.pause()`,
`.mute()`, `.unmute()`, `.seek(seconds)`. It posts JSON to the JavaScript
channel **`GalleryPlayer`**:

```json
{"event":"ready","duration":12.3}
{"event":"state","state":1}
{"event":"time","position":4.2,"duration":12.3}
{"event":"error","code":150}
```

`state` is YouTube's number: `-1` not started, `0` ended, `1` playing, `2`
paused, `3` buffering, `5` cued. `time` comes every quarter second while it
plays. `error` is YouTube's code (`100` removed or private, `101`/`150` the
owner does not allow it in other apps) `-2` when YouTube's script could
not load, or `-4` when an MP4 could not be played.

### Reports `[each report its own ability]`

The director view's report screens (`docs/design/director-app-contract.md`
§2): read only, every figure the web report's own service's, for the
school's current session. One generic screen draws them all.

`GET /reports` — the reports this login may open (its token holds the
ability and the licence leaves it on), in this order. No ability: a login
that may open none gets `{"data": []}` and the app hides the Reports tile.

```json
{ "data": [ { "key": "fees-collection", "title": "Fee collection (date-wise)", "group": "Fees" } ] }
```

| key | title | group | ability |
|---|---|---|---|
| `fees-collection` | Fee collection (date-wise) | Fees | `fees.dues` |
| `fees-concessions` | Concession and waiver report | Fees | `fees.dues` |
| `fees-summary` | Fee summary (session) | Fees | `fees.dues` |
| `fees-dues` | Fee due report | Fees | `reports.fees.dues` |
| `fees-defaulters` | Fee defaulter report | Fees | `reports.fees.defaulters` |
| `fees-head-wise` | Fee head-wise collection | Fees | `fees.dues` |

**Fee figures (both `fees-summary` and `fees-head-wise`, 2026-12-15):** Payable = fees + late fee − concession − waive off (whole session; TC adjust and RTE claim not taken off). Paid = money received on receipts between `from` and `to` (late fee, advance and LWTC receipts included; cancelled receipts not counted). Balance = Payable − fees and late fee received in those dates. Same filters give the same figures on both.
| `accounts-dashboard` | Accounts dashboard | Accounts | `accounts.view` |
| `staff-attendance` | Staff attendance | Staff | `reports.attendance.staff` |
| `students-class-wise` | Student class-wise report | Students | `students.incomplete` |

`GET /reports/{key}?<filter>=<value>&page=N` — one report. Each key is its
own route with the ability above: without it, 403 `missing_ability`. An
unknown key is 404 `not_found`; a `page` that is not a whole number is 422.
Send every filter's `name=value` from the last answer (leave empty ones
out); a value the server does not know falls back to its default, as on the
web page, and comes back in `filters[].value`.

```json
{
  "data": {
    "key": "fees-collection",
    "title": "Fee collection (date-wise)",
    "subtitle": "01/12/2026 to 11/12/2026",
    "filters": [
      { "name": "from", "label": "From", "type": "date", "value": "2026-12-01", "required": true, "options": null, "depends_on": null },
      { "name": "class_id", "label": "Class", "type": "select", "value": null, "required": false, "options": [ { "value": "12", "label": "Class 5" } ], "depends_on": null },
      { "name": "section_id", "label": "Section", "type": "select", "value": null, "required": false, "options": [], "depends_on": "class_id" }
    ],
    "summary": [ { "label": "Collected", "value": 125000.5, "kind": "money" } ],
    "columns": [
      { "key": "student", "label": "Student", "kind": "text", "primary": true },
      { "key": "collected", "label": "Collected", "kind": "money", "primary": false }
    ],
    "rows": [ { "student": { "text": "Asha Das", "rte": true }, "collected": 1200 } ],
    "totals": { "collected": 125000.5 },
    "empty": "No receipts in these dates."
  },
  "meta": { "current_page": 1, "last_page": 3, "per_page": 50, "total": 128 }
}
```

- **Filters** — `type` is `date` (`YYYY-MM-DD`), `month` (`YYYY-MM`) or
  `select`; `value` is a string or null. A select's `options` always come
  from here. A filter with `depends_on` has options for its parent's current
  value: when the parent changes, empty the child and fetch again (class
  change empties section, never auto-pick). Class and Section are always two
  filters. The fee reports add **School** (`company_id`) only when the school
  has two or more fee companies, as the web does.
- **Columns** — `kind` is `text`, `money` (rupees, a number), `number`,
  `percent`, `date` (`YYYY-MM-DD`) or `status` (cell `{"text": "Present",
  "tone": "good|bad|warn|neutral"}`). Exactly one column is `primary` (the
  card title). In the primary column a student's cell is
  `{"text": "...", "rte": true|false}` - show the RTE badge when true.
  **A cell may be `null`** when the line has no such figure (a relief line has
  no Collected, a receipt no Relief): show `—` or leave the line out.
  Column keys can change with the filters (head-wise has a column a fee head,
  `head_1`, `head_2` ...; class-wise a column a value, `v1`, `v2` ...): always
  draw from `columns`.
- **Summary** — the cards above the list; `kind` as columns, without
  `status`. A `percent` value may be `null` (nothing marked yet).
- **Totals** — of the whole result, not the page, keyed by column key; or
  `null`. A total may be `null` (Relief when only receipts are shown).
- **Paging** — 50 rows a page; `meta` as everywhere. Lists that are a line a
  group (head-wise by type or class, class-wise, the accounts dashboard) are
  always one page.
- **Drill-down** (`director-app-contract.md` §6) — a row may carry `drill`,
  the report `totals_drill` (else `null`), and a summary card `drill` (a card
  without one has no `drill` key at all):
  `{"title": "RTE", "query": {"view": "classes", "type": "rte"}, "key": null}`.
  With `key: null` a tap opens the same report with `query` laid over the
  filters now applied (a `null` value clears that filter). With a `key`
  (e.g. `"fees-collection"`) the tap opens **that** report and sends only
  `query` - the filters applied here are not carried over, so the drill names
  every filter it needs (`from`, `to`, `student_id`). Back comes up a level.
  Never a column. The card picked now has no drill (it would open itself);
  the last level has none. A filter a drill sets that has no picker of its
  own (`student_id`, `staff_id`) comes back in `filters` as a `select` with
  one option (the name), so the person sees it and can clear it; it is left
  out of `filters` while not set. A drill to another key needs that key's
  ability too (a `fees-dues`-only login gets 403 on `fees-collection`).
  The levels, report by report:
  - `fees-collection` — summary cards as the web page's (Collected, Fees,
    Late fee, Advance held; Concessions, Waive off, Total relief, Fees
    settled; a card per payment mode `Mode: …` and, with no class chosen, per
    class `Class: …`) → the list narrowed to that card (`card`), totals of
    what is listed; a line → that student's collection over the same dates
    (`student_id`, `card` cleared), the last level.
  - `fees-dues`, `fees-defaulters` — cards as the web page's (the total shows
    all again; Fee due, Late fee, Not due yet - on defaulters the bands
    `Late 0-30 days` … instead; `Fee: …` per fee head, `Class: …` per class)
    → the list narrowed (`card`); a line → `fees-collection` for that
    student from the session's first day to today (`key`, `from`, `to`,
    `student_id`).
  - `fees-concessions` — the Students card → `view=students` (a line a
    student, a column a kind); a student → their entries (`view=entries&student_id=…`).
  - `fees-summary` — a student → `fees-collection` for that student, the
    session so far.
  - `fees-head-wise` — a student type → its classes (`view=classes&type=…`)
    → a class's students (`view=students&class_id=…&section_id=…`) → a
    student's collection (`fees-collection`, the same `from`/`to`). The
    totals open the next level for everything shown.
  - `students-class-wise` — a class → its sections (`class_id`) → a section's
    values (`section_id`: a row a value, `group` + `students`) → the students
    holding the value (`value`: student, admission no., class, roll no. and
    the Report's own list columns `c1`, `c2` …; 50 a page). The value cards
    (one per value, `number`) open that value's students at any level.
    "No section" has no row drill; its students are under the value cards.
  - `staff-attendance` — month view: a person → their days of the month
    (`staff_id`: a row a day - day, date, status `Present` / `Absent` / … or
    `Sunday`, a holiday's name, `Not yet`, `Not marked`; cards present,
    absent, leave, half day, attendance %). Day view: none.
  - `accounts-dashboard` — none.

What each report holds:

| key | filters (default) | rows |
|---|---|---|
| `fees-collection` | `from`, `to` (today, the session's last day for an old session), `class_id`, `section_id`, `mode` (payment mode code), `show` (`both` / `receipts` / `relief`; `both`), `card` (Show only: `collected`, `fees`, `fine`, `advance`, `concessions`, `waive_off`, `relief`, `settled`, `mode:<id>`, `class:<id>` - the ones the Show filter allows), [`student_id`], [`company_id`] | a receipt or a relief entry: student, receipt no., date, class, type, mode, collected, relief. Cancelled receipts are left out. |
| `fees-concessions` | `from`, `to` (the session so far), `view` (`entries` / `students`; `entries`), `class_id`, `section_id`, `kind` (`LIST`, `COUNTER`, `WAIVER_FEE`, `WAIVER_FINE`, `TC`), [`student_id`], [`company_id`] | entries: an entry - student, date, class, type, fee, instalment, amount, reason, given by. students: a student - admission no., class, a money column a kind (`list`, `counter`, `waiver_fee`, `waiver_fine`, `tc`), entries, total (`amount`). Reversed entries are left out. |
| `fees-summary` | `from` (the session's first day), `to` (today), `class_id`, `section_id`, `students` (`active` / `tc` / `lwtc`; `active`), [`company_id`] | a student: admission no., class, payable, concession, waive off, paid, adjusted on TC, RTE claim, balance |
| `fees-dues` | `from`, `to` (due dates; none = every due date), `class_id`, `section_id`, `card` (Show only: `fees`, `fine`, `upcoming`, `head:<id>`, `class:<id>`), [`company_id`] | an unpaid instalment: student, admission no., class, fee, instalment, due date, days past due, fee due, late fee, total due |
| `fees-defaulters` | as `fees-dues`; `card` has the bands `0-30`, `31-60`, `61-90`, `90+` instead of `upcoming` | as `fees-dues`, only lines past the school's defaulter rule |
| `fees-head-wise` | `from` (the session's first day), `to` (today), `view` (`types` / `classes` / `students`; `types`), `students` (`active` / `tc` / `lwtc`; `active`), `type` (RTE or an admission type, set by a drill), `class_id`, `section_id`, `mode`, [`company_id`] | a student type, a class or a student: students (or class), a money column a fee head, late fee, advance, payable, concession, waive off, paid, balance |
| `accounts-dashboard` | none | the latest vouchers: Vch No., date, Vch Type, narration, amount, status. Summary: each Cash-in-Hand and Bank ledger's closing balance (`Dr`/`Cr` in the label), income and expenses this month, pending approval |
| `staff-attendance` | `view` (`day` / `month`; `month`), `date` (day view; today) or `month` (month view; this month) - each `depends_on: "view"`, `department` (lookup code), [`staff_id`] (month view, set by a drill) | day: staff, designation, department, status. Month: staff, designation, present (present + late + on duty), absent, leave, half day, attendance % |
| `students-class-wise` | `report` (`details`, `attendance`, `result` ...; `details`), that report's own filters (`detail`, `from`/`to`, `exam` ... - each `depends_on: "report"`, filled with the report's defaults), `class_id`, `section_id` (the classes this login may see), `value` (Group: one of the Report's values, set by a drill; `depends_on: "report"`) | a class (a section once a class is picked): a count a value, total. Never a parent's (403). |

Board is not a column on the phone. Nothing here writes: sending a defaulter
notice, deleting an entry or entering a voucher stays on the web.

### Fee approvals `[fees.relief.approve]`

Waive offs, typed concessions and late fee waivers that went above the
counter limit (Fee setup → Settings → "Concession limit at the counter")
wait here for a decision — the same requests as the website's **Student fees
→ Waive off approvals** (`docs/design/director-app-contract.md` §3). Who may
decide is the `fees.relief.approve` tick: the principal by default, the
Director, anybody the school ticks on Settings → Permissions; super admin
always. They also get the bell (`fees.relief.requested`) for each new one.

Deciding goes through the same service as the website: on approval the relief
is posted to the student's fees at once (the payment is then taken at the
counter), and either way the asker hears back on the bell
(`fees.relief.decided`). Always the school's current session.

| Method | Path | |
|---|---|---|
| GET | `/fees/relief-requests?status=pending\|approved\|refused\|decided\|all&page=N` | the requests, newest first, 20 a page. `status` defaults to `pending`; `decided` is approved and refused together, newest decision first (the Decided tab); anything else is `422`. |
| POST | `/fees/relief-requests/{id}/approve` | body `{ "note": "optional" }` (up to 300 characters) |
| POST | `/fees/relief-requests/{id}/refuse` | body `{ "note": "required" }` (3 to 300 characters; `422` on `note` without it) |

```json
{
  "data": [ {
    "id": 7,
    "kind": "waive", "kind_label": "Waive off",
    "student": { "id": 3, "name": "Asha Roy", "admission_no": "1203", "class_section": "Class 5 A", "rte": false },
    "lines": [ { "label": "Waive off", "amount": 300 } ],
    "amount": 300,
    "reason": "Father in hospital",
    "asked_by": "Rita (Accountant)",
    "asked_at": "2026-12-11T10:15:00+05:30",
    "status": "pending", "status_label": "Waiting",
    "decided_by": null, "decided_at": null, "note": null
  } ],
  "links": { "...": "..." },
  "meta": { "current_page": 1, "last_page": 1, "per_page": 20, "total": 1, "pending": 1, "...": "..." }
}
```

- `kind` — `concession` for a request with a concession and no waive off;
  `waive` for everything else (a waive off, a late fee waive off, or a waive
  off with a concession beside it). `kind_label` is the text to show:
  `Waive off`, `Concession`, `Waive off and concession`, `Late fee waive off`.
- `lines` — one per part asked for: `Waive off`, `Concession`, or
  `Late fee - Tuition Instalment 2` for a late fee. `amount` is their sum, in
  rupees.
- `class_section` — the class name and section as the website shows it;
  `null` when the student has no class this session.
- `status` — `pending` (`Waiting`), `approved` (`Approved`), `refused`
  (`Refused`). `note` is the decider's note (always there on a refusal).
- `meta.pending` — how many wait this session, whatever `status` was asked:
  the badge for the Waiting tab.

Approve and refuse answer `{ "data": { ...the same item... }, "message":
"Approved." }` (or `"Refused."`). A request already decided is `422` with
`"This request was already decided."`; a request of another session is `422`
too, with the sentence to show. A login without the tick: `403
missing_ability`.

---

## 4. Rules that live on the server, not in your client

Do not reimplement these. Ask, and show the answer.

- **Which days are markable** — Sundays, declared holidays, days outside the
  session, days that have not happened yet.
- **What a leave costs** and whether the person has it left. Checked when
  applying *and again at approval*, because the days may have gone to somebody
  else while it waited.
- **Who may approve** — the ability says so.
- **What a student studies** — the class core plus their choices, from
  `/students/{id}/subjects`. Never the class subject list alone.
- **Whether a staff member is on leave today** — the roster says so.
- **Who may see a notice** — ask `/notices`; do not filter by audience in the
  client, or the next audience group added will leak.
- **Whose homework this is, and who may set it where** — ask `/homework` and
  `/homework/form`; use `can_assign`, `can_edit` and `can_delete` as sent.
- **What is in stock, and whether it is low** — ask `/inventory/stock`.
  Never add movements up in the client, and never show a value the server
  did not send: who may see what stock is worth is the server's rule.
- **Ticks, unread and who may send** — ask `/chat/*`. Never count unread or
  work out ✓✓ in the client: muted chats, cleared chats, "Delete for me" and
  group members who left all change the answer.
- **What the assistant may answer** — ask `/chatbot/ask`. Never filter or
  total its table rows in the client: the rows are already limited to this
  person's own classes or children.
- **Which session a screen shows** — the server reads the login's selected
  session (`/sessions`). Never send or filter by a session yourself.
- **Any balance or report figure** — ask `/accounts/*`. Never total voucher
  lines in the client: which statuses count, and how a cancelled voucher nets
  out against its reversal, is the server's rule.

---

## 5. Versioning

`/api/v1` is frozen in shape. A breaking change becomes `/api/v2`; this one
keeps answering, because builds already on parents' phones keep calling it.

Additive changes — a new field, a new endpoint — happen inside v1. **Ignore
fields you do not know**, and do not depend on key order.
