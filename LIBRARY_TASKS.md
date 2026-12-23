# Library — Tasks

**Plan:** [LIBRARY_PLAN.md](LIBRARY_PLAN.md)
**Shuru:** 2026-10-08
**Ye TASKS.md ke M18 ko replace karta hai.**

Status: ☐ baaki · ◐ chal raha · ☑ ho gaya

---

## Pehle se tay ki gayi baatein (plan ke section 16 ke sawaal)

Aapne jawab nahi diya tha, isliye ye default rakhe hain. Sab **Library setup** mein setting hain, baad mein badal sakte hain:

| # | Sawaal | Default |
|---|---|---|
| 1 | Membership | Library ki class ke saare students **apne aap member** (switch on) |
| 2 | Late alert | Due date nikalte hi peela "due nikal gaya", **30 din par laal alert** + librarian ko notification |
| 3 | Late book par naya issue | **Sirf warning**, rokna nahi (setting se rok bhi sakte hain) |
| 4 | Fine | Banega, par **default band** (setting se on) |
| 5 | Member ID | **Alag ID nahi** — admission number / employee code hi member ID, ID card barcode hi library card |
| 6 | Staff | Haan, teachers / staff bhi member ban sakte hain |
| 7 | E-library (PDF) | **Is version mein nahi** — baad mein |
| 8 | Book number | Apne aap `P-0001` jaisa (library ka prefix), purana number bhi daal sakte hain |

---

## Tasks

### Wave 1 — Neev (ek agent)

| ID | | Task |
|---|---|---|
| L-01 | ☑ | Tables + models (libraries, classes, librarians, books, copies, members, issues, events) |
| L-02 | ☑ | Category / Language lookups (Settings → Lists se school badal sake) |
| L-03 | ☑ | `LibraryScope` — librarian ko sirf apni library; admin ko sab; library switcher |
| L-04 | ☑ | Permissions (abilities), sidebar menu, routes, licence module `library` |
| L-05 | ☑ | Services: setup, books + copies + book number, membership, issue / return / renew / cancel |
| L-06 | ☑ | **Library setup** screen — naam, class range, librarian, rules |
| L-07 | ☑ | Baaki screens ke khaali page (wave 2 unhe bharegi) |
| L-08 | ☑ | Tests for sab services + scope |

### Wave 2 — Screens (4 agent ek saath)

| ID | | Task |
|---|---|---|
| L-09 | ☑ | **Books** screen — list, search, add / edit drawer, copies, status |
| L-10 | ☑ | **Excel import** — sample file, preview, galti wali lines, background import — preview, then save on the `imports` queue |
| L-11 | ☑ | Barcode / QR sticker print (A4) — Code 128 barcode only, no QR (no package needed) |
| L-12 | ☑ | **Members** screen — class + section se ek saath member, block / unblock |
| L-13 | ☑ | **Counter** screen — issue, return, renew, lost / damaged, galti hatao (fine preview: hook only, L-20) |
| L-14 | ☑ | **Late books** screen — list, parent ko reminder, Excel / print (class teacher read-only view not built — the route needs `can:library.overdue`; see report) |
| L-15 | ☑ | Raat ka late check + librarian ko notification (din mein ek) |
| L-16 | ☑ | **Dashboard** — librarian ke boxes, chart, aaj due, top books / class; admin ka chhota box |
| L-17 | ☑ | **Reports** — books list, register, student / book history, lost / damaged |
| L-18 | ☑ | Parent app API (`my-issues`) + `docs/api.md` + mobile repo copy |
| L-19 | ☑ | Demo data — 2 library, 2 librarian, books, issues, kuch late |

### Wave 3 — Fine, stock check, finishing

| ID | | Task |
|---|---|---|
| L-20 | ☑ | Fine — late per din + max, lost / damaged price, **fees mein judega**, maaf karna (student: one-off fee line on the system head "Library fine", `fee_demands.fee_assignment_id` now nullable; staff: cash at library; waive = fee ledger waiver + `fine_waived` event) |
| L-21 | ☑ | Fine report (Reports → Fines: each fine / by student, Excel, print; fee head rename here for Library setup) |
| L-22 | ☑ | Stock check (saal ke ant mein scan karke) — Reports → Stock check tab, `library_stock_checks` + scans, mark not-found lost |
| L-23 | ☑ | Help page `docs/help/library.md` + chatbot ke liye (picked up by the chatbot through `config/chatbot.php` `help_docs => ['*']` — no registration needed; 18 articles parse) |
| L-24 | ☑ | Full test suite + mobile / tablet check + TASKS.md update (2026-10-08: 2,875 passed, 2 skipped; 4 failed = 2 timing budgets that pass alone (ran while Inventory tests loaded the DB) + 2 FeeSeederTest re-run failures from the 2026-10-05 paid-plan lock, fixed in FeeSeeder::plan(). Every library screen checked by Dusk at 360/768/1280.) |

**Wave 3 part 2 follow-ups (2026-10-08, with L-23):**
1. **ID card barcode = library card.** The Code 128 generator moved from `LibraryStickerService` to `App\Support\Barcode\Code128` (stickers and ID cards share it; digits-only text uses set C, half the width). ID cards have a new design element `barcode` (label "Barcode (library card)") in the same details list — ticked / moved up-down like a detail, takes 2 lines of room. Student card = admission no., staff card = employee code, number printed under the bars. **On for a new design** (defaults now: student `class, roll, admission_no, blood_group, phone, barcode` — DOB and father dropped from the default to make room; staff adds `barcode` at the end). **Existing saved designs keep their fields, so the barcode is off there** until the school ticks it. Verified by rendering the PDF and decoding the bars from a 200/300 dpi raster.
2. **Class teacher read-only Late books (§12):** new page ability `library.class-late` (defaults: `teacher`, `class_teacher`; migration `2026_10_08_540000` grants it to those roles if the school already edited them), route `library.class-late` → `/library/overdue/my-class` (same `OverdueBooks` component, `readOnly`). `library.overdue` keeps `can:library.overdue` (PermissionsTest needs each menu entry's own `can:`). Sidebar entry "Late books of my class", hidden from whoever holds `library.overdue` (new Menu key `unless`). Only the sections the person is **class teacher** of (`TeachingScope::classTeacherSections()` — subject teaching and `students.all` do not count), libraries from `LibraryScope::forClasses()`, no reminders / ticks, Excel + print allowed, phone hidden without `students.view:contact`.
3. `routes/web.php` imports `LibraryStickerController`; `pint --test routes/web.php` passes.
4. **Book numbers:** `library_copies.number_prefix` + `number_seq` (filled on save by `LibraryCopy`, back-filled by migration `2026_10_08_540100`, index `school_id, number_prefix, number_seq`); `highestNumber()` is one indexed `MAX()` under the existing library row lock. 1000-row import (2000 copies): preview 0.6 s, save 72.8 s — now linear (~3 ms per SQL statement on the dev MariaDB, each row its own transaction); was quadratic.
5. `docs/api.md` documents notification `kind: library.reminder` (Notifications + Library sections); copied to the mobile repo (identical).

**Kul: 24 tasks — sab ho gaye (2026-10-08).**

Baad mein joda: Counter ke dono box (Lend + Take back) mein type karte hi suggestions ka dropdown.

---

## Shared contract (developers ke liye — sab agents yahi naam use karenge)

### Tables (sab par `school_id`, soft delete jahan record user hata sakta hai)

- **libraries** — `name`, `code` (book number prefix, jaise `P`), `loan_days` (15), `max_books_student` (2), `max_books_staff` (5), `due_alert_days` (30), `auto_membership` (true), `staff_allowed` (true), `block_when_overdue` (false), `max_renewals` (2), `fine_enabled` (false), `fine_per_day`, `fine_max`, `is_active`, `sort_order`
- **library_classes** — `library_id`, `school_class_id`; unique (`school_id`, `school_class_id`) → ek class ek hi library
- **library_staff** — `library_id`, `staff_id` (librarian)
- **library_books** — `library_id`, `title`, `author`, `publisher`, `edition`, `published_year`, `isbn`, `category_id` → lookups (`library_category`), `language_id` → lookups (`library_language`), `rack`, `price`, `notes`; FULLTEXT(`title`, `author`)
- **library_copies** — `library_id`, `library_book_id`, `accession_no` (unique per school), `status` (`available` / `issued` / `lost` / `damaged` / `withdrawn`), `acquired_on`
- **library_members** — `library_id`, `member_type` (`student` / `staff`), `student_id` / `staff_id`, `status` (`active` / `blocked`), `block_reason`, `joined_on`. Auto-membership wale students ke liye row pehli issue par banegi; row na ho to bhi member maane jaate hain
- **library_issues** — `library_id`, `academic_session_id`, `library_copy_id`, `library_member_id`, `issued_at`, `due_on`, `returned_at`, `renew_count`, `issued_by`, `returned_by`, `return_condition` (`ok` / `damaged` / `lost`), `override_reason`, `cancelled_at`, `cancelled_by`, `cancel_reason`
- **library_issue_events** — `library_issue_id`, `action` (`issued` / `renewed` / `returned` / `lost` / `damaged` / `cancelled` / `fine_waived`), `user_id`, `note`, `created_at`

### Services (`App\Services\Library\`)

- `LibrarySetupService` — `save(?Library, array $data, array $classIds, array $staffIds): Library` (class doosri library mein ho to validation error)
- `LibraryBookService` — `save(?LibraryBook, array $data): LibraryBook`, `addCopies(LibraryBook, int $count, array $accessionNos = []): Collection`, `nextAccessionNo(Library): string`, `setCopyStatus(LibraryCopy, string)`
- `LibraryMembershipService` — `libraryFor(Student): ?Library`, `isMember(Library, Student|Staff): bool`, `memberFor(Library, Student|Staff): LibraryMember` (zaroorat ho to row banaye), `enrol(Library, iterable $students)`, `block(LibraryMember, string $reason)`, `unblock(LibraryMember)`, `findBorrower(Library, string $term)` (naam / admission no / employee code)
- `LibraryCirculationService` — `check(LibraryMember, LibraryCopy): array{blocks: list<string>, warnings: list<string>}`, `issue(LibraryMember, array $copies, ?Carbon $dueOn, ?string $overrideReason): Collection`, `return(LibraryCopy, string $condition = 'ok'): LibraryIssue`, `renew(LibraryIssue): LibraryIssue`, `cancel(LibraryIssue, string $reason)`, `openIssueFor(LibraryCopy): ?LibraryIssue`
- `LibraryOverdueService` (wave 2) — `overdue(Library, int $minDays = 1)`, `dueToday(Library)`, `notifyLibrarians()`
- `LibraryDashboardService` (wave 2) — `figures(?Library): array`
- `LibraryBookImportService` (wave 2), `LibraryFineService` (wave 3)

### Access

- `App\Support\Access\LibraryScope` — `libraries()` (login ki libraries; `library.setup` wale ko sab), `current()` (switcher se chuni hui, session mein), `allows(Library)`
- Abilities: `library.counter`, `library.books`, `library.members`, `library.overdue`, `library.reports`, `library.setup`, dashboard section `dashboard.library`
- Licence module: `'library' => ['library.*']`

### Routes / Livewire

| Route | Livewire |
|---|---|
| `library.counter` → `/library/counter` | `App\Livewire\Library\Counter` |
| `library.books` → `/library/books` | `App\Livewire\Library\Books` |
| `library.import` → `/library/books/import` | `App\Livewire\Library\BookImports` |
| `library.members` → `/library/members` | `App\Livewire\Library\Members` |
| `library.overdue` → `/library/overdue` | `App\Livewire\Library\OverdueBooks` |
| `library.reports` → `/library/reports` | `App\Livewire\Library\Reports` |
| `library.setup` → `/library/setup` | `App\Livewire\Library\LibrarySetup` |

### Wave 1 as built (2026-10-08) — read this before wave 2

**Models** are in `App\Models\Library\`: `Library`, `LibraryClass`, `LibraryStaff`, `LibraryBook`, `LibraryCopy`, `LibraryMember`, `LibraryIssue`, `LibraryIssueEvent`. Status / action / condition values are constants on the models (`LibraryCopy::STATUS_*`, `LibraryMember::TYPE_*` / `STATUS_*`, `LibraryIssue::CONDITION_*`, `LibraryIssueEvent::ACTION_*`). Scopes: `LibraryIssue::open()`, `overdue(?Carbon)`, `LibraryCopy::available()`, `LibraryMember::active()`, `LibraryBook::search($term)`, `Library::ordered()`. Helpers: `LibraryIssue::daysLate()`, `LibraryMember::name()` / `memberId()` / `openIssues()`, `LibraryCopy::statusLabel($status)`, `Library::RULE_DEFAULTS`.

**Columns added beyond the contract** (nothing renamed): `libraries.alive`, `created_by`, `updated_by`; `library_books.created_by`, `updated_by`; `library_members.blocked_at`, `blocked_by`; `library_issues.open_copy_id` (stored generated column, unique — the database refuses one copy being out twice). `library_copies.accession_no` and `libraries.code` / `name` are unique with `alive` (a removed row frees them). `library_issue_events` is append-only (update / delete throw `LedgerIsAppendOnly`). `LibraryCopy` does not write the activity log (events table is the history); `Library` and `LibraryBook` do.

**Service additions / precise behaviour**
- `LibrarySetupService::rules(?Library)`, `messages()`, `attributes()`, `remove(Library)` (refused while it has books or books out), `classOwners(): array<classId, Library>`, `unassignedClasses()`. Refusals are `DomainRefusal` (field `classIds` for the class clash); bad field values are a `ValidationException` with unprefixed keys.
- `LibraryBookService::rules()`, `addCopies(LibraryBook, int $count, array $accessionNos = [], ?string $acquiredOn = null)` (given numbers first, then auto; max 500), `nextAccessionNo()` is a preview only, `setCopyStatus()` refuses `issued` and refuses any change while the copy is out, plus `removeCopy(LibraryCopy)`, `removeBook(LibraryBook)` (both soft, refused while out) and `findCopy(string $accessionNo): ?LibraryCopy` (any library of the school — the counter scans and `check()` says "belongs to Senior Library"). Auto numbers: one past the highest number of that prefix ever given (removed copies included), computed under a row lock on the library.
- `LibraryMembershipService`: **staff** — with `staff_allowed` on, every ACTIVE staff member is a member of that library automatically (no row needed), same as `auto_membership` for students. `memberFor()` makes the row (and so makes a non-auto student a member — the counter's "make member now?"); refused for a student whose class is in another library and for staff where `staff_allowed` is off. `enrol()` returns the number made. `findBorrower()` returns `Collection<App\Services\Library\LibraryBorrower>` — `person` (Student|Staff), `isMember`, `member` (?LibraryMember), `note` (why not a member), `name()`, `memberId()`, `detail()` ("V / A" or post), `type()`, `isBlocked()`.
- `LibraryCirculationService::check(LibraryMember, LibraryCopy, int $alsoIssuing = 0)` returns `{blocks, warnings, over_limit}`; `issue()` refuses with `DomainRefusal` field `copies` (blocks) or `override_reason` (over the limit with no reason); `return()` writes event `returned` / `damaged` / `lost` (note "3 days late"); `renew()` sets due = today + loan_days; `cancel()` — within 24 h anybody with the counter, after that only `library.setup`. Services do **not** check LibraryScope — the screen / API must (`LibraryScope::authorize($library)` or `onLibraries($query)`).

**LibraryScope** (singleton): `libraries(?User)` (active only; `library.setup` sees all), `ids()`, `allows()`, `authorize()` (403), `current()` (session key `library.current`, falls back to the first; null only with none), `choose(Library)`, `hasSeveral()`, `seesAll()`, `onLibraries(Builder, ?User, $column = 'library_id')`, `forget()`. No "all libraries" choice in `current()` — a dashboard wanting both libraries iterates `libraries()`.

**Switcher:** `<livewire:library.library-switcher />` in the page header's actions (draws nothing with one library). Every placeholder page already has it.

**Abilities / page actions:** `library.counter` (add = issue, edit = return / renew, delete = cancel), `library.books` (add / edit / delete; the import page uses `library.books`), `library.members` (add / edit = block / delete), `library.overdue` (edit = send reminders), `library.reports` (none), `library.setup` (add / edit / delete). The librarian's defaults include every action of the first four (`PageActions::EVERYDAY`). Use `#[Can('library.books:add')]` etc. on Livewire methods. `dashboard.library` is registered (group "Dashboard · library"; shows with any of counter / books / reports / setup) — nothing renders it yet.

**Licence:** `LicenseModules::MAP['library']` is in, but the licence package's `LicenseState::MODULES` has no `library` yet, so the License Admin cannot switch it off until the package (and the admin) add it.

**Lists:** lookups `library_category`, `library_language` (Settings → Lists → Library: "Book categories", "Book languages"); on `LibraryBook` they are `category_code` / `language_code` (HasLookups).

**Tests:** `Tests\Concerns\SetsUpLibrary` — `setUpLibrary()`, `libraryStudent('VI', 'Riya')`, `libraryStaff()`, `libraryUser('librarian', $staff)`, `makeLibrary(name, code, classCodes, librarians, rules)`, `bookWithCopies($library, $title, $n)`.
