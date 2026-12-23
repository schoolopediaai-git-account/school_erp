# E-library → Flip book — plan

Status: **plan only — not started.** Build only when the owner says "go".
Builds on `smart-class-elibrary-plan.md` (tables §6.2, files §7, screens §9, API §10, notifications §10A).
Owner answers: 2026-11-20 (§13).

---

## 1. In one line

In the **mobile app** (phone/tablet) every E-library book reads as a **flip book** — pages turn like a real book.
There are two kinds of upload:

| | **PDF** (as today) | **Book zip** (new) |
|---|---|---|
| For | A PDF made on a computer, or any PDF the school has | A scanned book, made into a zip with Claude on claude.ai |
| Upload | Same Upload PDF drawer as today — **up to 10 PDFs at once**, each within the E-library settings size | New **Upload book zip** drawer — one zip at a time |
| Stored as | The PDF, nothing else | WebP page images + contents data |
| In the app | The app turns the PDF into flip pages **on the phone** when it is opened | Flip book from the stored pages, with a tappable Contents page |
| On the web | Today's PDF viewer, unchanged | **Not opened on the web** (Q8) |

The teacher does almost nothing by hand: the zip carries the contents, the ERP checks it and links it to chapters
and topics, the teacher looks and saves.

## 2. Decisions

- **PDF upload stays as it is today** (Q9). Two changes only: at most **10 PDFs per upload** (today 20,
  `ElibraryManager::MAX_PER_UPLOAD`), and each PDF still within the E-library settings' size (already enforced —
  a bigger one is refused with the size in the message).
- **No server-side conversion of PDFs.** The app draws the PDF's pages itself when the book is opened and shows
  them in the flip view. Nothing new is stored; the live FTP-only host does no heavy work.
- **Book zip pages are WebP**, at most **1600 px wide**, quality ~80 (made by Claude).
- **A zip is opened in the browser**, not on the server; pages go to the server in **batches of at most 10 per
  request**, with a progress bar. A broken upload **resumes**.
- The server **checks every page by its bytes** and every contents number again — nothing from a zip is trusted.
- **At most 500 pages** in a book (Q3), set in E-library settings.
- **A zip with anything not allowed — a PDF inside, any other file, a bad name — is refused as a whole**, and the
  reason is shown in the app's own **centred modal** (never a browser alert, never just a toast) (Q8).
- **Contents page:** Claude turns the book's contents page into JSON; the app shows its **own drawn Contents page**
  in that place, every line tappable (Q7).
- **Contents lines link to E-library chapters/topics now** (Q5, §5.3).
- Contents always store the **image number** (position in the book), plus the printed number for display.
- No "Convert to book" button (Q6), no "pick loose images" upload (Q4).

## 3. Tables (smart class DB) — new

Live gets these through `docs/design/smart-class-flipbook-update.sql` (update SQL only, never a DB replace).

### 3.1 `sc_documents` — new columns
| Column | Type | Note |
|---|---|---|
| `format` | varchar(10), default `pdf` | `pdf` or `book` — behaviour code set by the program, not a dropdown |
| `book_status` | varchar(15), null | `uploading` → `review` → `ready`; null for PDFs |

For a zip book `file_path`, `file_size`, `sha256`, `original_name` are empty (made nullable); `page_count` = pages.
A book is saved with `is_active = 0` until **Save** on the Check contents screen, so the "new item" notification
goes only for a complete book (existing `notified_at` rule).

**Where a book sits.** Like a PDF — on a topic or a whole chapter — and also on the **subject itself** ("Whole
book", chapter and topic empty), for class subjects and general subjects. A whole-subject book is the usual case
for a scanned textbook.

### 3.2 `sc_document_pages`
| Column | Type | Note |
|---|---|---|
| `id` | bigint | |
| `document_id` | FK `sc_documents` | |
| `page_no` | int | 1, 2, 3 … — unique with `document_id` |
| `path` | varchar(255) | private disk |
| `width`, `height` | int | the app keeps the space before the image loads |
| `bytes` | int | |
| `is_contents_page` | bool | the app shows its own drawn Contents page here instead of the image |

### 3.3 `sc_document_contents`
| Column | Type | Note |
|---|---|---|
| `id` | bigint | |
| `document_id` | FK `sc_documents` | |
| `title` | varchar(200) | |
| `printed_page` | varchar(10), null | the number printed in the book, shown on the drawn Contents page |
| `page_no` | int | image number it opens |
| `level` | tinyint | 1 = chapter, 2 = part under it |
| `sort_order` | int | |
| `chapter_id` | FK `sc_chapters`, null | linked E-library chapter (§5.3) |
| `topic_id` | FK `sc_topics`, null | linked E-library topic |
| `is_checked` | bool | ✅ proved / ⚠️ needs a look |

## 4. Files

- Book pages at `smartclass/elibrary/books/<document id>/<0001>.webp` on the **private disk**.
- Served one page at a time: `/api/v1/elibrary/documents/{id}/pages/{n}` (app) and
  `/smart-class/elibrary/manage/documents/{id}/pages/{n}` (Manage thumbnails only) — same login, permission,
  licence and class checks as the PDF route. `Cache-Control: private, max-age=86400`.
- One open logged **per book** (on the book manifest request, 30-minute rule), not per page.
- Remove = soft delete, as today.
- E-library settings: **biggest page** (default 1 MB) and **most pages in a book** (default 500).

## 5. Manage screen (web)

### 5.1 PDFs
Unchanged, except: **up to 10 PDFs at once** (the drawer says so; picking an 11th shows the reason), each within
the settings size.

### 5.2 Upload book zip
New drawer (`<x-drawer>`, fills to the sidebar), on the subject (Whole book), a chapter, or a topic:

1. **How to make the zip** box with **Copy prompt** (§7.1).
2. Title, author, language (filled from `book.json`, editable), who can read, cover (optional — `cover.webp` or
   page 1).
3. Pick the zip → the browser opens it (fflate) and checks it (§7). Anything wrong → **centred modal** with the
   reason, e.g. "This zip has a PDF inside (`pages/book.pdf`). Only WebP pages and book.json are allowed." Nothing
   is uploaded.
4. All good → pages sent in batches of 10 with a progress bar ("Page 40 / 150 uploaded"). **Cancel** stops; the
   half-made book keeps `uploading` with **Continue upload** on its row (pick the same zip again; only missing
   pages go).
5. **Check contents** (§5.4) → **Save** → book active → readers notified.

Row actions on a book: edit details, edit contents, **Add pages** (part 2 of a big book from another zip — its
contents are added with page numbers shifted), active on/off, remove. No "Open" on the web (Q8); a small page
preview inside Check contents is there only to check links.

### 5.3 Linking contents to chapters/topics (Q5)
- **Subject has no chapters yet** → **Make chapters from contents**: level-1 lines become chapters, level-2 lines
  their topics (class subjects: in the class the book is for). Linked at once ✅.
- **Subject has chapters** → each level-1 line matched to a chapter by number first ("Chapter 3", "3.") then by
  name; level-2 lines to that chapter's topics the same way. Number and name = ✅, name only = ⚠️, none = empty
  (dropdown of the subject's chapters/topics, or leave unlinked).
- A book under a chapter links only inside that chapter.
- In the app a linked chapter/topic shows **Open in book · page 18**, opening the flip book at that page.

### 5.4 Check contents step
Table: title · printed page · opens page (with thumbnail) · chapter/topic link · ✅/⚠️. Any cell editable, lines
can be added/removed/reordered, contents page(s) can be re-ticked. Every ⚠️ fixed or ticked before **Save**
(otherwise a centred modal says which lines are left).

## 6. Viewers

### 6.1 App — flip book for both kinds
- Flutter page-turn view: one page on a phone, two-page spread on a tablet in landscape; pinch zoom; page number.
- **Book zip:** pages load only when near (current ±3), cached for the session. Where `is_contents_page`, the app
  shows its own Contents page (title, lines with printed numbers, level-2 indented, big tap areas); tap → that
  page. **Contents** button in the top bar jumps there from anywhere.
- **PDF:** the PDF is fetched as today (session cache), the app renders each page to an image as it comes near and
  shows it in the same flip view. No Contents button for PDFs — a PDF is reached through its subject / chapter /
  topic exactly as today (Q10). Download as today, by the setting.

### 6.2 Web
- PDFs: today's viewer, unchanged.
- Book zips: listed on the read screen with an "App only" badge and no Open button (Q8).

## 7. The book zip format (version 1)

```
book.zip
├── book.json
├── cover.webp            (optional)
└── pages/
    ├── 0001.webp
    ├── 0002.webp
    └── …
```

```json
{
  "format": "school-erp-book",
  "version": 1,
  "title": "Maths — Class 5",
  "author": "",
  "language": "English",
  "contents_pages": [3, 4],
  "contents": [
    { "title": "Chapter 1 — Numbers", "printed_page": "1", "page": 7, "level": 1 },
    { "title": "1.1 Place value", "printed_page": "2", "page": 8, "level": 2 }
  ]
}
```

Refused as a whole (centred modal, plain reason, the offending file named):
- any file other than `book.json`, `cover.webp`, `pages/NNNN.webp` — **a PDF inside included**;
- a path with `..` or a folder other than `pages/`;
- a page that is not really WebP (checked by bytes), or bigger than the settings' page size;
- a gap or duplicate in page numbers, or more than 500 pages;
- `book.json` missing, not valid JSON, `format`/`version` wrong, or a contents `page` past the last page.

### 7.1 The Claude prompt
Kept in `resources/elibrary/book-zip-prompt.md`, shown with **Copy prompt**. It tells Claude to: make each page WebP
≤1600 px wide at quality 80, named `0001.webp` …; find the contents page(s) → `contents_pages`; read every
contents line into `book.json` with the printed number **and** the image number (found by reading the numbers
printed on the pages); put nothing else in the zip. Help text: turn on "Code execution and file creation" on
claude.ai; a big book may need parts → **Add pages** for part 2.

## 8. API (`docs/api.md`, copy to `school_mobile_app`)

- Document resource: `format` (`pdf` | `book`); `file_url` for a PDF; `book_url` for a book.
- `GET /elibrary/documents/{id}/book` → `{ title, page_count, pages: [{ n, url, width, height, is_contents_page }],
  contents: [{ title, printed_page, page, level }] }` (logs the open).
- `GET /elibrary/documents/{id}/pages/{n}` → the WebP.
- Chapter/topic lists: `book_links: [{ document_id, title, page }]`.
- Read-only on the app, as today.

## 9. Other places

- Chatbot `Data/Topics/SmartClass.php`: "How do I upload a book zip?", "How do I make the book zip?".
- E-library report: books counted like PDFs.
- Notification: "New book in …" for a zip book (same rules as PDFs).
- Live: `smart-class-flipbook-update.sql`, update package `school-erp-update-<ver>-<date>`; go-live note:
  `storage/app/private/smartclass/elibrary/books/` writable.

## 10. Tests

- PDF upload: 11 PDFs refused, 10 accepted; a PDF over the settings size refused (existing tests updated).
- Pages endpoint: 11 pages in one request refused; non-image renamed `.webp` refused; over-size page refused;
  duplicate/out-of-order numbers refused; resume sends only missing pages; page 501 refused.
- Zip rules (the server's own check on what arrives): PDF/other file names refused; contents page past the last
  page refused; wrong `version` refused; `contents_pages` saved.
- Book inactive and un-notified until Save; Save with an unfixed ⚠️ refused.
- Linking: Make chapters from contents creates chapters/topics in the right class; number+name ✅, name only ⚠️;
  a chapter-level book cannot link outside its chapter.
- Page route: no login, other class, `for_parents` off, removed book → same as the PDF route; one open per book per
  30 min.
- Add pages: part 2 contents shifted by part 1's page count.
- API: `format`, book manifest, page stream, `book_links`; `docs/api.md` copied to the mobile repo.
- Dusk: upload a small good zip → contents ✅ → Make chapters from contents → saved; upload a zip with a PDF inside
  → centred modal with the reason.

## 11. Tasks

| # | Task | Files (for split agents) | Depends |
|---|---|---|---|
| F1 | Tables + models + "Whole book" place + update SQL | `database/migrations/smartclass/*`, `app/Models/SmartClass/DocumentPage.php`, `DocumentContent.php`, `docs/design/smart-class-flipbook-update.sql` | — |
| F2 | PDF upload max 10 at once | `ElibraryManager.php`, upload drawer text, existing tests | — |
| F3 | `ElibraryBooks` service + batch endpoint: page check/store, resume, contents save, Save/activate, Add pages | `app/Services/SmartClass/ElibraryBooks.php`, controller | F1 |
| F4 | Browser zip reader: open, check, centred-modal reasons, batches of 10, progress, resume | `resources/js/elibrary-book-upload.js` | F3 |
| F5 | Chapter/topic linking: match + Make chapters from contents | `app/Services/SmartClass/ElibraryBookLinks.php` | F1 |
| F6 | Manage: Upload book zip drawer, Check contents, book row actions, App only badge on read screen | `app/Livewire/SmartClass/Elibrary/ManageBook*.php` + views | F3–F5 |
| F7 | Page route (thumbnails), settings boxes | `ElibraryDocumentController`, E-library settings | F1 |
| F8 | Claude prompt file + Copy prompt + help text | `resources/elibrary/book-zip-prompt.md` | — |
| F9 | API + `docs/api.md` (copy to mobile repo) | `app/Http/Controllers/Api/V1/Elibrary/*`, resources | F1, F5 |
| F10 | Flutter flip viewer (PDF + book), drawn Contents page, "Open in book" | `school_mobile_app` | F9 |
| F11 | Chatbot, notification text, tests, Dusk, live SQL, go-live notes | | all |

F2/F5/F7/F8 can run as parallel agents after F1; F4 after F3.

## 12. What changed from the first draft

- Removed: "PDF → book" in the browser (PDF stays as today; the app does the flip), web flip viewer,
  loose-images upload, Convert-to-book button.
- Added: max 10 PDFs per upload, zip refusal in a centred modal, chapter/topic linking now, app-drawn Contents
  page, "App only" for zip books on the web.

## 13. Owner answers (2026-11-20)

| # | Question | Answer |
|---|---|---|
| Q1 | Keep the original PDF? | Yes — PDFs are stored as today |
| Q2 | Where is the flip view? | **App only** (phone/tablet) |
| Q3 | Most pages? | **500** |
| Q4 | Loose images? | **No** — scanned books come as a zip only |
| Q5 | Link contents to chapters/topics? | **Yes, now** |
| Q6 | Convert existing PDFs? | No button |
| Q7 | Contents page? | Claude turns it into JSON; the app draws it as a page with tappable lines |
| Q8 | Zip book on the web? | **Not opened on the web.** A zip with a PDF (or anything not allowed) is refused, reason in a centred modal |
| Q9 | PDF upload? | **As today**; size within the ERP setting; **max 10 at once**; the app shows it as a flip book |
| Q10 | PDF in the app: Contents / linking? | **Same as before** — a PDF stays linked by where it sits (class subject → chapter → topic, general subject → its place); no new contents or linking for PDFs |

---

## 14. Build contract (2026-11-20, "go") — shared by every agent

Built already (F1): migrations `database/migrations/smartclass/2026_11_20_5000*`, main `2026_11_20_600000_add_book_limits_to_elibrary_settings`;
models `Document` (`FORMAT_PDF|FORMAT_BOOK`, `BOOK_UPLOADING|BOOK_REVIEW|BOOK_READY`, `pages()`, `contents()`, `isBook()`,
`isReadyBook()`, `isWholeBook()`; `scopeActive` hides books that are not ready), `DocumentPage` (path NULL = not received;
`isReceived()`), `DocumentContent` (`CHAPTER=1`, `PART=2`); `ElibrarySetting` `max_book_page_kb`, `max_book_pages`;
`ElibrarySettings::maxBookPageBytes()`, `maxBookPages()`; live SQL `smart-class-flipbook-update.sql` (smart class DB) and
`smart-class-flipbook-main-update.sql` (main DB).

### 14.1 `App\Services\SmartClass\ElibraryBooks` (agent A)
| Method | Does |
|---|---|
| `const MAX_PAGES_PER_REQUEST = 10` | |
| `checkBookJson(array $book, int $pageCount): array` | Validates book.json (§7) and the page count (1..`maxBookPages()`); returns `{title, author, language, contents_pages: list<int>, contents: list<{title, printed_page, page, level}>}`. `DomainRefusal` with a plain reason otherwise. |
| `start(User $by, array $target, array $meta, array $book, int $pageCount, ?UploadedFile $cover): Document` | `$target` = `{subject_id, chapter_id?, topic_id?}` as `ElibraryManager::upload()`, plus **Whole book** (class subject, no chapter). `$meta` = `{title, author?, language?, for_staff, for_parents, for_students}`. Makes the `format=book`, `book_status=uploading` row, **all page rows** (path NULL, `is_contents_page` from `contents_pages`) and the contents lines. |
| `addPages(User $by, Document $book, array $pages): array` | `$pages` = `[page_no => UploadedFile]`, at most 10. Each checked by bytes (RIFF…WEBP), ≤ `maxBookPageBytes()`, page row exists and is still empty. Stored at `smartclass/elibrary/books/<id>/<0001>.webp` (private disk), width/height read. When none is missing → `book_status=review` and `ElibraryBookLinks::suggest()`. Returns `{received: list<int>, missing: list<int>, status}`. |
| `missingPages(Document $book): list<int>` | |
| `saveContents(User $by, Document $book, array $lines, array $contentsPages): void` | Replaces the lines (`{title, printed_page, page, level, chapter_id, topic_id, is_checked}`) and the contents-page ticks; every page must exist; a link must be inside the book's subject (and chapter, for a chapter-level book). |
| `finish(User $by, Document $book): Document` | Needs no missing page and every line `is_checked` → `book_status=ready`; readers told (existing notifier, "New book in …") once. |
| `addPart(User $by, Document $book, array $bookJson, int $pageCount): array` | Part 2: new empty page rows after the last page, its lines added with page numbers shifted, `is_checked=false`. A ready book stays readable meanwhile (only received pages and checked lines are served). Returns `{first_page, missing}`. |

`ElibraryManager::MAX_PER_UPLOAD` becomes **10**. A book's PDF actions (replace file, web viewer, file route) refuse/404.

Built additions (agent A, 2026-11-20 — additive, nothing above changed):
- `ElibraryBooks::decodeBookJson(string $text): array` — book.json text → array, `DomainRefusal` when not JSON (the web routes use it).
- `ElibraryFiles::bookPagePath(int $documentId, int $pageNo): string`, `pagePath(DocumentPage $page): ?string` (absolute path of a
  received page, null when not received / gone — use it to stream pages), `ElibraryFiles::isWebp(string $path): bool`.
- `ElibraryManager::checkTarget(..., bool $wholeSubject = false)`; `checkReaders()` is public.
- A page is refused above `min(maxBookPageBytes(), serverUploadLimitBytes())`; a pages POST with no files (PHP dropped an over-limit
  body) is 422 "This batch was too big for the server, so no pages arrived. …".
- `ElibraryPdfAdded` takes a 5th argument `bool $book`; its data carries `format` (`pdf` | `book`).
- `DocumentFactory`: `book(?status)`, `wholeBook(Subject)`, `withPages(int $count, bool $received = true)`.

### 14.2 `App\Services\SmartClass\ElibraryBookLinks` (agent A)
- `suggest(Document $book): void` — fills `chapter_id`/`topic_id` on lines with none: level 1 → chapter by number then name,
  level 2 → topic of the line's chapter. Number + name → `is_checked=true`; name only → link kept, `is_checked=false`;
  no match → no link. A line whose page exists and whose subject has no chapters at all → `is_checked=true`.
- `canMakeChapters(Document $book): bool` — book on the subject itself (Whole book / general subject level) and the subject has no chapters.
- `makeChapters(User $by, Document $book): int` — level-1 lines → chapters, level-2 → topics (through `ElibraryManager`), linked, `is_checked=true`; returns chapters made.

### 14.3 Web routes (agent A owns `routes/web.php` changes) — JSON, CSRF, `EnsureAnyAbility:elibrary.manage,elibrary.general`
| Method | Path | Body → reply |
|---|---|---|
| POST | `/smart-class/elibrary/manage/books` (`smartclass.elibrary.manage.books.start`) | multipart: `subject_id, chapter_id, topic_id, title, author, language, for_staff, for_parents, for_students, page_count, book` (book.json text), `cover?` → `201 {document_id, page_count, missing}` |
| POST | `/smart-class/elibrary/manage/books/{document}/pages` (`…books.pages`) | multipart `pages[<page_no>]` ≤ 10 → `{received, missing, status}` |
| GET | `/smart-class/elibrary/manage/books/{document}/status` (`…books.status`) | `{status, page_count, missing}` |
| POST | `/smart-class/elibrary/manage/books/{document}/parts` (`…books.parts`) | multipart `page_count, book` → `{first_page, missing}` |
| GET | `/smart-class/elibrary/manage/books/{document}/pages/{n}` (`…books.page`) | the WebP (Manage thumbnails), `Cache-Control: private, max-age=86400` |

Errors: `422 {message, errors: {field: [..]}}` — `message` is the plain reason the centred modal shows.

### 14.4 API (agent B) — see §8; manifest shape:
```json
{ "data": { "id": 12, "title": "…", "page_count": 180,
  "pages": [ { "n": 1, "url": "…/api/v1/elibrary/documents/12/pages/1", "width": 1600, "height": 2263, "is_contents_page": false } ],
  "contents": [ { "title": "Chapter 1 — Numbers", "printed_page": "1", "page": 7, "level": 1 } ] } }
```
Document resource: `format`, `book_url` (null for a PDF), `file_url` null for a book, `can_download` false for a book.
Chapter and topic resources: `book_links: [{ "document_id": 12, "title": "…", "page": 18 }]` (ready, active, readable books only).
