# Director view in the mobile app - plan

Status: **on hold, nothing built.** Later on 2026-12-11 the owner chose to
keep the mobile app and permission logic as they are: a department
"Director" was added and Tanmay Das put in it (login role still Super
admin). The rest of this file is kept only as a record.

## 1. What the owner asked, and what was decided

A director (first one: Tanmay Das, designation Director, department
Administration, staff no. SJPS-MEM-00146) should see only these in the
mobile app:

| # | Screen asked for | On the web today | Ability today |
|---|---|---|---|
| 1 | Fee Collection (date-wise) | Reports → `reports.fees.collection` | `fees.dues` |
| 2 | Concession and waiver report | `reports.fees.concessions` | `fees.dues` |
| 3 | Fee summary (session) | `reports.fees.summary` | `fees.dues` |
| 4 | Fee due report | `reports.fees.dues` | `reports.fees.dues` |
| 5 | Fee defaulter report | `reports.fees.defaulters` | `reports.fees.defaulters` |
| 6 | Fee head-wise collection | `reports.fees.head-wise` | `fees.dues` |
| 7 | Accounts dashboard | `/accounts` (Accounts\Dashboard) | accounts ability on that route |
| 8 | Staff → attendance, **view only** | `reports.attendance.staff` | `reports.attendance.staff` |
| 9 | Student class-wise report | `reports.students.classwise` | `students.incomplete` |
| 10 | Approve late fine and concession | `fees.relief-requests` | `fees.collect` |
| 11 | Chat on Home | app Chat (already built) | `chat.use` |
| 12 | Notices | app Notices tab (already built) | `notices.view` |

Decided (owner, 2026-12-11):

- **A new role "Director"**, not Super admin. Super admin always has every
  page and cannot be narrowed (LoginControlService), so a director must not
  be a super admin. No department or designation filter is built: the role
  is the filter, and Settings → Permissions already sets a role's pages.
- **Only the mobile app layout is narrowed.** The director keeps the web ERP
  as their role's ticks give it.
- **Reports open as the ERP's own print view inside the app** (a WebView),
  with its filters, Print/PDF and Excel - no native Flutter report screens.
- Plan first; build only when the owner says so.

## 2. The one real gap: "only the app" with a role

Today one tick drives both the web page and the app screen (display-only
split, 2026-12-10). So if the Director role is ticked for only these 12
things, the web is narrowed too.

Proposal - an optional **app layout per role**:

- Settings → Permissions → Mobile app tab gets one switch per row:
  **Show in the app** (on by default).
- Off = the app hides that tile/tab/card for that role. The ability itself
  stays: the web page still opens, the API still answers.
- Nothing switched off = the app looks exactly as today (optional, as asked).
- Stored in a new table `role_app_hidden (role_id, ability)` - one row per
  hidden item, so the default (nothing hidden) needs no rows.
- `/auth/me` and `/permissions` send `app_hidden: [...]` next to
  `abilities`; the app filters its bottom bar, Home tiles, More list and
  Home cards with it.

If the owner would rather narrow the web too, §2 is not needed: tick the
Director role for only the 12 pages and stop.

## 3. Opening an ERP report inside the app

The app holds an API token; the web pages need a signed-in web session. A
WebView cannot simply open `/reports/fees/collection`.

Proposal - a one-time hand-over link:

1. App calls `POST /api/v1/web-link {page: "reports.fees.collection"}`.
2. The ERP checks the token's user has the page's ability, then returns a
   signed URL valid for 60 seconds and usable once
   (`/app/open/{one-time id}?signature=...`), stored hashed in a new table
   `app_web_links (id, user_id, route_name, expires_at, used_at)`.
3. The WebView opens it; the ERP logs that user into a web session, marks
   the link used and redirects to the page in an **app frame** (no sidebar,
   no top bar - only the report with its filters and Print/PDF/Excel).
4. Only routes on a fixed allow-list can be opened this way (the 9 web
   pages in §1). Anything else: 403.

Rules: licence and `app_access` checked as on sign-in; a blocked login gets
nothing; links never logged with their signature. PDF and Excel downloads
go to the phone's download/share sheet (the app already has `pdf_button`).

## 4. Pieces to build

ERP (school_erp):

1. Role "Director" (seed + update SQL), ticked for the 12 items in §1.
   Approving waive offs and concessions is role-fixed today (super admin
   + principal only), so `director` joins the approver roles (Q3).
2. Staff attendance **view only** in the app: today the app only has the
   mark register (`attendance.staff.mark`). A read-only month view on
   `reports.attendance.staff`, or the web report through §3. (Q2.)
3. `role_app_hidden` table + "Show in the app" switches (§2).
4. Web-link hand-over (§3): API endpoint, signed route, app-frame layout.
5. AppCatalogue: new STAFF group **Reports** (rows 1-7, 9) and row
   **Approvals** (10), so they show on the Mobile app tab.
6. docs/api.md: `web-link`, `app_hidden`; copied to the app repo.
7. Live: one update SQL (role, two tables). No change to existing data.

Mobile app (school_mobile_app):

1. A "Reports" tile on Home (and More) listing the report rows the user
   has; each opens the WebView through §3.
2. "Approvals" tile: waive off / concession requests to approve - WebView
   of `fees.relief-requests` (§3) or a native list. (Q4.)
3. Chat shortcut on Home (asked: "Chat option in home").
4. Filter every bar/tile/card by `app_hidden`.
5. Test via /mobile-web (localhost:5600), no APK unless asked.

Tests: role seed, `role_app_hidden` save + `/auth/me`, web-link (good,
expired, reused, wrong ability, blocked login, not on allow-list), the
app-frame layout renders each of the 9 pages.

## 5. Open questions

- **Q1.** §2 "Show in the app" switches - build them, or narrow the
  Director role on the web too (then §2 is skipped)?
- **Q2.** Staff attendance view: the web report in the WebView (quick),
  or a native read-only month screen in the app?
- **Q3.** Approving is fixed to roles today: only super admin and
  principal (`FeeReliefApprovalService::APPROVER_ROLES`), and the page
  needs `fees.collect`. Add `director` to the approver roles (and to who
  gets the bell), and should the page move to a new ability
  `fees.relief.approve` so the director does not also get Collect fees?
- **Q4.** Approvals in the app: WebView of the web page, or a native list
  with Approve / Refuse buttons (better on a phone)?
- **Q5.** Should Tanmay Das move from Super admin to Director once built?
