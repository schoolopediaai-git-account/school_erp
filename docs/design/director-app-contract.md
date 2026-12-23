# Director view on the mobile app - shared contract

Owner, 2026-12-11. A role **Director** whose app shows: fee reports, the
accounts dashboard, staff attendance (view only), the student class-wise
report, approving waive offs / concessions, Chat on Home, Notices. All data
comes from and goes to `/api/v1`. Permission logic stays as it is: one tick
per ability, the app reads `abilities` from `/auth/me`.

Three parts, built in parallel on disjoint files:

- **A** (ERP) reports API: `routes/api/reports.php`, `app/Http/Controllers/Api/V1/Reports/*`, `app/Support/Api/Reports/*` (one builder class per report), `tests/Feature/Api/ReportsApiTest.php`, docs/api.md section "Reports".
- **B** (ERP) approvals, ability, role, permission rows: `routes/api/fee-approvals.php`, `app/Http/Controllers/Api/V1/FeeReliefController.php`, `app/Http/Resources/FeeReliefRequestResource.php`, `FeeReliefApprovalService`, `Abilities.php`, `AppCatalogue.php`, migration + `database/updates/director-role-2026-12-11.sql`, `tests/Feature/Api/FeeReliefApiTest.php`, docs/api.md section "Fee approvals".
- **C** (app, `E:\others\sbm\school_mobile_app`): Reports tile + list + one generic report screen, Approvals screen, Chat tile on Home.

Both route files are already required inside the `auth:sanctum` group of
`routes/api.php` - do not edit routes/api.php.

## 1. Abilities

| Report / screen | key | ability |
|---|---|---|
| Fee collection (date-wise) | `fees-collection` | `fees.dues` |
| Concession and waiver report | `fees-concessions` | `fees.dues` |
| Fee summary (session) | `fees-summary` | `fees.dues` |
| Fee due report | `fees-dues` | `reports.fees.dues` |
| Fee defaulter report | `fees-defaulters` | `reports.fees.defaulters` |
| Fee head-wise collection | `fees-head-wise` | `fees.dues` |
| Accounts dashboard | `accounts-dashboard` | `accounts.view` |
| Staff attendance (view only) | `staff-attendance` | `reports.attendance.staff` |
| Student class-wise report | `students-class-wise` | `students.incomplete` |
| Approve waive off / concession | - | **new** `fees.relief.approve` |
| Chat on Home | - | `chat.use` (exists) |
| Notices | - | `notices.view` (exists) |

`fees.relief.approve` (B): tickable on Settings → Permissions, in the Fees
group. Default on for `principal` (super admin has everything). Whoever holds
it may approve/refuse, on web and app, and gets the bell for new requests -
as the principal does today. Principal keeps working exactly as before.

Role `director` (B): name "Director", staff scope. Default ticks: the
`Abilities::ALWAYS` ones, `notices.view`, `chat.use`, `chat.send_files`,
`fees.dues`, `reports.fees.dues`, `reports.fees.defaulters`, `accounts.view`,
`reports.attendance.staff`, `students.incomplete`, `fees.relief.approve`,
app Home cards `dashboard.welcome`, `dashboard.quick-services`,
`dashboard.notices`. No other change to any existing role. Since 2026-12-11 every staff role but admin and principal also starts with `todo.receive` (Can be given tasks), the director included.

## 2. Reports API (A)

`GET /api/v1/reports` - the reports this login may open (by ability and
licence), in the order of §1:

```json
{ "data": [ { "key": "fees-collection", "title": "Fee collection (date-wise)", "group": "Fees" } ] }
```

Groups: `Fees`, `Accounts`, `Staff`, `Students`.

`GET /api/v1/reports/{key}` - one route per key, each with its own
`ability:` middleware (403 `missing_ability` envelope as everywhere).
Query: every filter's `name=value` (empty ones left out) and `page`.
Session: the one the token's session switch gives, as every other endpoint.

```json
{
  "data": {
    "key": "fees-collection",
    "title": "Fee collection (date-wise)",
    "subtitle": "1 Dec 2026 to 11 Dec 2026",
    "filters": [
      { "name": "from", "label": "From", "type": "date", "value": "2026-12-01", "required": true, "options": null, "depends_on": null },
      { "name": "class_id", "label": "Class", "type": "select", "value": null, "required": false, "options": [ { "value": "12", "label": "Class 5" } ], "depends_on": null },
      { "name": "section_id", "label": "Section", "type": "select", "value": null, "required": false, "options": [], "depends_on": "class_id" }
    ],
    "summary": [ { "label": "Collected", "value": 125000.5, "kind": "money" } ],
    "columns": [
      { "key": "student", "label": "Student", "kind": "text", "primary": true },
      { "key": "amount", "label": "Amount", "kind": "money", "primary": false }
    ],
    "rows": [ { "student": "...", "amount": 1200 } ],
    "totals": { "amount": 125000.5 },
    "empty": "No receipts in these dates."
  },
  "meta": { "current_page": 1, "last_page": 3, "per_page": 50, "total": 128 }
}
```

Rules:
- Filter `type`: `date` (YYYY-MM-DD), `month` (YYYY-MM), `select`. `value`
  is always a string or null; the server fills defaults (as the web page's).
- Options always come from the server (never typed in Dart). A filter with
  `depends_on` has options for the parent's current value; when the parent
  changes the app empties the child and refetches (class change empties
  section, no auto-pick). Class and Section are always two filters.
- Column `kind`: `text`, `money` (number, rupees), `number`, `percent`,
  `date` (YYYY-MM-DD), `status` (cell = `{"text": "Present", "tone": "good|bad|warn|neutral"}`).
  Summary `kind`: same list without `status`.
- Exactly one column has `primary: true`; the phone shows it as the card
  title and the rest as label/value lines.
- `totals` is for the whole result (not the page), or null.
- Student names go with the RTE flag: a text cell may be
  `{"text": "Asha", "rte": true}` in the primary column only; the app shows an
  RTE badge.
- Figures must equal the web report for the same filters - reuse the same
  service (FeeCollectionReportService, FeeConcessionReportService,
  FeeCollectionSummaryService, FeeDuesReportService, FeeReportService /
  FeeDefaulterRuleService, FeeHeadWiseCollectionService, the Accounts
  Dashboard's services, AttendanceService, StudentClassWiseReport's query).
- Fee reports respect the fee company (FeeCompanyService) as the web does.
- Board is never a column ([[board-entered-never-shown]]) unless the web
  report already has it.
- Staff attendance: filters `view` (select: `day` / `month`), `date` (for
  day) / `month` (for month), department. Day = staff, designation,
  status. Month = staff, present, absent, leave, half day, percent.
  View only: there is no write here.
- Accounts dashboard: summary cards for the headline figures of the web
  Accounts dashboard; rows = the dashboard's main list (e.g. recent vouchers
  or group balances) - same figures as the web page.

## 3. Fee approvals API (B)

All under `ability:fees.relief.approve`.

`GET /api/v1/fees/relief-requests?status=pending|approved|refused|all&page=N`
(default pending, newest first, 20 a page):

```json
{
  "data": [ {
    "id": 7,
    "kind": "waive", "kind_label": "Waive off",
    "student": { "id": 3, "name": "Asha Roy", "admission_no": "1203", "class_section": "5 A", "rte": false },
    "lines": [ { "label": "Late fee - Instalment 2", "amount": 300 } ],
    "amount": 300,
    "reason": "Father in hospital",
    "asked_by": "Rita (Accountant)",
    "asked_at": "2026-12-11T10:15:00+05:30",
    "status": "pending", "status_label": "Waiting",
    "decided_by": null, "decided_at": null, "note": null
  } ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 20, "total": 1, "pending": 1 }
}
```

`kind`: `waive` or `concession` (whatever kinds the service has; `kind_label`
is the screen text). A late-fee waive off is a `waive` whose line says so.

`POST /api/v1/fees/relief-requests/{id}/approve` body `{ "note": "optional" }`
`POST /api/v1/fees/relief-requests/{id}/refuse` body `{ "note": "required" }`
→ `{ "data": { ...same item... }, "message": "Approved." }` (or "Refused.").
Already decided / not allowed: the usual 422/403 envelope with the service's
English message. Same service as the web page (FeeReliefApprovalService), so
the asker is told and the bell clears exactly as on the web.

## 4. Permission rows (B)

`AppCatalogue::STAFF` gets a group **Reports and approvals** (after "Home
tiles and the More list"), all `built: true`:

- `fees.dues` - "Fee reports" - "Fee collection (date-wise), concessions and waivers, fee summary and head-wise collection."
- `reports.fees.dues` - "Fee due report"
- `reports.fees.defaulters` - "Fee defaulter report"
- `accounts.view` - "Accounts dashboard"
- `reports.attendance.staff` - "Staff attendance (view only)"
- `students.incomplete` - "Student class-wise report"
- `fees.relief.approve` - "Approve waive off and concession"

Plus in "Home screen cards"/tiles: `chat.use` is already listed under Chat;
its hint gains "Also a Chat tile on Home."

## 5. App (C)

- `GET /reports` drives a **Reports** tile (Home quick services + More),
  shown when the list is not empty; it opens a list grouped by `group`, each
  row opens one generic report screen for that key.
- Generic report screen: filter bar from `filters` (date/month pickers,
  dropdowns, depends_on rule), summary cards, rows as cards (primary column
  as title, others as label: value, money as ₹ with Indian grouping), totals
  card, `empty` text, load more on `meta`, pull to refresh, errors as the app
  already shows them.
- **Approvals** tile (`fees.relief.approve`): tabs Waiting / Decided, cards
  per request, two buttons **Approve** and **Refuse**; Refuse asks for a note
  in the app's own sheet (no native dialogs); confirm before Approve; list
  refreshes after each decision.
- **Chat** tile on Home quick services for `chat.use` (opens the existing
  chat).
- Notices stay where they are (bottom bar).
- Every dismiss button says "Cancel". Rounded look (AppRadius, Pressable).

## 6. Drill-down in every report (owner, 2026-12-11)

"Like the web ERP": a tap goes one level down until the student's own
collection list. Shape (already live on `fees-head-wise`):

- A row may carry `drill`, the report `totals_drill`, and now **a summary
  card** may carry `drill` too: `{"title": "...", "query": {...}, "key": null}`.
- `query` is laid over the filters now applied (null clears a filter).
- **New:** optional `key` - when set, the drill opens *that* report (e.g.
  `fees-collection`) instead of the same one. The applied filters are NOT
  carried over to another key; only `query` is sent (so the drill must name
  every filter it needs, e.g. `from`, `to`, `student_id`).
- Hidden filters a drill sets (e.g. `student_id`) appear in `filters` as a
  `select` with one option (the student's name), so the person sees and can
  clear it.

Per report:

| Report | Levels |
|---|---|
| fees-collection | summary cards as the web's pickCard (mode / class / kind) → list narrowed (`card`); a receipt row → that student's collection (`student_id`) |
| fees-dues, fees-defaulters | summary cards as the web's pickCard → list narrowed (`card`); a student row → `fees-collection` for that student, session dates |
| fees-concessions | `view` entries / students as the web; a student row → entries of that student (`student_id`) |
| fees-summary | a student row → `fees-collection` for that student, session dates |
| fees-head-wise | type → classes → students (done); a student row → `fees-collection` for that student, same dates |
| students-class-wise | as the web: a class row → its sections → (a value) → the students (openClass / openSection / openValue) |
| staff-attendance | month: a staff row → that person's days in the month (`staff_id`); day: none |
| accounts-dashboard | none (vouchers stay on the desk) |
