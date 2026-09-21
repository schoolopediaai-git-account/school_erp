# Deploying to the live server

Target: **<https://insidedigit.com/school-erp>** on StackCP shared hosting.

The environment file for it is `.env.production` in the project root. It is
git-ignored — it carries a real `APP_KEY` and the database password, and neither
belongs in a repository. Upload it and rename it to `.env` on the server.

---

## 1. What to upload

Everything in the repository, **plus two things the repository does not carry**:

| Not in git | Why | How to get it there |
|---|---|---|
| `vendor/` | Installed, not authored | `composer install --no-dev --optimize-autoloader` locally, then upload — shared hosting rarely has Composer |
| `public/build/` | Built, not authored | `npm run build` locally, then upload |

**`npm run build` has to run before every upload that touched a Blade file, a
Tailwind class or anything in `resources/`.** Tailwind 4 scans the templates and
only emits the classes it finds, so a class that appears for the first time in a
change you did not rebuild simply has no CSS on the server, and the page renders
unstyled in exactly that one place.

Do **not** upload: `.env` (the dev one), `.env.dusk.local`, `node_modules/`,
`storage/app/private/*`, `tests/`, `storage/logs/*`.

---

## 2. Where the web root points

This host does not give `https://insidedigit.com/school-erp` a document root of
its own, so the project sits in that folder exactly as it is:

```
public_html/school-erp/        <- the whole project, artisan and all
```

Two files at the project root make that work, and both are in the repository:

- **`.htaccess`** — denies every file and folder that must never be served, maps
  the handful of genuinely public files into `public/`, and sends everything
  else to the front controller.
- **`index.php`** — a copy of `public/index.php` with its paths shortened by one
  level. Laravel works out the URL the application lives at from the script that
  ran it, so **rewriting into `public/index.php` would make it decide the base is
  `/school-erp/public`** and print that in every route, redirect, asset and signed
  URL. Running the front controller from the folder the user actually asked for
  is what keeps those URLs right.

`public/index.php` and `public/.htaccess` stay exactly where they are and are
never reached.

**Verified, not assumed.** This arrangement was run under Apache 2.4.58 at
`/school-erp`: the sign-in page rendered with its built CSS, the form posted to
`/school-erp/login`, the Livewire endpoint resolved, the students, staff and
subjects screens returned 200, and `.env`, `.env.production`, `artisan`,
`composer.json`, `.git/config`, `PROJECT_PLAN.md`, `app/Models/Student.php`,
`vendor/autoload.php` and `storage/logs/laravel.log` all returned 403. Nothing
in the rendered HTML contained `/public`.

**If the host will give you a document root**, point it at `public/` instead and
delete the two root files — that arrangement is simpler and leaves nothing above
the web root to protect.

---

## 3. First run on the server

```bash
php artisan migrate --force          # --force: production refuses otherwise
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan exams:rebuild-summary    # the exam summary figures; safe to run any time
php artisan content:scan             # the words the school can reword; safe to run any time
```

`content:scan` reads every `__()` string out of the source into **System →
Content**. A screen added since the last upload says nothing new until it has
run, so it belongs in every deploy rather than in somebody's memory. It never
overwrites a wording the school has changed.

**Never** run `migrate:fresh`, `migrate:refresh` or `db:seed` here. The first two
drop every table; the third adds ten fictional students to a real register.

If you are restoring the database from a dump instead of migrating, import the
dump first and then run `php artisan migrate --force` to pick up anything newer
than the dump.

`storage:link` is deliberately absent, and **nothing needs it**.

Student photographs and staff documents live on the private disk and are
streamed by the application after it checks the session and the school scope
(PROJECT_PLAN.md 8.7). The **public** disk does not need the symlink either: its
URL points at a route that streams the file (`config/filesystems.php` →
`public` → `url`), so `Storage::disk('public')->url(...)` resolves with or
without it. Run `storage:link` if the host lets you and it changes nothing;
skip it and nothing breaks.

That is not belt-and-braces, it is the only thing that can work here. There is
no shell on this hosting to run the command with, and the root `.htaccess`
denies `/storage` outright — so a symlink that did exist would return 403.

`config:cache` means the server stops reading `.env` at runtime. After **any**
change to `.env`, run `php artisan config:clear && php artisan config:cache`
again or the change does nothing.

Writable by PHP: `storage/` and `bootstrap/cache/` (0755 is usually enough on
this host; 0775 if the web user differs from the FTP user).

---

## 4. What is not configured yet

- **Mail is `log`.** Password resets and notifications are written into the log
  file instead of being sent. Fill in the SMTP block in `.env` when there are
  real credentials, then clear the config cache.
- **Queues run on the `database` driver, drained by the scheduler.** Shared
  hosting has no supervisor, so `routes/console.php` schedules a worker every
  minute that empties the `reports` and `default` queues and stops
  (`--stop-when-empty --max-time=50`). **The one cron entry this needs:**
  `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`
  Without it, report cards asked for on Examination → Results sit at *Waiting
  for the queue*. The same schedule throws away built report files after a
  week, and at 02:00 rebuilds the exam summary figures (`rpt_exam_results`)
  from the stored results.
- **No backup job.** ADR-014 asks for a nightly dump plus binlog; StackCP's own
  backup is not that, and RPO ≤ 15 min is not met by it.

---

## 5. Two things that have already bitten

**`#138 - Cannot add foreign key on the base column of stored column`** when
importing a dump. This host's MariaDB is older than the development machine's
10.11 and refuses a foreign key on a column that a stored generated column
depends on. The schema no longer has any generated column, so a dump taken
after that change restores cleanly — take a fresh one rather than reusing an
old file.

**The URL reads `school-erp`, not `school-erp`.** `.env.production` uses exactly
what the host gave. If that is a typo in the hosting setup, fix it there and in
`APP_URL` together — a wrong `APP_URL` breaks password-reset links, signed URLs
and anything else built with `url()`.
