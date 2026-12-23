---
name: update-package
description: Stage the current work session's changed files and migration SQL as a dated, versioned School ERP update folder under E:\others\sbm\deploy.
disable-model-invocation: true
argument-hint: "[minor | <version> | whole]"
---

Stage an update of School ERP for the owner to zip and upload. Argument: $ARGUMENTS

Read the memories `deploy-as-folder-not-zip` and `live-db-update-sql-only` first. They hold the full recipe and its gotchas. Do not run the app's tests for this unless they have not been run for this work.

1. **Version.** Read `VERSION` and raise the patch number. `minor` raises the minor number instead; a number given as the argument is used as it is. Write it to `VERSION`.
2. **Base.** The newest `E:\others\sbm\deploy\school-erp-update-*` folder is the base. If nothing in this conversation says which version is live, say which base was assumed.
3. **Files.** List deployable files newer than the base's `FILES.txt`: app, bootstrap/app.php, bootstrap/providers.php, config, database, lang, public, resources, routes, docs/help, artisan, composer.json, composer.lock, root index.php and .htaccess, VERSION. Leave out `database/updates` and tests.
   - Ship what this session changed. A file changed outside this session stays out unless this session's code needs it. Name every file left out.
   - Add the whole `public/build` only when CSS or JS changed, or a view uses a new Tailwind class; run `npm run build` first.
   - Add `vendor` only when `composer.lock` changed.
   - With `whole`, stage the whole project instead, by the recipe in the memory.
4. **SQL.** If new migrations exist, write `database/update-<from>-to-<to>.sql`.
   - Rewrite permission grants and other reads of the site's data as `INSERT IGNORE ... SELECT`.
   - Set `@batch` once at the top. Add each migration row with `SELECT '<name>', @batch FROM DUAL WHERE NOT EXISTS (...)`.
   - End every `CREATE TABLE` with `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`.
   - Verify on a scratch database: same result as `migrate`, and a second import changes nothing. Drop the scratch database afterwards.
   - Check the SQL for DROP, TRUNCATE and DELETE.
5. **Stage** `E:\others\sbm\deploy\school-erp-update-<version>-<yyyy-mm-dd>\` with `school-erp/`, `database/` when there is SQL, `FILES.txt` and `UPDATE.md`.
   - Never include `.env`, `storage/` or tests.
   - Compare every staged file to its source with `cmp`.
   - Do not overwrite an existing folder, and do not make a zip unless asked.
6. **UPDATE.md** follows the last package's shape: what is new in plain words, backup, import only the update SQL, upload, and what to check, including that the licence page shows Active.
7. **Finish.** Give the folder path, the version and base, the file count, the SQL and how it was verified, and anything left out. Add one line about the release to the `deploy-as-folder-not-zip` memory.
