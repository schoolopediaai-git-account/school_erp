# Smart class (E-library) — going live on an existing school

Steps for putting Smart class → E-library (docs/design/smart-class-elibrary-plan.md §4, §5, §12) on a school that is
already live. The live host is FTP-only: no shell, no `php artisan`. Everything below is the hosting panel (cPanel /
StackCP), phpMyAdmin and FTP.

Rules that do not change: the live database is **updated**, never replaced; `storage/` and the licence are never
touched; the live `.env` is edited by hand, never overwritten.

The update package is `E:\others\sbm\deploy\school-erp-update-1.25.0-2026-11-14` (task E12.9, on top of 1.24.3): its
`database/` holds both SQL files and its `UPDATE.md` repeats these steps. The License server has its own folder,
`E:\others\sbm\deploy\license-admin-update-smart-class-2026-11-14` (task E12.10).

## What changes

| Where | What |
|---|---|
| New database `<main database>_smartclass` | The 6 smart class tables (subjects, the classes of a subject, chapters, topics, PDFs list, open log) and its `migrations` table — `docs/design/smart-class-create.sql` |
| Main database | `elibrary_settings` + its row (20 MB, no download), the Smart class permissions on roles the school already edited, the same on phones already signed in, the migration rows — `docs/design/smart-class-main-update.sql` |
| Live `.env` | `SMARTCLASS_DB_*` lines |
| Server folder | `storage/app/private/smartclass/` must be writable (the PDFs and covers go there) |
| PHP settings | `upload_max_filesize` and `post_max_size` at least `20M` |
| Files | The new code, and `vendor/insidedigit/erp-licence` (now knows the four Smart class modules) |
| License server | The four module ticks on the client form (`smart_class`, `smart_elibrary`, `smart_games`, `smart_quiz`). No License server database change. |

## Smart class stays OFF until it is ticked

The four Smart class codes are **paid add-ons** (`LicenseState::OPT_IN_MODULES`): unlike every other module, a code
the licence does not name is **off**, not on. So after this update Smart class is off at every school, whatever its
licence file or the server says, until the owner ticks **Smart class** (and **Smart class – E-library** for the
E-library) on the school's client in the License Admin. A sub-module works only when Smart class is ticked too.

**Update the License server first** (`license-admin-update-smart-class-2026-11-14`, after the two earlier
2026-11-14 License Admin updates). Without it the client form has no Smart class boxes, so there is nothing to tick.
Then tick, and the school gets it at its next licence check (next sign-in, about every 6 hours, or at once with
Settings → Licence → **Check now**).

## Checklist

1. **Back up the main database** (phpMyAdmin → Export, or the panel's backup). Keep the file.
2. **Make the smart class database** in the panel: MySQL Databases → new database. Name it like the main one plus
   `_smartclass`. The panel adds its account prefix, so the real name is e.g. `cpuser_school_erp_smartclass` — write
   the full name down. Collation `utf8mb4_unicode_ci` if the panel asks.
3. **Database user:** add the **existing** ERP database user to the new database (or make a new user for it). Give it
   **ALL PRIVILEGES** on it (the import needs CREATE, ALTER, INDEX and REFERENCES; the ERP needs SELECT, INSERT,
   UPDATE, DELETE).
4. **Make the smart class tables:** phpMyAdmin → select the **smart class** database → Import →
   `smart-class-create.sql`. Check: 7 tables (6 `sc_…` + `migrations` with 6 rows). Safe to import again if it stops
   halfway.
5. **Update the main database:** phpMyAdmin → select the **main** database → Import → `smart-class-main-update.sql`.
   Check: `elibrary_settings` has one row (20, 0); `migrations` has the eight `2026_11_14_5…` / `2026_11_14_6…` rows.
   Safe to import again: the permission and phone parts run only once (guarded by the `grant_elibrary_abilities`
   migration row), so a tick the school takes away later is never given back.
   Doing steps 4–5 before the code upload is harmless: the old code does not look at any of it.
6. **Fill `SMARTCLASS_DB_*` in the live `.env`** (edit the file in place over FTP or the panel's File Manager):
   ```
   SMARTCLASS_DB_DATABASE=cpuser_school_erp_smartclass
   SMARTCLASS_DB_HOST=
   SMARTCLASS_DB_PORT=
   SMARTCLASS_DB_USERNAME=
   SMARTCLASS_DB_PASSWORD=
   ```
   A line left empty takes the `DB_*` value, so with the **same** user only `SMARTCLASS_DB_DATABASE` is needed; with a
   **separate** user fill `SMARTCLASS_DB_USERNAME` and `SMARTCLASS_DB_PASSWORD` too. If `bootstrap/cache/config.php`
   exists on the server, delete it over FTP so the new `.env` lines are read (no shell to run `config:clear`).
7. **PHP upload limit:** in the panel's PHP settings (Select PHP Version → Options, MultiPHP INI Editor, or a
   `.user.ini` in the site folder) set `upload_max_filesize = 20M` and `post_max_size = 21M` or more (post must be a
   little bigger than the file). A PDF goes up through Livewire's temporary upload first, which allows up to 100 MB
   (`config/livewire.php`), so PHP's limit is the one that bites. The school's own limit (E-library settings, 20 MB by
   default) can never be set above what PHP allows; the settings page says so. If the school wants bigger PDFs, raise
   PHP first.
8. **Writable folder:** `storage/app/private/smartclass/` is made by the ERP on the first upload, inside
   `storage/app/private/` which is already writable (the licence lives there). If the host is strict about
   permissions, make the folder by hand (File Manager) with the same permissions as `storage/app/private/`
   (755 or 775).
9. **Upload the code** (the update package). Never upload `storage/`, `.env`, the licence file, or
   `bootstrap/cache` from the local project.
10. **License server**, if not done yet: upload `license-admin-update-smart-class-2026-11-14` there.
11. **Tick Smart class** for the school in the License Admin (client → modules: Smart class, Smart class –
    E-library; leave Games and Quiz as the owner sells them — they show "Coming soon" only). Since ERP 1.25.1 the
    License Admin pings the school on save (`POST /licence/refresh`, signed) and the next page or app request has it —
    web and phones, no sign-out. If the client's activity says the ping failed (a firewall, localhost), the school has
    it within 15 minutes, or press Settings → Licence → **Check now**.
12. **Check it works:** sign in as admin → the sidebar has **Smart class** → **Manage E-library** → Class subjects:
    add a class (Class V), a subject in it (Maths), a chapter and a topic, upload a small PDF to the topic; General
    subjects: add one (Story books) and upload a PDF to it → **E-library**: pick Class V, both open in the viewer.
    (Before 1.26.0 there was a separate Smart class → Subjects page; it is gone.) Settings → **E-library settings**
    shows 20 MB and download off. Reports → **E-library report** lists the two opens.
13. **Add the smart class database to the school's backups**, and `storage/app/private/smartclass/` with the files
    backup. The PDFs are not in either database.

## Import order, in one line

Main DB backup → create `<main>_smartclass` → `smart-class-create.sql` on it → `smart-class-main-update.sql` on the
main DB → `.env` → PHP limit → code → License server → tick → Check now.

## 1.26.0 — the E-library's own classes (plan §3.3)

From 1.26.0 the E-library has its **own class list** (`sc_classes`), typed on Manage E-library; it is no longer tied
to the ERP's classes. A school that already has the smart class database (1.25.0 / 1.25.1) needs two more SQL files,
both in the 1.26.0 package's `database/` (sources: `docs/design/smart-class-classes-update.sql` and
`docs/design/smart-class-classes-main-update.sql`):

1. **Back up both databases** (main and smart class).
2. **Smart class database** → Import `smart-class-classes-update.sql`. It makes `sc_classes`, gives every subject an
   E-library class, and moves what is already there: one E-library class per ERP class name in use (the name is copied
   once, no link kept), a subject ticked for three classes becomes three subjects, each chapter goes with the class it
   was made for. General subjects are not touched. Then `sc_subject_classes` and `sc_chapters.class_id` go.
   - The class **names** are read from the main database (`<main>.school_classes`) across databases. The main
     database's name is worked out from the smart class database's name (`cpuser_school_erp_smartclass` → main
     `cpuser_school_erp`); on a one-database host it is the same database. cPanel phpMyAdmin signs in as the cPanel
     account, which can read every database of the account, so this just works.
   - If the smart class database is named differently, open the SQL file and type the main database's full name in
     the first `SET @main_db := '';` line.
   - If the main database cannot be read, the import stops at once with "Table '…school_classes' doesn't exist" (or
     access denied) and **nothing in the smart class tables has changed**. Fix the name and import again.
   - A school with no class subjects yet does not read the main database at all.
   - Safe to import twice. Check: `sc_classes` lists one row per class name; `SHOW TABLES` has no
     `sc_subject_classes` and no `sc_tmp_…` tables; `migrations` has the six `2026_11_16_5…` rows.
3. **Main database** → Import `smart-class-classes-main-update.sql` (only the six migration rows; nothing changes
   shape there).
4. Upload the code. Then look at Manage E-library: the classes are there, named as the ERP classes were; rename or
   re-order them as the school likes.

**Why SQL and not an in-app step on the first request:** the live host is FTP-only and the move rewrites rows that
PDFs point at; doing it from a web request means a half-done move if PHP times out, and nobody watching. The SQL runs
once in phpMyAdmin, in one transaction for the data, with the old columns dropped only after every subject is placed.

**A school getting Smart class for the first time on 1.26.0** (never had 1.25.x): import `smart-class-create.sql`
(1.25.0 shape) and then `smart-class-classes-update.sql` on the new smart class database, then both main SQLs
(`smart-class-main-update.sql`, `smart-class-classes-main-update.sql`). With no data the update only reshapes the
tables. (New schools from `new-school.bat` get the 1.26.0 shape straight away — the fresh SQL is dumped from the
migrations.)

Verified 2026-11-16 on MariaDB 10.11: a 1.25.0-shape smart class database with old-shape data (a subject ticked for
three classes with per-class chapters, two ERP classes of one name, a gone ERP class, a blank class name, a removed
subject and chapter, a general subject, a class subject with nothing ticked) — SQL imported twice vs
`php artisan migrate`: columns, generated columns, indexes, foreign keys and every row identical (original subject ids
kept the same way too); also one-database host, a differently named database (stopped before any change, then ran with
`@main_db`), and an empty database. Written for MySQL 5.7/8 too (no window functions, no `ADD COLUMN IF NOT EXISTS`;
conditional changes through `PREPARE`), but only run on MariaDB here.

## Flip books from a book zip (docs/design/elibrary-flipbook-plan.md)

A school that already has the smart class database needs two more SQL files, both in the update package's
`database/` (sources: `docs/design/smart-class-flipbook-update.sql` and `docs/design/smart-class-flipbook-main-update.sql`):

1. **Back up both databases** (main and smart class).
2. **Smart class database** → Import `smart-class-flipbook-update.sql`: `sc_documents.format` (every existing row
   stays `pdf`) and `book_status`, the file columns may be empty, new tables `sc_document_pages` and
   `sc_document_contents`. Safe to import twice. Check: `SHOW TABLES LIKE 'sc_document_%'` lists contents, opens, pages.
3. **Main database** → Import `smart-class-flipbook-main-update.sql`: `elibrary_settings.max_book_page_kb` (1024) and
   `max_book_pages` (500), plus the four migration rows.
4. Upload the code. `storage/app/private/smartclass/elibrary/books/` must be writable (it is made on the first book).
5. PHP needs GD with WebP (already needed for subject logos). The book zip is opened in the browser, so PHP's `zip`
   extension is **not** needed, and each request carries at most 10 pages (about 1–3 MB), well under `post_max_size`.
6. The mobile app needs the new build with the flip viewer. An older app build lists a book but cannot open it (it has no PDF), so put the new app on the Play Store before teachers upload book zips.

## One-database hosts (fallback only)

If the plan allows only one database: skip steps 2–3, import `smart-class-create.sql` into the **main** database in
step 4 (every table starts with `sc_`, so nothing collides; its migration rows go into the main `migrations` table, and
the main update SQL then skips them), and leave `SMARTCLASS_DB_DATABASE` empty or set it to the main database's name.
Checked 2026-11-14: create SQL then main update SQL on one database, each imported twice — no error, and
`php artisan migrate` has nothing left to run.

## New schools

`new-school.bat` builds the smart class database's empty tables as `database/school_erp_fresh_smartclass.sql` in the
package, with `SMARTCLASS_DB_*` lines in `env.template` and the steps (third database, PHP limit) in the package's
`SETUP.md`.
