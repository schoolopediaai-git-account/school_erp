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
      "abilities": ["dashboard.view", "students.view", "attendance.mark", "leave.apply", …],
      "staff": { "id": 5, "employee_code": "EMP/2026/0005", "post": "PRT · Primary wing", "is_teaching": true }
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
- `DELETE /auth/logout` revokes this device. `DELETE /auth/logout/all` revokes
  every device, for a phone that was lost.
- A wrong password and an unknown address give the identical 422, on purpose.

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
| 422 | `domain_refusal` | **A rule of the school said no.** Well formed, allowed, refused. |
| 429 | `too_many_requests` | Slow down. |
| 500 | `server_error` | Our bug. Nothing else is disclosed; it is in our logs. |

`domain_refusal` is the one to design for. It is not an error in the client —
it is the school answering. Show `message` as it is.

---

## 3. Endpoints

Every one needs the ability in brackets.

### Students `[students.view]`

| | |
|---|---|
| `GET /students` | `?q=` name or admission no · `?class=VI` · `?section=A` · `?status=` · `?per_page=` (max 100) |
| `GET /students/{id}` | one student |
| `GET /students/{id}/subjects` | what this child actually studies: class core **plus** their own optional choices |

Lists are paginated: `data`, `links`, `meta`.

`GET /students/{id}` also carries `parent_id` — the Parent ID brothers and
sisters share, e.g. `SPH-PAR-00001` — and `siblings`: the other children
under it, `[{id, admission_no, name, class, section}]`, empty when there are
none. The list carries neither.

**Aadhaar is never sent in full** — `aadhaar_masked` gives the last four
digits, as the screens do.

### Staff `[staff.view]`

`GET /staff` (`?q=`, `?teaching_only=1`), `GET /staff/{id}`.

**No payroll here, ever.** No salary, bank account, PF or ESI. PAN and Aadhaar
come masked. Payroll gets its own module and its own ability.

### Attendance `[attendance.mark]` / `[attendance.staff.mark]`

| | |
|---|---|
| `GET /attendance/calendar?month=2026-09` | which days can be marked, and why not for the rest |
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

Two things worth knowing:

- **Send only the exceptions.** Every child on the roll gets a row; anyone you
  do not send is marked present. That is the same rule as the grid on screen,
  which opens with everybody present.
- `refusal` on a GET is `null` when the day can be marked and a **sentence**
  when it cannot ("Sunday — the weekly holiday", "Ganesh Chaturthi"). Show it
  and disable the grid; a POST on such a day returns `domain_refusal` with the
  same words.

Statuses come back in the response (`statuses`) rather than being hard-coded
in your client: `P A L H LV OD`.

### Notice board `[notices.view]`

| | |
|---|---|
| `GET /notices?limit=` | what is on the board for **this reader** today, pinned first |
| `GET /notices/upcoming?limit=` | events still to come, soonest first — the app's diary |
| `GET /notices/{id}` | one notice |

A notice carries `event: null` unless it is an event, in which case `event.on`,
`event.at`, `event.venue` and a ready-made `event.label`.

**Read only, on purpose.** There is no endpoint that writes a notice: writing
one is a considered act — audience, dates, wording — done at a desk, and a
phone that could publish to the whole staff is a phone that will.

A notice that exists but is not this reader's — a draft, an expired one, or one
for a different audience — comes back as `domain_refusal`, not `404`. It does
exist; you are simply not its audience.

### Exams `[exams.view]`

| | |
|---|---|
| `GET /exams` | this session's exams whose **date sheet is out**, soonest first |
| `GET /exams/{id}/date-sheet?class=VIII` | one class's papers, by day and time |

Drafts never appear: they are the office's unfinished work, and a phone
showing one would send a class to an exam that is about to move. Setting
exams up has no endpoint — it is done at a desk.

Each paper carries `on`, `starts_at`, `ends_at`, and `marks` —
`{parts: [{title, source, max}], total, pass}` for a marked subject, **null for a
graded one** (never a block of zeros). `parts` is the class's marks distribution
("Periodic test 10, Notebook 5, Subject enrichment 5, Term exam 80") with this
subject's own numbers where it differs; a part the subject does not have is left
out. `source` is `WRITTEN`, `PRACTICAL`, `INTERNAL` or `CARRIED`. `pass` is worked
out from the subject's percentage; do not compute it in the client.

A class that does not sit the exam, or a date sheet not out yet, is
`domain_refusal` — not an empty list, which would read as "no exams".

### Marks entry `[exam.marks.enter]`

| | |
|---|---|
| `GET /marks/sheets?exam=3` | the subject lists this person fills in — their own subjects and sections, or every list with `exam.marks.all` — with `students`, `done` and `status` (`NOT_STARTED`, `STARTED`, `COMPLETE`, `SUBMITTED`) |
| `GET /marks/sheet?exam=3&class=VIII&section=A&subject=ENG` | one list: `parts` (`typed: false` for a part worked out from earlier tests), and every student's `cells`, `carried`, `total`, `complete`, `absent`, `below_pass` |
| `POST /marks/sheet` | `exam, class, section, subject, rows: {"<student id>": {"<part id>": "32.5"}}` |
| `POST /marks/sheet/submit` | hand the list in; locked after this |

Only exams whose **date sheet is out** have lists. A cell is `"32"` or
`"32.5"`, `"A"` for absent (it comes back as `"AB"`), or `""` to clear it. Never
send a part with `typed: false`: it is calculated from the tests it comes from.

**Each row is saved or refused on its own.** If any row is refused, the answer
is `422 domain_refusal` with `errors` keyed `rows.<student id>.<part id>` — and
`data.saved` still lists the rows that were stored. A list someone else teaches
is `403`. A submitted list refuses changes until a head reopens it on the
screen.

A **graded** subject's list has one part, `"grade"`: send a grade on its scale
(any case) or `"AB"`. A closed exam (Marks entry → Close marks entry) refuses
every change.

### Results `[exams.results]`

| | |
|---|---|
| `GET /results` | this session's **published** results: `id`, `name`, `title`, `published_at`, `classes` |
| `GET /results/{result}/students/{student}` | one student's published result: `obtained`, `max`, `percent`, `grade`, `rank`, `section_rank`, `status` (`PASS`, `COMPARTMENT`, `FAIL`, `INCOMPLETE`, `NOT_ELIGIBLE`), `attendance_percent`, `remark`, `subjects[]` and `report_card_url` |
| `GET /results/cards/{id}` | the report card as a PDF |

An unpublished result is `404`. Results are stored when they are made, so these
answers do not change when a mark changes — until the school makes the result
again.

### Appearance `[anyone signed in]`

| | |
|---|---|
| `GET /appearance` | this person's `brand` (`copper`, `forest`, `royal`), `mode` (`light`, `dark`), and `sizes` — px for each kind of text: `display, title, heading, lead, body, base, small, label, button, input, nav, figure, card` |
| `PUT /appearance` | `brand` and/or `sizes: {role: px}` — only what is sent changes; out of range is `422` |
| `PUT /appearance/mode` | `mode: light` or `dark` — the same choice the top bar's moon saves |
| `PUT /appearance/everyone` `[settings.appearance.everyone]` | `brand`, `sizes: {role: px}`, `mode` — makes this the **school's look** and clears every person's own theme, sizes and light or dark. What is not sent is taken from the caller's own look. Returns `data: {brand, sizes, mode, users_updated}` |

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

`GET /timetable/section?class=VI&section=A` · `GET /timetable/teacher/{staffId}`
· `GET /timetable/mine`.

Always the **published** routine, never a draft. `week` is keyed by weekday
(1 = Monday), and each period carries **clock times**, not only a period
number — two bells run in one school, so period 3 is not the same hour in the
pre-primary wing as in the main school.

If nothing has been published you get `domain_refusal`, not an empty week.

### Leave `[leave.apply]`, deciding `[leave.approve]`

| | |
|---|---|
| `GET /leave/types` | what the school gives. `days_per_year: null` means **no limit** |
| `GET /leave/balances` | given / taken / left, kind by kind. `left: null` where unlimited |
| `GET /leave/requests?status=PENDING` | `ALL`, `PENDING`, `APPROVED`, `REJECTED`, `CANCELLED` |
| `POST /leave/requests` | apply |
| `POST /leave/requests/{id}/cancel` | take back |
| `POST /leave/requests/{id}/approve` · `/reject` | `{ "note": "…" }` — needs `leave.approve` |

**Without `leave.manage` you act for yourself only.** Omit `staff_id` and it
is you. Send somebody else's and you get a `403`, not a silent swap.

**Never count the days yourself.** `days` in the response is what the leave
actually costs — working days only, a half day as 0.5. A Friday-to-Monday
leave over a Sunday is 3 days, not 4.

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

---

## 5. Versioning

`/api/v1` is frozen in shape. A breaking change becomes `/api/v2`; this one
keeps answering, because builds already on parents' phones keep calling it.

Additive changes — a new field, a new endpoint — happen inside v1. **Ignore
fields you do not know**, and do not depend on key order.
