# Staff chat — going live on an existing school

Steps for putting Staff Chat (docs/design/staff-chat-plan.md) on a school that is already live. The live host is
FTP-only: no shell, no `php artisan`. Everything below is the hosting panel (cPanel / StackCP), phpMyAdmin and FTP.

Rules that do not change: the live database is **updated**, never replaced; `storage/` and the licence are never
touched; the live `.env` is edited by hand, never overwritten.

The update package is `E:\others\sbm\deploy\school-erp-update-1.24.0-2026-11-13` (task C8.3, on top of 1.23.1): its `database/` holds both SQL files and its `UPDATE.md` repeats these steps.

## What changes

| Where | What |
|---|---|
| New database `<main database>_chat` | The 8 chat tables (messages, groups, members, files list, read / delivery marks, hidden messages, log) — `docs/design/staff-chat-create.sql` |
| Main database | `chat_settings` + its row, the "Chat file types" list, the four `chat.*` permissions on roles the school already edited, the same on phones already signed in, the migration rows — `docs/design/staff-chat-main-update.sql` |
| Live `.env` | `CHAT_DB_*` lines |
| Files | The new code (and `vendor/insidedigit/erp-licence`, which now knows the `staff_chat` module) |

## Checklist

1. **Back up the main database** (phpMyAdmin → Export, or the panel's backup). Keep the file.
2. **Make the chat database** in the panel: MySQL Databases → new database. Name it like the main one plus `_chat`.
   The panel adds its account prefix, so the real name is e.g. `cpuser_school_erp_chat` — write the full name down.
   Collation `utf8mb4_unicode_ci` if the panel asks.
3. **Database user:** either add the **existing** ERP database user to the new database, or make a new user for it.
   Give it **ALL PRIVILEGES** on the chat database (the import needs CREATE, ALTER, INDEX and REFERENCES; the ERP needs
   SELECT, INSERT, UPDATE, DELETE).
4. **Make the chat tables:** phpMyAdmin → select the **chat** database → Import → `docs/design/staff-chat-create.sql`.
   Check: 9 tables (8 `chat_…` + `migrations` with 8 rows). Safe to import again if it stops halfway.
5. **Update the main database:** phpMyAdmin → select the **main** database → Import →
   `docs/design/staff-chat-main-update.sql`. Check: `chat_settings` has one row; `lookups` has 12 rows of type
   `chat_file_type`; `migrations` has the ten `2026_11_13_300…` rows. Safe to import again.
   Doing steps 4–5 before the code upload is harmless: the old code does not look at any of it.
6. **Fill `CHAT_DB_*` in the live `.env`** (edit the file in place over FTP or the panel's File Manager):
   ```
   CHAT_DB_DATABASE=cpuser_school_erp_chat
   CHAT_DB_HOST=
   CHAT_DB_PORT=
   CHAT_DB_USERNAME=
   CHAT_DB_PASSWORD=
   ```
   A line left empty takes the `DB_*` value, so with the **same** user only `CHAT_DB_DATABASE` is needed; with a
   **separate** user fill `CHAT_DB_USERNAME` and `CHAT_DB_PASSWORD` too. If `bootstrap/cache/config.php` exists on the
   server, delete it over FTP so the new `.env` lines are read (no shell to run `config:clear`).
7. **Upload the code** (the update package, once the owner has made it). Never upload `storage/`, `.env` or the licence
   file.
8. **Check it works:** sign in as a staff member → **Chat** is in the sidebar → send a message to a second staff
   member signed in elsewhere → it arrives with ticks; send a small PDF. Settings → **Chat settings** opens (5 MB,
   100 members, 15 / 60 minutes). The app's Chat tab shows for staff once the app update is out.
9. **Add the chat database to the school's backup.** Whatever backs up the main database (panel backup, manual export)
   must take `<main database>_chat` as well — chat messages are not in the main database.

## One-database hosts (fallback only)

If the plan allows only one database: skip steps 2–3, import `staff-chat-create.sql` into the **main** database in
step 4 (every table starts with `chat_`, so nothing collides), and set `CHAT_DB_DATABASE` to the main database's name.

## Licence

The licence file decides whether chat may be used. A licence file issued before `staff_chat` existed keeps chat
**on** (a module newer than the file is never switched off). So that a school's chat can be switched **off**, the
License Admin (E:/others/sbm/license_admin, live license-erp.schoolopedia.ai.in) needs `staff_chat` added to its
module list, and the school then needs a new licence file with it unticked. Not done here — that is a License Admin
change for its own builder.

## New schools

`new-school.bat` already builds the chat database's tables as `database/school_erp_fresh_chat.sql` in the package,
with `CHAT_DB_*` lines in `env.template` and the steps in the package's `SETUP.md`.
