# Smart class → E-library — task list

> From [smart-class-elibrary-plan.md](smart-class-elibrary-plan.md). Made 2026-11-14.
> Progress: 118 of 119 done for Phases 0–12 (E12.4 waits for the localhost tick). Phase 13 (hand-typed E-library classes): 14 of 14 done (2026-11-16, ERP 1.26.0).
> Status: ⬜ not started · 🟨 in progress · ✅ done · ⏸ waiting for an owner answer

---

## Phase 0 — Owner answers (plan §15) — decided 2026-11-14: all suggestions

| ID | Task | Status |
|---|---|---|
| E0.1 | Q1 — new Smart class codes on or off at existing schools (suggested: off) | ✅ |
| E0.2 | Q2 — chapters class-wise (decided: yes, Class → Subject → Chapter → Topic) | ✅ |
| E0.3 | Q3 — separate subject list + one-time "Copy from Academics subjects" button | ✅ |
| E0.4 | Q4 — default role ticks (§8); teachers upload for own classes | ✅ |
| E0.5 | Q5 — per-PDF "who can read" ticks (staff / parents / students) | ✅ |
| E0.6 | Q6 — max PDF size (suggested: 20 MB) + check the live host's PHP limit | ✅ |
| E0.7 | Q7 — app: online only, no offline save | ✅ |
| E0.8 | Q8 — open log + E-library report | ✅ |
| E0.9 | Q9 — upload from web only, not from the app | ✅ |
| E0.10 | Q10 — other books = general subjects, no class (decided) | ✅ |
| E0.11 | Q11 — "Whole chapter" PDF allowed besides topic PDFs | ✅ |
| E0.12 | Q12 — Games/Quiz on general subjects straight under the subject | ✅ |
| E0.13 | Q13 — no notification when a PDF is replaced | ✅ |
| E0.14 | Q14 — who is told about a class PDF (suggested: that class's parents, students, teachers) | ✅ |
| E0.15 | Q15 — Coming soon only when Games/Quiz is ticked on the License Admin | ✅ |

## Phase 1 — Licence (ERP + License server)

> **One time only:** all four codes (Smart class + E-library + Games + Quiz) go into the License server in this
> one update, so the License server needs no code or DB change again when Games and Quiz are built (plan §4.3).

| ID | Task | Plan § | Status |
|---|---|---|---|
| E1.1 | ERP folder `packages/insidedigit/erp-licence`: add `smart_class`, `smart_elibrary`, `smart_games`, `smart_quiz` to `LicenseState::MODULES` | 4.4 | ✅ |
| E1.2 | ERP `LicenseModules::MAP` + doc block: `smart_class` → `smartclass.*`, `elibrary.*`, `games.*`, `quiz.*`; each sub-module → its own prefix | 4.2 | ✅ |
| E1.3 | Existing schools: new codes on/off as per Q1 (if off: not on just because the file is older) | 4.4 | ✅ |
| E1.4 | License server (`license_admin`): 4 names in `config/license.php` | 4.4 | ✅ |
| E1.5 | License server client form: sub-modules indented under Smart class; disabled when Smart class is unticked | 4.4 | ✅ |
| E1.6 | License server migration for existing clients (as per Q1, resumable) | 4.4 | ✅ |
| E1.7 | License server tests: form saves the codes; issued file carries them | 4.4 | ✅ |
| E1.8 | ERP tests: `smart_class` off → everything off; `smart_elibrary` off → E-library off, Subjects stays | 13 | ✅ |

## Phase 2 — Separate database, tables, models

| ID | Task | Plan § | Status |
|---|---|---|---|
| E2.1 | `smartclass` connection in `config/database.php`; `SMARTCLASS_DB_*` in `.env.example` (empty = main DB's value) | 5 | ✅ |
| E2.2 | Tests: `smartclass` connection uses `school_erp_test` | 5 | ✅ |
| E2.3 | `database/migrations/smartclass/` folder, loaded by the service provider; `migrate` runs it | 5 | ✅ |
| E2.4 | Migration `sc_subjects` (with `is_class_subject`) + `sc_subject_classes` | 6.1 | ✅ |
| E2.5 | Migration `sc_chapters` + `sc_topics` | 6.1 | ✅ |
| E2.6 | Migration `sc_documents` (incl. `notified_at`, sha256, who-can-read ticks) | 6.2, 10A.1 | ✅ |
| E2.7 | Migration `sc_document_opens` | 6.2 | ✅ |
| E2.8 | Models in `app/Models/SmartClass/` (Subject, SubjectClass, Chapter, Topic, Document, DocumentOpen), `$connection = 'smartclass'`, soft deletes | 5 | ✅ |
| E2.9 | Main-DB name loader: class names + uploader names, one query each per request | 5 | ✅ |
| E2.10 | Dev DB `school_erp_barage_smartclass` and dusk `school_erp_smartclass` created; `.env` / `.env.dusk.local` keys | 5 | ✅ |
| E2.11 | Tests: models on the `smartclass` connection, no cross-DB joins | 13 | ✅ |

## Phase 3 — Permissions, menu, scope

| ID | Task | Plan § | Status |
|---|---|---|---|
| E3.1 | `Abilities.php`: `smartclass.subjects`, `elibrary.view/manage/general/reports/settings/child` with defaults + plain-English lines | 8 | ✅ |
| E3.2 | `Abilities.php`: `games.view/child`, `quiz.view/child` (for Coming soon) | 8, 11.0 | ✅ |
| E3.3 | `elibrary.child`, `games.child`, `quiz.child` into the parent app list | 8 | ✅ |
| E3.4 | `Menu.php`: group **Smart class** → E-library, Manage E-library, Subjects, Games, Quiz; report under Reports; settings under Settings; heading hidden when no item visible | 3.1, 8 | ✅ |
| E3.5 | Routes: `can:` on every web route (no routes yet - each page agent adds `can:` with its route; Manage E-library needs elibrary.manage OR elibrary.general) | 8 | ✅ |
| E3.6 | Main migration `grant_elibrary_abilities` — default ticks for edited roles (insertOrIgnore); signed-in phone tokens get the new abilities | 8 | ✅ |
| E3.7 | `ElibraryScope` (own class): teacher = own classes for class subjects; parent = children's classes; student = own class; general subjects = no class limit | 8 | ✅ |
| E3.8 | Tests: each ability gates its menu + page; per-user block; no tick boxes when licence off | 13 | ✅ |

## Phase 4 — Smart class → Subjects

| ID | Task | Plan § | Status |
|---|---|---|---|
| E4.1 | Subjects page with two tabs: Class subjects / General subjects | 9.1 | ✅ |
| E4.2 | Add/Edit subject drawer: name, "Is this a class subject?", short name, colour; classes only when Yes (at least one) | 3.2, 9.1 | ✅ |
| E4.3 | Kind cannot change once chapters/PDFs exist (message says why) | 3.2 | ✅ |
| E4.4 | Remove (soft delete, red button, app modal) — blocked while chapters/PDFs are under it, with counts | 9.1 | ✅ |
| E4.5 | Active on/off; sort order | 6.1 | ✅ |
| E4.6 | "Copy from Academics subjects" one-time button (if Q3 = yes) | 15 | ✅ |
| E4.7 | Tests: class subject needs a class; general saves with none; remove blocked when used; kind lock | 13 | ✅ |

## Phase 5 — Manage: class subjects (Class → Subject → Chapter → Topic → PDF)

| ID | Task | Plan § | Status |
|---|---|---|---|
| E5.1 | `ElibraryFiles` service: PDF check by content, size limit, private disk `smartclass/elibrary/<y>/<m>/`, sha256 one copy, page count, cover image | 7 | ✅ |
| E5.2 | Manage page, Class subjects tab: Class dropdown → Subject dropdown (class change empties subject/chapter/topic) | 9.2 | ✅ |
| E5.3 | Chapter list: add/edit drawer (number, name), drag to reorder, remove | 9.2 | ✅ |
| E5.4 | Topics under the chosen chapter: add/edit, reorder, remove | 9.2 | ✅ |
| E5.5 | Upload PDF drawer on a topic: title, who can read, cover, file | 9.2 | ✅ |
| E5.6 | Several PDFs at once into one topic (title = file name, editable) | 9.2 | ✅ |
| E5.7 | "Whole chapter" PDF (if Q11 = yes) | 15 | ✅ |
| E5.8 | PDF row actions: edit title/ticks, replace file, active on/off, reorder, remove | 6.2 | ✅ |
| E5.9 | Teacher sees only own classes in the Class dropdown (ElibraryScope) | 8 | ✅ |
| E5.10 | Save checks: topic belongs to a chapter of that subject; chapter class is one of the subject's classes | 6.2 | ✅ |
| E5.11 | Tests: upload rules (non-PDF, renamed .exe, over-size, same file twice), save checks, teacher scope | 13 | ✅ |

## Phase 6 — Manage: general subjects (Subject → PDF, no class)

| ID | Task | Plan § | Status |
|---|---|---|---|
| E6.1 | General subjects tab: Subject dropdown only, no class anywhere | 9.2 | ✅ |
| E6.2 | PDF list / cover grid for the subject | 9.2 | ✅ |
| E6.3 | Upload drawer: title, author, language, who can read, cover, file; several at once | 9.2 | ✅ |
| E6.4 | Row actions: edit, replace, active, reorder, remove | 9.2 | ✅ |
| E6.5 | Needs `elibrary.general` (not `elibrary.manage`) | 8 | ✅ |
| E6.6 | Tests: general PDF with chapter/topic refused; manage-only user cannot upload here, and the other way round | 13 | ✅ |

## Phase 7 — Read screen (web)

| ID | Task | Plan § | Status |
|---|---|---|---|
| E7.1 | E-library page, two tabs: Class subjects / General subjects | 9.3 | ✅ |
| E7.2 | Class subjects: Class dropdown (staff), subject cards → chapters → topics → PDF list | 9.3 | ✅ |
| E7.3 | General subjects: subject cards → cover grid (no class) | 9.3 | ✅ |
| E7.4 | Search over titles on both tabs | 9.3 | ✅ |
| E7.5 | File route `/smart-class/elibrary/documents/{id}/file`: login, permission, licence, class and who-can-read checks; inline stream | 7 | ✅ |
| E7.6 | Full page PDF viewer (PDF.js): pages, zoom, page number; download/print follow the setting | 9.3 | ✅ |
| E7.7 | Open log: one row per open, same person within 30 min not counted again | 6.2 | ✅ |
| E7.8 | Mobile width layout for the read screen and viewer | 9.3 | ✅ |
| E7.9 | Tests: no login, other class, `for_parents` off, removed PDF → 404, open logged once per 30 min | 13 | ✅ |

## Phase 8 — Settings and report

| ID | Task | Plan § | Status |
|---|---|---|---|
| E8.1 | Settings → E-library settings: max PDF size (server limit shown, cannot save higher), allow download | 9.4 | ✅ |
| E8.2 | Reports → E-library report: date range, kind, class, subject; opens + different readers | 9.5 | ✅ |
| E8.3 | Report drill-down: who opened a PDF | 9.5 | ✅ |
| E8.4 | Tests: settings saved and used by upload; report counts (report counts done: ElibraryReportTest; settings part goes with E8.1) | 13 | ✅ |

## Phase 9 — Notifications (new PDF)

| ID | Task | Plan § | Status |
|---|---|---|---|
| E9.1 | `SmartClassAudience`: who can open this PDF (same `ElibraryScope`), uploader left out, one per parent | 10A.2 | ✅ |
| E9.2 | `ElibraryPdfAdded` notification: database channel (web bell) + push channel | 10A.5 | ✅ |
| E9.3 | Text: "New in E-library" + subject · class · chapter: topic; general subject without class | 10A.3 | ✅ |
| E9.4 | Several files at once → one notification ("5 new PDFs in …") | 10A.4 | ✅ |
| E9.5 | Inactive PDF: sent when made active, once only (`notified_at`); not sent on replace (Q13) | 10A.1 | ✅ |
| E9.6 | Sent straight away, recipients in chunks (no queue on live) | 10A.5 | ✅ |
| E9.7 | Bell click opens the read screen at that topic / subject | 10A.3 | ✅ |
| E9.8 | Tests: right class told, other class not; general → all; uploader not; `for_parents` off; licence/permission off → none; batch = one | 13 | ✅ |

## Phase 10 — Games / Quiz "Coming soon"

| ID | Task | Plan § | Status |
|---|---|---|---|
| E10.1 | Sidebar Games / Quiz items with "Coming soon" badge while the person has no content to open | 11.0 | ✅ |
| E10.2 | Coming soon page with the message, no other buttons | 11.0 | ✅ |
| E10.3 | Content check per person, one count query, cached for the request | 11.0 | ✅ |
| E10.4 | Tests: licence on + permission + no content → Coming soon; licence or permission off → not shown | 13 | ✅ |

## Phase 11 — API and mobile app

| ID | Task | Plan § | Status |
|---|---|---|---|
| E11.1 | `GET /api/v1/elibrary/classes` (staff classes / parent's children) | 10 | ✅ |
| E11.2 | `GET /elibrary/subjects?kind=class&class_id=` and `?kind=general` | 10 | ✅ |
| E11.3 | `GET /elibrary/subjects/{id}/chapters` (with topics + counts) | 10 | ✅ |
| E11.4 | `GET /elibrary/topics/{id}/documents` and `/elibrary/subjects/{id}/documents` (general, paged) | 10 | ✅ |
| E11.5 | `GET /elibrary/documents/{id}/file` — token auth, same checks, logs the open | 10 | ✅ |
| E11.6 | `GET /api/v1/smart-class/modules` — each sub-module `ready` / `coming_soon` | 11.0 | ✅ |
| E11.7 | Push tap data: `type=elibrary.added`, subject/chapter/topic ids | 10A.5 | ✅ |
| E11.8 | API tests: abilities, parent `child_id` scope, licence off → 403 | 13 | ✅ |
| E11.9 | `docs/api.md` updated and copied to `E:\others\sbm\school_mobile_app` | 10 | ✅ |
| E11.10 | App: E-library tile/tab shown by token ability; two tabs | 10 | ✅ |
| E11.11 | App: Class subjects flow — class/child picker → subjects → chapters → topics | 10 | ✅ |
| E11.12 | App: General subjects flow — subjects → cover grid | 10 | ✅ |
| E11.13 | App: in-app PDF viewer (session cache only); no download if the setting is off | 10 | ✅ |
| E11.14 | App: push tap opens the right topic / subject | 10A.3 | ✅ |
| E11.15 | App: Games / Quiz tiles with "Coming soon" from the modules API | 11.0 | ✅ |
| E11.16 | `GET /elibrary/home` — labels, tabs, picker (class / child / none), can_download — all words from the server (`__()`, hi.json) | 10B | ✅ |
| E11.17 | `GET /elibrary/documents/{id}/cover`; `size_label`, `added_label`, chapter `label` made by the server | 10B | ✅ |
| E11.18 | App: no fixed words for Smart class — every label, tab, message, badge from the API (only icons + layout in the app) | 10B | ✅ |

## Phase 12 — Words, chatbot, live, deploy

| ID | Task | Plan § | Status |
|---|---|---|---|
| E12.1 | Easy English check on every new screen | 3 | ✅ |
| E12.2 | All new text keys in `hi.json` | 3 | ✅ |
| E12.3 | Chatbot `Data/Topics/SmartClass.php` (English only, no names in examples) | 3 | ✅ |
| E12.4 | Dusk: upload a topic PDF and a general PDF, open both in the viewer — tests/Browser/ElibraryManageScreenTest.php is there but skips until the localhost licence has Smart class ticked on the License server | 13 | ⏸ |
| E12.5 | `docs/design/smart-class-create.sql` — smart class DB tables | 12 | ✅ |
| E12.6 | `docs/design/smart-class-main-update.sql` — ability grants + settings row (main DB) | 12 | ✅ |
| E12.7 | `new-school.bat` creates `<db>_smartclass` and fills the `.env` key | 12 | ✅ |
| E12.8 | Go-live notes: `.env` keys, writable `storage/app/private/smartclass/`, PHP upload limit | 12 | ✅ |
| E12.9 | Update package `school-erp-update-<ver>-<date>` in `E:\others\sbm\deploy\` (no storage / .env) | 12 | ✅ |
| E12.10 | License server: deploy the new module codes to license-erp.schoolopedia.ai.in | 4.4 | ✅ |

---

### How to split the work (once "go")

- Phases 1–3 first, one after another (everything else needs them).
- Then parallel agents on disjoint files: **Phase 4**, **Phase 5** (owns `ElibraryFiles`), **Phase 8**,
  **Phase 10**. Phase 6 and 7 start once E5.1 (`ElibraryFiles`) is done.
- Phase 9 after 5–6 (needs the upload save). Phase 11 after 7 and 9. Phase 12 last.
- Each agent runs only its own + related tests, one after another, in `school_erp_test`.

## Phase 13 — E-library classes typed by hand (plan §3.3, owner 2026-11-16) — waits for "go"

| ID | Task | Plan § | Status |
|---|---|---|---|
| E13.1 | `sc_classes` table + model; subject gets `sc_class_id` (null = general), unique (class, name); drop `sc_subject_classes`, `sc_chapters.class_id` | 3.3 | ✅ |
| E13.2 | Data migration: one E-library class per ERP class in use (name copied once), split shared subjects per class, chapters follow their class | 3.3 | ✅ |
| E13.3 | `ElibraryScope`: no class limits — every reader sees every E-library class; manage = ability only; who-can-read ticks kept | 3.3 | ✅ |
| E13.4 | Manage → Class subjects step-wise: Classes → Subjects → Chapters → Topics → PDFs (add/edit/reorder/remove at each step) | 3.3 | ✅ |
| E13.5 | Manage → General subjects: Subject → optional Chapter → optional Topic; upload at any of the three | 3.3 | ✅ |
| E13.6 | Smart class → Subjects menu item folded into Manage; `smartclass.subjects` = add/remove classes and subjects | 3.3 | ✅ |
| E13.7 | Read screen: E-library Class dropdown for everybody; general subjects with optional chapters/topics | 3.3 | ✅ looked at 360 + 1280 (2026-11-16, rendered from a test; 768 not looked at) |
| E13.8 | Notifications: everyone who can read (no class filter, no child_id) | 3.3 | ✅ |
| E13.9 | Report: class filter = E-library classes | 3.3 | ✅ |
| E13.10 | API: picker = E-library classes for all; `class_id` = E-library class; general chapters/topics; drop `child_id`; `docs/api.md` + copy to the app repo | 3.3 | ✅ |
| E13.11 | App: class picker for everybody (no child picker); general subject chapters/topics; notification routing without child_id | 3.3 | ✅ |
| E13.12 | Chatbot topic + help docs + hi.json for the new words | 3.3 | ✅ |
| E13.13 | Tests updated (SmartClass/*, ElibraryApiTest, notifications, app) | 3.3 | ✅ combined run 380 passed, 3 known LicenseTest timezone fails |
| E13.14 | Live: smartclass DB update SQL (with the data turn-over), ERP update package | 3.3 | ✅ deploy/school-erp-update-1.26.0-2026-11-16; new APK still to build (owner) |

## Phase 14 — Subject logo (owner 2026-11-16)

| ID | Task | Plan § | Status |
|---|---|---|---|
| E14.1 | Subject logo (ERP + API + live) | 3.3 | ✅ logo upload (JPG/PNG/WebP ≤ 1 MB → 256² WebP), flat-book default (inline SVG on web, server PNG for the app), `icon_url` never null; looked at 360 + 1280 light/dark (768 not looked at); deploy/school-erp-update-1.26.1-2026-11-16 |
| E14.2 | Subject logo in the app | 3.3 | ✅ `icon_url` loaded with the token (own server only), 46 px rounded square; empty square while loading / on failure / null; elibrary tests 52 passed (4 new), analyze clean, previews 360/768 re-rendered |

## Phase 15 — Explorer layout

| ID | Task | Plan § | Status |
|---|---|---|---|
| E15.1 | Manage E-library as an explorer tree (owner 2026-11-16) | 3.3 | ✅ tree (Alpine, keyboard, search) + address bar + toolbar + Details list with ⋯ menus; phone drill-down + Folders drawer; chapters/topics load per subject (ElibraryTree); SmartClass + Permissions 201 passed; looked at 1280 light/dark, 768, 360 (rendered from a test); live click → server round trip and Dusk not run; waits for owner's OK on screenshots before deploy |

## Phase 16 — Flip books (owner 2026-11-20; plan: elibrary-flipbook-plan.md)

| ID | Task | Plan § | Status |
|---|---|---|---|
| F1 | Tables + models + settings columns + live SQL | 3, 14 | ✅ migrations run on dev; `smart-class-flipbook-update.sql`, `smart-class-flipbook-main-update.sql` |
| F2 | PDF upload max 10 at once | 2, 5.1 | ✅ server + drawer (11th refused before upload) |
| F3 | `ElibraryBooks` service + JSON routes (start, pages ≤10, status, parts, page image) | 14.1, 14.3 | ✅ ElibraryBooks/Links/Routes tests + Manage/Notifications/Read = 105 passed; over-post_max_size → 422 JSON on book routes |
| F4 | Browser zip reader (fflate), checks, centred-modal reasons, batches, resume | 6.2, 7 | ✅ fflate 0.8.2; batches ≤10 pages and ≤90% of server limit; run in node vs real zips, fetch mocked; not run in a browser (dev licence has smart_class off) |
| F5 | `ElibraryBookLinks` (suggest, Make chapters from contents) | 5.3, 14.2 | ✅ |
| F6 | Manage: Upload book zip drawer, Check contents, book rows; read screen "App only" | 5, 6.2 | ✅ ManageBooks 9 + Manage/Read/Explorer 66 passed; npm run build ok; screens NOT looked at (licence) — Dusk ElibraryBookUploadScreenTest ready, skips until Smart class is on for localhost |
| F7 | Settings: biggest page, most pages | 4 | ✅ 100–5120 KB, 1–1000 pages; settings test 18 passed |
| F8 | Claude prompt + Copy prompt | 7.1 | ✅ resources/elibrary/book-zip-prompt.md |
| F9 | API: format, book manifest, page stream, book_links; docs/api.md copied | 8, 14.4 | ✅ api tests 39 passed; size_label null for a book; 5 new home labels |
| F10 | Flutter flip viewer (PDF + book), drawn Contents page, Open in book | 6.1 | ◐ built (own page turn, pdfx), analyze clean, 71 tests green, previews looked at; not on a device yet (MA-67/68) |
| F11 | Help, go-live notes, tests, version | 9, 10 | ✅ help + go-live notes; version bump and update package when the owner says deploy |
