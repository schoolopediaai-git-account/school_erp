# Smart class → E-library — plan

> Status: **building** (started 2026-11-14). All §15 answers = my suggestion. Progress: [smart-class-elibrary-tasks.md](smart-class-elibrary-tasks.md)
> Games and Quiz get their own plans later. This plan builds the **Smart class** frame they will share
> (its database, its subjects, chapters and topics, its licence and permissions) plus the first sub-module,
> **E-library**.

---

## 1. In one line

A new main module **Smart class** with three sub-modules — **E-library**, **Games**, **Quiz**. The school adds
Smart class subjects of two kinds:

- **Class subject** (Maths, Science …): **Class → Subject → Chapter → Topic**, and under each topic sit that
  topic's E-library PDFs, games and quizzes.
- **General subject** (Novel, Story book, General knowledge …): no class is chosen — **Subject → PDFs** directly.

E-library comes first. Everything is managed from the ERP admin panel, read on the web and on the mobile app,
switched on/off from the License Admin, shown per role by role permissions, and kept in its **own database**.

---

## 2. What we will build (E-library phase)

| # | Item | Where |
|---|---|---|
| 1 | Sidebar group **Smart class** with **E-library** (and later Games, Quiz) | ERP web |
| 2 | **Smart class subjects** — one list, two kinds (class / general), shared by E-library, Games and Quiz | ERP web |
| 3 | **Chapters & topics** for class subjects, per class | ERP web |
| 4 | **Upload PDF** — class subject: to a topic; general subject: straight to the subject | ERP web |
| 5 | **Read** screen: class subjects as Class → Subject → Chapter → Topic → PDFs; general subjects as Subject → PDFs; PDF opens inside the page | ERP web |
| 6 | E-library tab on the app: the same two flows, PDF opens in the app | Mobile app |
| 7 | **E-library settings**: max PDF size, allow download yes/no | ERP → Settings |
| 8 | **E-library report**: which PDFs were opened how many times (see Q8) | ERP web |
| 8A | **Notification** on every new PDF (later new game / new quiz): push on the phone + bell on the web (§10A) | App + ERP web |
| 9 | Licence: `smart_class` main module + one code per sub-module | License Admin + ERP |
| 10 | Role permissions for every menu item and action | Settings → Permissions |
| 11 | Separate database `<main>_smartclass` | Server |

**Games and Quiz in this phase:** licence codes on the License Admin + a **"Coming soon"** item in the ERP
sidebar and the app (§11.0). Their real pages come with their own plans.

**Not in this phase:** Games and Quiz content screens, video/audio files, notes/highlights inside the PDF, offline download in the
app (see Q7), teachers assigning a PDF as homework.

---

## 3. Project rules that apply (already decided)

- **Dropdowns come from tables** — subjects, chapters, topics, classes: all from tables, nothing hard-coded.
- **Class and Section are two separate dropdowns** from `ClassSectionOptions`; class change empties the
  subject, chapter and topic below it. (Section is not used here — content is per class.)
- All panels (add subject, add chapter, upload) are `<x-drawer>` — right edge to the sidebar.
- No native `alert/confirm/prompt`; the app's own modal. Close buttons say **"Cancel"**.
- **Remove is a soft delete** with the red, separate Remove button.
- Easy English on screen (class-10 level); every text key in `hi.json` too.
- Live server is FTP-only: no queue, no cron. Nothing in this module needs either.
- Live DB: ship **update SQL** (main DB grants) + **create SQL** (new smart class DB). Never replace a DB, never
  touch storage or the licence.
- API changes → `docs/api.md`, copied to `E:\others\sbm\school_mobile_app`.
- Tests in the one test database `school_erp_test`; only the task's own + related tests.
- Chatbot: a `Data/Topics/SmartClass.php` topic so "how do I upload a chapter PDF" is answered (English only).
- Board is never shown — not on these screens either.

### 3.1 Two controls — License Admin and role permission (decided 2026-11-14)

Who sees Smart class is decided by **two separate switches**. Both must say yes.

| Control | Who sets it | Decides | Where |
|---|---|---|---|
| **Module on/off** | Us, on the **License Admin** panel (per school) | Is Smart class / E-library / Games / Quiz there **at all** at this school | `license-erp.schoolopedia.ai.in` → client → modules ticks (§4) |
| **Menu and page access** | The school, on **ERP → Settings → Permissions** (per role, and per user on Login access) | **Which roles / people** see each Smart class menu item and can do each action | ERP role permissions (§8) |

How they work together:

| License Admin | Role permission | Result |
|---|---|---|
| `smart_class` **off** | anything | Whole **Smart class** menu gone for everybody. Every page and `/api/v1/elibrary/*` → 403. Its tick boxes are hidden on Settings → Permissions |
| `smart_class` on, `smart_elibrary` **off** | anything | E-library items gone for everybody; Smart class → Subjects stays (Games/Quiz can still use it) |
| both on | role **not** ticked | That menu item is hidden for that role, page and API → 403 |
| both on | role ticked | Menu item shows, page works |

Rules:
- **No role is hard-coded.** Every Smart class menu item has its own `ability` in `Menu.php`; the sidebar shows an
  item only if the logged-in person has that ability. The **Smart class** group heading shows only when at least
  one item under it is visible.
- The school **cannot** switch the module on from the ERP — only the License Admin can. The school **can** decide
  which roles use it once it is on.
- Switching the module off on License Admin does **not** wipe the school's role ticks or the data. When it is
  switched on again, everybody gets back exactly what they had, and all PDFs are still there.
- The same two checks apply to the mobile app: the E-library tab shows only if the licence has the module
  **and** the token has `elibrary.view` / `elibrary.child`.

### 3.2 Two kinds of subject (decided 2026-11-14)

When a Smart class subject is added, the form asks one question: **"Is this a class subject?"** (Yes / No).

**A. Class subject — Yes** (Maths, Science, English, Hindi …)

```
Class  →  Subject  →  Chapter  →  Topic  →  ┌ E-library PDFs   (this phase)
                                             ├ Games            (later)
                                             └ Quiz             (later)
```

- The subject is ticked for the classes it is taught in (Maths → I to X).
- Chapters are **per class**: Maths class V and Maths class IX have their own chapters.
- Topics sit under a chapter.
- E-library PDFs, games and quizzes all hang on a **topic** (see Q11 for a whole-chapter PDF).
- Readers pick the class first (parent/student: their own class is already picked), then subject, chapter,
  topic.

**B. General subject — No** (Novel, Story book, General knowledge, Moral science …)

```
Subject  →  ┌ E-library PDFs   (this phase)
            ├ Games            (later — Q12)
            └ Quiz             (later — Q12)
```

- **No class is chosen** anywhere — not when adding the subject, not when uploading, not when reading.
- No chapters, no topics: the PDF is uploaded **straight to the subject**.
- Every reader with E-library access sees general subjects, whatever their class.
- This takes the place of the earlier "Other books" + "Book types" idea: a novel shelf is simply a general
  subject called "Novel". Author and language stay as optional fields on the PDF.

The kind is saved as `is_class_subject` (yes/no) on the subject — a program switch, not a dropdown list.
It **cannot be changed** once chapters or PDFs are under the subject (the screen says why); before that it can.

### 3.3 E-library classes are its own, typed by hand (owner, 2026-11-16) — replaces the class parts of §3.2, §6, §8, §9, §10, §10A

E-library classes are **not** the ERP's classes. They are a separate list the school types in, step by step:

```
Class subjects:    Class name → Subject name → Chapter name → Topic name → PDFs
                   (PDF on a topic, or "Whole chapter" on the chapter)
General subjects:  Subject name → [Chapter name] → [Topic name] → PDFs
                   (chapter and topic optional: a PDF can sit on the subject, a chapter, or a topic)
```

Decided with the owner (2026-11-16):

| Point | Decision |
|---|---|
| Class list | New table `sc_classes` (name, sort order, on/off, soft delete), typed on the Manage page. **No link** to the ERP's classes anywhere. |
| Subject | Belongs to **one** E-library class (Maths of Class V and Maths of Class VI are two subjects). `sc_subject_classes` goes. General subjects have no class. |
| Chapters / topics | Hang on the subject only (no `class_id`). General subjects may have them too — optional. |
| Who reads what | Everyone with E-library access sees **all** E-library classes and picks one — staff, parents and students alike. No "own class / child's class" filter. The per-PDF "who can read" ticks (staff / parents / students) stay. |
| Who manages | Anyone with `elibrary.manage` manages **every** E-library class — no "teacher's own classes" rule. `elibrary.general` for general subjects stays. |
| Notification on a new PDF | **Everyone who can read it** (by the who-can-read ticks), class or general. No class filter, no `child_id`. |
| App / API | Picker = the E-library classes for everybody (`picker.kind = "class"`), `class_id` = an E-library class id. `child_id` and the parent "child" picker go. |
| Report | Class filter = E-library classes. |

Screens:
- **Manage E-library → Class subjects:** step-wise — left to right (stacked on a phone): **Classes** (add/edit/reorder/remove) → **Subjects of that class** → **Chapters** → **Topics** → PDFs. Each step opens when the one before is picked; changing a step empties the steps after it.
- **Manage E-library → General subjects:** **Subjects** → (optional) Chapters → (optional) Topics; an **Upload PDF** button on the subject, on a chapter, and on a topic.
- **Smart class → Subjects** page is folded into Manage (subjects are now made inside a class). Its menu item goes; `smartclass.subjects` stays as the tick for adding/removing classes and subjects. (Games and Quiz will hang on the same class → subject → chapter → topic.)
- **Read screen / app:** Class dropdown with the E-library classes for everybody → subjects → chapters → topics → PDFs. General: subjects → (chapters → topics if any) → PDFs.

Data already entered (dev / demo): a migration turns it over — one E-library class per ERP class that has subjects, named as in the ERP (a one-time copy of the **name** only, no link kept); a subject ticked for three classes becomes three subjects, its chapters go with the class they were made for. Live gets the same as update SQL.

---

## 4. Licence — main module and sub-modules

### 4.1 New module codes

| Code | Name on License Admin | What it switches |
|---|---|---|
| `smart_class` | Smart class | The whole group: subjects + all three sub-modules |
| `smart_elibrary` | Smart class – E-library | E-library only |
| `smart_games` | Smart class – Games | Games only (later) |
| `smart_quiz` | Smart class – Quiz | Quiz only (later) |

Rule: a sub-module works only when **both** `smart_class` and its own code are on. Turn off `smart_class` and
all three go, whatever their own ticks say.

### 4.2 How it plugs into the ERP (`app/Support/License/LicenseModules.php`)

```php
'smart_class'    => ['smartclass.*', 'elibrary.*', 'games.*', 'quiz.*'],
'smart_elibrary' => ['elibrary.*'],
'smart_games'    => ['games.*'],
'smart_quiz'     => ['quiz.*'],
```

The existing rule ("an ability goes when **any** module that owns it is off") gives the main/sub behaviour for
free. Sidebar, routes, buttons, API tokens and the Permissions screen all follow, as for every other module.

### 4.3 One update on the License server — all four codes at once (decided 2026-11-14)

The License server (license-erp.schoolopedia.ai.in) gets **all four** codes — `smart_class`, `smart_elibrary`,
`smart_games`, `smart_quiz` — in **one** code + DB update, in this phase. When Games and Quiz are built later,
the License server needs **no** change again: no new code, no migration, no deploy there. Only the ERP is updated.
The same goes for the ERP's licence folder (`LicenseState::MODULES`): all four codes go in now.

### 4.4 Places to change

| Repo | Change |
|---|---|
| ERP code: licence package in `packages/insidedigit/erp-licence` (a folder inside this ERP repo — only its name says "insidedigit"; it is **not** a server) | Add the 4 codes to `LicenseState::MODULES` |
| ERP `LicenseModules::MAP` | The 4 lines above + the doc block |
| License server **license-erp.schoolopedia.ai.in** (repo `E:\others\sbm\license_admin`; the old insidedigit.com server is not used) — `config/license.php` | The 4 names; show sub-modules indented under Smart class, and untick-disable them when Smart class is off (screen only — the ERP enforces it anyway) |
| `license_admin` migration | Existing clients: see Q1 (on or off by default) |
| License Admin tests | Client form saves the codes; issued file carries them |

---

## 5. Separate database

Same pattern as staff chat (`chat` connection, `<main>_chat`):

- New connection **`smartclass`** in `config/database.php`.
- `.env` keys — every empty key takes the main DB's value:

  ```
  SMARTCLASS_DB_DATABASE=school_erp_smartclass
  SMARTCLASS_DB_HOST=
  SMARTCLASS_DB_PORT=
  SMARTCLASS_DB_USERNAME=
  SMARTCLASS_DB_PASSWORD=
  ```

- One smart class DB **per main DB** (dev `school_erp_barage_smartclass`, dusk `school_erp_smartclass`), never
  shared between main DBs.
- Models in `app/Models/SmartClass/*` with `protected $connection = 'smartclass'`.
- Migrations in `database/migrations/smartclass/`, loaded by the service provider like `migrations/chat`.
- All tables start with `sc_`, so a one-database host can set the name to the main DB and still be safe.
- Tests: the connection points at `school_erp_test`, like chat.
- **No foreign keys across databases.** `class_id`, `user_id` are plain numbers from the main DB. Class names and
  uploader names are read from the main DB once per request (one query each).
- Every smart class action writes only to the smart class DB (no transaction covers two DBs).
- Stays in the main DB: permissions, the E-library settings row, nothing else.
- `new-school.bat` and the deploy notes create the second DB and fill the `.env` key.

---

## 6. Tables (smart class DB)

### 6.1 Shared by E-library, Games, Quiz

**`sc_subjects`** — the Smart class subject list (separate from the Academics subjects; see Q3)

| Column | Meaning |
|---|---|
| id | |
| name | "Mathematics", "Novel" … unique among non-removed rows |
| is_class_subject | 1 = class subject (Class → Subject → Chapter → Topic); 0 = general subject (Subject → PDFs) — §3.2 |
| short_name | Optional, for small screens |
| colour | Card colour on the read screen (optional) |
| sort_order | |
| is_active | Hidden from readers when off |
| created_by / updated_by | main DB `users.id` |
| timestamps, deleted_at | soft delete |

**`sc_subject_classes`** — class subjects only: which classes the subject is for (`subject_id`, `class_id`).
A class subject needs at least one class. General subjects never have rows here.

**`sc_chapters`** — class subjects only

| Column | Meaning |
|---|---|
| id | |
| subject_id | → sc_subjects (must be a class subject) |
| class_id | main DB class (must be one of the subject's classes) |
| number | Chapter number shown ("Ch 3") |
| name | |
| sort_order, is_active, created_by, timestamps, deleted_at | |

**`sc_topics`** — `id, chapter_id, name, sort_order, is_active, created_by, timestamps, deleted_at`

Chapters and topics are **shared**: Games and Quiz will hang their rows on the same `topic_id`.

### 6.2 E-library

**`sc_documents`** — one row per uploaded PDF

| Column | Meaning |
|---|---|
| id | |
| subject_id | Always filled |
| chapter_id, topic_id | Class subject: both filled (topic required; Q11). General subject: both empty |
| title | Shown to readers |
| author, language | Optional (useful for novels / story books) |
| cover_path | Optional cover image; without one a plain PDF icon is shown |
| file_path | Private disk path |
| file_size, page_count, sha256 | sha256: the same file uploaded twice shares one copy on disk |
| original_name | |
| for_staff, for_parents, for_students | Who can read it (default all ticked; Q5) |
| sort_order, is_active | |
| uploaded_by | main DB `users.id` |
| timestamps, deleted_at | |

The program checks on save: class subject → topic must belong to a chapter of that subject; general subject →
chapter/topic must be empty. A class subject PDF's class is its chapter's class — no class column on the PDF.

**`sc_document_opens`** — `document_id, user_id, opened_at, via (web/app)` for the report (Q8). One row per open,
the same person within 30 min not counted twice.

---

## 7. Files

- **PDF only** (checked by content, not just the name). Covers: JPG/PNG/WebP.
- Kept on the **private disk** at `smartclass/elibrary/<year>/<month>/<random>.pdf` — never in `public/`.
- Served only through a controller that checks login, permission, licence and — for class subjects — the
  reader's class (`/smart-class/elibrary/documents/{id}/file`). Streamed with `Content-Disposition: inline`.
- Max size from E-library settings (default **20 MB**, see Q6). The live host's PHP `upload_max_filesize` /
  `post_max_size` must allow it — the settings page shows the server limit beside the box and will not save
  a bigger number.
- Removing a PDF is a soft delete; the file stays on disk while any row (removed ones included) points at it.
- "Allow download" setting off → the web viewer hides the download/print buttons. (A determined user can still
  save a PDF that is shown; we say so on the settings page in plain words.)

---

## 8. Role permissions

New group **Smart class** on Settings → Permissions and on each person's Login access page. Every Smart class
menu item and button is shown/hidden by these ticks — see §3.1 for how they combine with the License Admin switch.

| Menu item (sidebar → Smart class) | Shown when the person has |
|---|---|
| E-library | `elibrary.view` |
| Manage E-library | `elibrary.manage` or `elibrary.general` |
| Subjects | `smartclass.subjects` |
| Reports → E-library report | `elibrary.reports` |
| Settings → E-library settings | `elibrary.settings` |
| Games | `games.view` — shows **"Coming soon"** until content exists (§11.0) |
| Quiz | `quiz.view` — shows **"Coming soon"** until content exists (§11.0) |

| Ability | What it allows |
|---|---|
| `smartclass.subjects` | Smart class → Subjects: add, edit, remove subjects (both kinds) and pick a class subject's classes |
| `elibrary.view` | E-library read screen on web + app tab: open the PDFs meant for them |
| `elibrary.manage` | Class subjects: chapters, topics, upload/replace/remove PDFs |
| `elibrary.general` | General subjects: upload/replace/remove PDFs (novels, story books …) |
| `elibrary.reports` | E-library report (who opened what) |
| `elibrary.settings` | E-library settings (size, download) |
| `elibrary.child` | Parent on the app: class subjects of each child's class + all general subjects |
| `games.view`, `games.child` | See the Games item (Coming soon for now — §11.0) |
| `quiz.view`, `quiz.child` | See the Quiz item (Coming soon for now — §11.0) |

Shipped defaults (Q4 to confirm):

| Role | Gets |
|---|---|
| super_admin, admin, principal | all |
| vice_principal, coordinator, head_of_department | view, manage, general, reports |
| teacher, class_teacher | view, manage (class subjects of their own classes only — TeachingScope) |
| librarian | view, general, reports |
| other staff | view |
| parent | `elibrary.child` |
| student | `elibrary.view` (own class + general subjects) |

Plumbing — same steps as staff chat §3.2:
1. `Abilities.php`: abilities, defaults, plain-English line for each tick box; `elibrary.child` into the parent
   app list.
2. `Menu.php`: group **Smart class** → **E-library**, **Manage E-library**, **Subjects** with the abilities in the
   table above; report under Reports; settings under Settings.
3. Routes: `can:` on every web route and `/api/v1/elibrary/*`.
4. Migration `grant_elibrary_abilities` (main DB): roles on shipped defaults get them; edited roles get the
   default ticks via insertOrIgnore; signed-in phones get the new abilities on their tokens.
5. Same grants in the live update SQL.

Class limits: only teacher and class_teacher are class-limited (existing rule), and only for class subjects.
Every other staff role with `elibrary.view` sees all classes. Parent/student see their own (child's) class for
class subjects. **General subjects have no class, so nobody is class-limited there.** A new `ElibraryScope`
built on ParentScope / TeachingScope, not mixed into them.

---

## 9. Screens (ERP web)

### 9.1 Smart class → Subjects
Two tabs: **Class subjects** | **General subjects**.
- Class subjects table: name, classes, chapters count, PDFs count, active.
- General subjects table: name, PDFs count, active.
- **Add subject** drawer: name, **"Is this a class subject?"** Yes/No, short name, colour; if Yes → classes
  (tick list, at least one). If No, the classes box is not shown at all.
- Remove → soft delete, blocked while chapters/PDFs are under it (message says how many).

### 9.2 E-library → Manage
Same two tabs.

**Class subjects tab** — Class → Subject → Chapter → Topic:
- Top: **Class** dropdown, then **Subject** dropdown (class subjects ticked for that class). Class change empties
  subject, chapter and topic.
- Left: chapter list for that class + subject (number + name, drag to reorder), **Add chapter** drawer.
- Right: the chosen chapter's topics, each with its PDFs. Buttons: **Add topic**, **Upload PDF** on each topic
  (drawer: title, who can read, cover, file).
- Several PDFs at once into one topic: each file becomes a row, title = file name (editable).

**General subjects tab** — Subject → PDFs (no class anywhere):
- Top: **Subject** dropdown (general subjects only). No class dropdown.
- PDF list / cover grid for that subject. **Upload PDF** drawer: title, author, language, who can read, cover,
  file. Several at once allowed.

### 9.3 E-library (read)
- Two tabs: **Class subjects** | **General subjects** (same words as Manage).
- Class subjects: Class dropdown (staff only — parent/student see their class already chosen) → subject cards →
  chapters → topics → PDF list.
- General subjects: subject cards (Novel, Story book …) → PDF cover grid. No class.
- Search box over titles on both tabs.
- Clicking a PDF opens a **full page viewer** (PDF.js, page-by-page, zoom, page number). Download/print buttons
  follow the setting.

### 9.4 Settings → E-library settings
Max PDF size (MB, with the server limit shown), allow download (yes/no).

### 9.5 Reports → E-library report
Date range, kind (class / general), class (class subjects only), subject. Rows: PDF, opens, different readers.
Click → who opened it.

---

## 10. API (`/api/v1/elibrary/*`) and mobile app

| Method | Path | Returns |
|---|---|---|
| GET | `/elibrary/classes` | Staff: classes they may see. Parent: one row per child (child name + class) |
| GET | `/elibrary/subjects?kind=class&class_id=` | Class subjects for that class, with chapter/PDF counts |
| GET | `/elibrary/subjects?kind=general` | General subjects, with PDF counts (no class) |
| GET | `/elibrary/subjects/{id}/chapters?class_id=` | Class subject: chapters with their topics and PDF counts |
| GET | `/elibrary/topics/{id}/documents` | Class subject: the topic's PDFs |
| GET | `/elibrary/subjects/{id}/documents?q=` | General subject: its PDFs (paged) |
| GET | `/elibrary/documents/{id}/file` | The PDF stream (auth by token; logs the open) |

Read-only on the app — no uploads from the phone in this phase (Q9).
Parents: `child_id` instead of `class_id`; the scope checks the child is theirs. General subject calls take no
class or child.

Flutter app (`school_mobile_app`): new **E-library** tile/tab shown when the token has `elibrary.view` or
`elibrary.child`, with two tabs:
- **Class subjects:** class/child picker → subjects → chapters → topics → PDF viewer (in-app, e.g. `pdfx`).
- **General subjects:** subjects → cover grid → PDF viewer. No picker.

PDF is cached for the session only (Q7).

### 10B. App gets everything from the API — labels too (decided 2026-11-14)

The app has **no fixed words and no fixed lists** for Smart class. Every label, tab name, heading, empty-screen
message, Coming soon message and all content come from the API, already translated by the server (`__()`, the
same `hi.json` keys as the web, by the user's language). Change a word on the server → the app shows it, no new
APK. The app keeps only icons and layout.

All responses use the normal `{ "data": … }` envelope; errors as today (`403 missing_ability`,
`403 module_disabled`, `404`). A parent sends `child_id` wherever staff send `class_id`; the server checks the
child is theirs.

**`GET /api/v1/smart-class/modules`** — what to show on the Smart class home / tile

```json
{ "data": {
  "title": "Smart class",
  "modules": [
    { "code": "elibrary", "label": "E-library", "status": "ready", "message": null },
    { "code": "games", "label": "Games", "status": "coming_soon", "badge": "Coming soon",
      "message": "Games are coming soon. Your school will tell you when the first game is added." },
    { "code": "quiz", "label": "Quiz", "status": "coming_soon", "badge": "Coming soon", "message": "…" }
  ] } }
```
A sub-module the person may not use (licence off / no tick) is **not in the list**. Empty list → no Smart class
tile at all.

**`GET /api/v1/elibrary/home`** — labels + tabs + picker for the E-library screen

```json
{ "data": {
  "labels": {
    "title": "E-library", "search": "Search", "subjects": "Subjects", "chapters": "Chapters",
    "topics": "Topics", "whole_chapter": "Whole chapter", "open": "Open", "pages": "pages",
    "author": "Author", "language": "Language", "loading": "Opening the PDF…",
    "empty_subjects": "No subjects yet.", "empty_documents": "No PDFs here yet.",
    "error_open": "This PDF could not be opened. Please try again."
  },
  "tabs": [ { "code": "class", "label": "Class subjects" }, { "code": "general", "label": "General subjects" } ],
  "picker": { "kind": "child", "label": "Child",
              "options": [ { "id": 412, "label": "Riya Das · Class V" }, { "id": 415, "label": "Arjun Das · Class VI" } ],
              "selected_id": 412 },
  "can_download": false
} }
```
- `picker.kind`: `class` (staff — classes they may see), `child` (parent — one per child), `none` (student —
  own class already chosen). A tab with nothing in it is left out of `tabs`.

**Lists**

| Call | `data` |
|---|---|
| `GET /elibrary/subjects?kind=class&class_id=` (parent: `child_id`) | `[ { id, name, short_name, colour, chapters_count, documents_count } ]` |
| `GET /elibrary/subjects?kind=general` | `[ { id, name, short_name, colour, documents_count } ]` |
| `GET /elibrary/subjects/{id}/chapters?class_id=` | `[ { id, number, name, label: "Ch 3 · Fractions", whole_chapter_count, topics: [ { id, name, documents_count } ] } ]` |
| `GET /elibrary/chapters/{id}/documents` | Whole-chapter PDFs (no topic) |
| `GET /elibrary/topics/{id}/documents` | The topic's PDFs |
| `GET /elibrary/subjects/{id}/documents?q=&page=` | General subject PDFs, paged (`meta` as other lists) |

**Document object** (all PDF lists):

```json
{ "id": 77, "title": "Adding fractions", "author": null, "language": null,
  "cover_url": "https://<host>/api/v1/elibrary/documents/77/cover",
  "page_count": 12, "size_label": "2.4 MB", "added_label": "Added on 14 Nov 2026",
  "file_url": "https://<host>/api/v1/elibrary/documents/77/file", "can_download": false }
```

- `GET /elibrary/documents/{id}/file` → `application/pdf` (Bearer token; logs the open with `via=app`).
- `GET /elibrary/documents/{id}/cover` → the image, or `404` when there is none (show a PDF icon).
- Every word the app shows next to the data (`label`, `size_label`, `added_label`) is made by the server.

**Notification** kind `elibrary.added` — `title`/`body` from the server; `data`: `shelf` (`class`/`general` —
named `shelf` because `kind` is already the notification kind on every bell entry), `subject_id`, `class_id`
(null for general), `chapter_id`, `topic_id` (null = whole chapter or general), `count`. Push:
`type: "elibrary.added"`, `route: "/smart-class/elibrary"`, `id` = subject id, `extra` = { `kind`
(`class`/`general`), `subject_id`, `class_id`, `chapter_id`, `topic_id`, `count` }, null ids left out. The app opens the right
subject / chapter / topic from these ids.

---

## 10A. Notifications — new PDF, new game, new quiz (decided 2026-11-14)

Whenever new content is added in Smart class, the readers get told — **on the phone (push)** and **on the web
(bell)**.

### 10A.1 When a notification goes

| Event | Sub-module | Phase |
|---|---|---|
| New PDF uploaded | E-library | This phase |
| New game added | Games | Games plan (uses the same pattern) |
| New quiz added | Quiz | Quiz plan (uses the same pattern) |

Not sent for: editing a title, re-ordering, replacing a file, removing (Q13), or content saved as not active.
When it is switched to active later, the notification goes then (once only — a `notified_at` column on
`sc_documents`, and the same on the game/quiz tables later).

### 10A.2 Who gets it

Only people who **can open that item** — the same checks as reading it (licence + permission + class + the
"who can read" ticks):

| Content | Gets the notification |
|---|---|
| Class subject PDF (topic of class V) | Parents of class V children (`elibrary.child`, `for_parents` ticked), class V students (`elibrary.view`, `for_students`), and staff with `elibrary.view` whose scope covers class V (`for_staff`) — Q14 |
| General subject PDF (Novel …) | Everyone with E-library access, by the same "who can read" ticks — no class |
| Game / Quiz (later) | Same rule, by its own permission (`games.*` / `quiz.*`) |

- The person who uploaded it does not get it.
- A parent with two children in the same class gets **one** notification, not two.
- Module off on License Admin, or permission not ticked → nothing is sent to them.

### 10A.3 What it says

| Channel | Shown |
|---|---|
| **Mobile push** (parents, students, staff on the app) | Title: "New in E-library". Body: "Mathematics · Class V · Ch 3 Fractions: Adding fractions (PDF)". Tap → app opens that topic (general subject: that subject's shelf) |
| **Web bell** (staff / anyone on the ERP web) | Same text in the bell list and the bell popup; click → E-library read screen opened at that topic / subject |

Games and Quiz later use "New game" / "New quiz" in the same shape.

### 10A.4 Many files at once

Uploading several PDFs together into one topic (or one general subject) sends **one** notification:
"5 new PDFs in Mathematics · Class V · Ch 3 Fractions". Not five.

### 10A.5 How it is built (same as today's notices / homework)

- A Laravel notification class per event: `ElibraryPdfAdded` (later `SmartGameAdded`, `SmartQuizAdded`) in
  `app/Notifications/`, sending to the **database channel** (web bell) and the existing **push channel**
  (`app/Support/Push`), like `HomeworkSet` / `NoticePublished`.
- Recipients are found from the main DB (users, students, guardians, devices) by a `SmartClassAudience` helper
  that uses the same `ElibraryScope` as reading — so "who is told" and "who can open" can never differ.
- Live server has no queue: sent straight away after the upload is saved, like today's push. Recipients are
  sent in chunks so a big school does not time out the upload.
- Phone setting: a parent/staff who has turned notifications off on the app gets the bell entry only.
- API: the existing notifications list in the app shows these entries too; the tap data carries
  `type=elibrary.added`, `subject_id`, `chapter_id`, `topic_id` (or only `subject_id` for a general subject). Goes into
  `docs/api.md`.

---

## 11. Games and Quiz — what this phase leaves ready

### 11.0 Licence now, "Coming soon" in the ERP and app (decided 2026-11-14)

- **License Admin:** `smart_games` and `smart_quiz` are added **in this phase**, with `smart_class` and
  `smart_elibrary` (§4). We can tick them for a school today.
- **ERP web and mobile app:** Games and Quiz show as **"Coming soon"** until content is there.

| Licence (`smart_class` + own code) | Role permission (`games.view` / `quiz.view`) | Content uploaded? | ERP sidebar / app tile |
|---|---|---|---|
| off | anything | — | Not shown at all |
| on | not ticked | — | Not shown |
| on | ticked | **No** (sub-module not built yet, or built but nothing active uploaded) | Shown with a **"Coming soon"** badge. Opening it shows a simple page: "Games are coming soon. Your school will be told when the first game is added." No other buttons |
| on | ticked | **Yes** (at least one active game / quiz the person may open) | Normal item, normal page |

Rules:
- "Content uploaded" is checked for **that person**: a class V parent sees Coming soon until there is at least one
  game for class V (or a general subject game). One count query, cached for the request.
- Abilities `games.view` and `quiz.view` are added **now** (§8) so the school can already pick which roles see the
  Coming soon item. Same shipped defaults as `elibrary.view` / `elibrary.child` (parent: `games.child`,
  `quiz.child`). Upload/manage abilities come with the Games / Quiz plans.
- No notification is sent while it is Coming soon. The **first** game / quiz upload sends the normal "New game" /
  "New quiz" notification (§10A) — that is how readers learn it has started.
- API: `GET /api/v1/smart-class/modules` returns, for the signed-in person, each sub-module with
  `status: "ready" | "coming_soon"`. The app shows the tile with a "Coming soon" label and the same message on tap.
  Goes into `docs/api.md`. (A sub-module the person may not use is not in the list at all.)
- Words in `hi.json`: "Coming soon" and the two messages.

- `sc_subjects` with its two kinds is the one subject list for all three sub-modules.
- Class subjects: Games and Quiz rows hang on the same `topic_id` as the E-library PDFs, so one topic screen can
  later show **PDFs | Games | Quiz** side by side.
- General subjects: Games and Quiz rows hang on `subject_id` directly, with no class (Q12).
- Licence codes `smart_games`, `smart_quiz` and the ability prefixes `games.*`, `quiz.*` are reserved now, so
  the License Admin can sell them later without another package release.
- Until Games / Quiz have content, their items show as **Coming soon** (§11.0); after that, as normal pages.

---

## 12. Live / deployment

| Item | File |
|---|---|
| Create smart class DB tables | `docs/design/smart-class-create.sql` |
| Main DB: ability grants, settings row | `docs/design/smart-class-main-update.sql` |
| `.env` keys to add on live | go-live notes |
| `storage/app/private/smartclass/` must be writable | go-live notes |
| `new-school.bat` creates `<db>_smartclass` too | script |
| Update package `school-erp-update-<ver>-<date>` without storage/.env | deploy folder |

---

## 13. Tests

- Licence: `smart_class` off → all `elibrary.*`, `smartclass.*` gone (menu, route 403, API 403); `smart_elibrary`
  off alone → E-library gone, Subjects page stays.
- Permissions: each ability gates its page and its API; per-user block works; `elibrary.manage` without
  `elibrary.general` cannot upload to a general subject, and the other way round.
- Two kinds:
  - Class subject needs at least one class; general subject saves with none.
  - Chapter on a general subject refused; chapter for a class the subject is not ticked for refused.
  - Class subject PDF without a topic refused (Q11); general subject PDF with a chapter/topic refused.
  - Kind cannot change once chapters/PDFs exist.
- Scope: teacher manages class subjects of own classes only; parent sees only children's classes, 403 on another
  class's PDF; parent and student see all general subject PDFs; `for_parents` off → parent cannot open it.
- Upload: non-PDF refused (renamed .exe as .pdf too), over-size refused, same file twice → one copy on disk.
- File route: no login → redirect/401; removed PDF → 404; open is logged once per 30 min.
- Subject remove blocked while used; class change empties subject, chapter, topic.
- Separate DB: models use the `smartclass` connection; no cross-DB joins.
- Notifications: class V topic PDF → class V parents/students/staff get push + bell, class VI parents do not;
  general subject PDF → everyone with access; uploader not told; `for_parents` off → no parent told; module or
  permission off → nobody told; 5 files at once → one notification; inactive PDF → none until made active,
  then once.
- Coming soon: `smart_games` on + `games.view` + no games → sidebar item with "Coming soon" badge, page shows the
  message, API `status: coming_soon`; licence off or permission off → not shown, not in the API list.
- Dusk: upload a topic PDF and a general subject PDF, open both in the viewer.

---

## 14. Build order (once "go")

| # | Task | Files (for split agents) |
|---|---|---|
| 1 | Licence codes: package, ERP map, License Admin config + migration + tests | package, `LicenseModules.php`, `license_admin/*` |
| 2 | `smartclass` connection, migrations folder, tables, models | `config/database.php`, `database/migrations/smartclass/*`, `app/Models/SmartClass/*` |
| 3 | Abilities, menu, grant migration, ElibraryScope | `Abilities.php`, `Menu.php`, main migration, `app/Support/Access/ElibraryScope.php` |
| 4 | Subjects page (two kinds) | `app/Livewire/SmartClass/Subjects.php` + view |
| 5 | Manage — class subjects tab (chapters, topics, upload) + file service | `app/Livewire/SmartClass/Elibrary/ManageClass*`, `app/Services/SmartClass/ElibraryFiles.php` |
| 6 | Manage — general subjects tab | `app/Livewire/SmartClass/Elibrary/ManageGeneral*` |
| 7 | Read screen (both tabs) + PDF viewer + file controller | `.../Elibrary/Read*`, controller, PDF.js asset |
| 8 | Settings + report | settings + report Livewire |
| 8A | Notifications: `ElibraryPdfAdded`, `SmartClassAudience`, push + bell, tap-to-open | `app/Notifications/ElibraryPdfAdded.php`, `app/Support/SmartClass/SmartClassAudience.php` |
| 8B | Games / Quiz "Coming soon": abilities, sidebar badge, Coming soon page, `/smart-class/modules` API | `app/Livewire/SmartClass/ComingSoon.php`, `Menu.php` |
| 9 | API + `docs/api.md` (copy to mobile repo) | `app/Http/Controllers/Api/V1/Elibrary/*` |
| 10 | Flutter screens | `school_mobile_app` |
| 11 | Chatbot topic, `hi.json`, live SQL, go-live notes, new-school.bat | |

Tasks 4–8 can run as parallel agents (disjoint files) after 1–3 (task 6 uses the file service from task 5).

---

## 15. Questions for the owner

| # | Question | My suggestion |
|---|---|---|
| Q1 | Existing schools: should the new Smart class codes be **on** or **off** after the update? (Normal rule for a new code is "on until a newer licence file says off".) | **Off** — it is a paid add-on; License Admin ticks it per school |
| Q2 | ~~Are chapters class-wise?~~ | **Decided:** yes — class subject flow is Class → Subject → Chapter → Topic (§3.2) |
| Q3 | Smart class subjects separate from the Academics subjects (as you said), or copy the Academics list once as a start? | Separate list, with a one-time **"Copy from Academics subjects"** button (copies as class subjects with the same classes) |
| Q4 | Default role ticks as in §8 OK? Should teachers upload, or only admin/principal? | As §8 — teachers upload for class subjects of their own classes; general subjects by librarian/admin |
| Q5 | Who reads: staff, parents (app), students — per PDF ticks, or always everyone? | Per-PDF ticks, all on by default |
| Q6 | Max PDF size? | 20 MB (needs the live host's PHP limit checked) |
| Q7 | App: keep PDFs for offline reading, or online only? | Online only in this phase |
| Q8 | Keep an open log + E-library report? | Yes |
| Q9 | Upload from the mobile app too (teachers)? | Not now — web only |
| Q10 | ~~Other books to all classes?~~ | **Decided:** other books are general subjects — no class, everybody sees them (§3.2) |
| Q11 | Class subject: PDF only under a **topic**, or also a "whole chapter" PDF (no topic)? | Allow **"Whole chapter"** too — schools often have one PDF per chapter; it shows above the topics |
| Q12 | General subjects: will Games and Quiz also come straight under the subject (no class), like PDFs? | Yes — same flow as PDFs |
| Q13 | Notification when a PDF is **replaced** with a new file (e.g. corrected chapter)? | No — only for new content |
| Q14 | Class subject PDF: tell **all staff** who can read it, or only the teachers of that class + the uploader's seniors? | Parents + students of that class, and the teachers of that class only — admin/principal not told for every PDF (too many) |
| Q15 | Coming soon: show it only to schools whose licence has Games/Quiz ticked, or to every school with Smart class (as a teaser to buy)? | Only when ticked on License Admin (as in §11.0) |
