# Deploying to the live server

Target: **<https://schoolopedia.ai.in/school-erp>** on StackCP shared hosting.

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

This host does not give `https://schoolopedia.ai.in/school-erp` a document root of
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
- **The queue also runs without cron or SSH (web runner).** Nothing to set up.
  `App\Support\Queue\WebQueueRunner` runs `queue:work` inside a web request,
  for a few seconds, on the `imports`, `reports` and `default` queues, and
  stops as soon as they are empty. A cache lock (`web-queue-runner`) keeps it
  to one request at a time. It is started in two places:
  1. `DrainQueueAfterResponse` (web middleware) - after **any** page has been
     sent, for up to 20 s. Only on PHP-FPM or LiteSpeed, where
     `fastcgi_finish_request` / `litespeed_finish_request` closes the
     connection first, so the visitor never waits for it. On Apache mod_php
     or `php artisan serve` it does nothing.
  2. Students → Import polls every 3 s while an import is running and works
     the queue for 8 s itself - so it also runs locally under `artisan serve`.
  An import reads 100 rows (or 15 s) per job run and queues the rest, so each
  run fits inside the host's 30-second limit. Cron is optional: where it
  exists, the schedule above drains the same queues too.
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

---

## 6. One-click sign-in from the Owner Portal

The Owner Portal can open this school already signed in (its **Open** button
posts a signed, single-use token to `POST /sso/owner`). It is **off** until
the school's `.env` has the portal's public key for this school:

1. In the Owner Portal, open this school and copy its **public key** (base64).
2. Put it in this server's `.env`:
   ```
   OWNER_SSO_PUBLIC_KEY=<the base64 key>
   ```
3. If the config is cached (it is on the live server — see section 3), run
   `php artisan config:clear && php artisan config:cache`. Without a shell,
   deleting `bootstrap/cache/config.php` over FTP clears the cache too (the
   site then reads `.env` directly).

Run `php artisan migrate --force` once as well: the update adds the
`owner_sso_tokens` table, which remembers each used token so it can never sign
in twice.

Empty, missing or not a valid key means one-click sign-in is off and
`/sso/owner` answers 404. The key is only the **public** half — the portal
keeps the secret one — so it is safe in `.env`, but after **Change key** in the
portal the new public key has to be put here again, or every Open is refused.

The token signs in as the login whose email the portal holds for this school.
That login must exist here, not be blocked, and be allowed on the website; the
licence is checked exactly as on a normal sign-in. A refused Open always shows
the same sentence ("This one-click sign-in did not work…"); the real reason —
bad signature, wrong address, expired, already used, unknown email — is written
to `storage/logs/laravel.log` as a warning beginning *Owner Portal sign-in
refused*. Most often it is a clock more than 30 seconds out, or the school
address saved in the portal not matching `APP_URL` here.

---

## 7. Step-by-step progress on the import pages (streaming)

Since 2026-11-12 a slow import action (first: Student fees → Import old fee
payments, Fee setup → Import fee chart) shows its real steps and counts on the
busy cover *while it runs*. There is no queue, cron or WebSocket behind it: the
action sends small JSON messages down its own `/livewire/update` response with
Livewire's `stream()` (`App\Support\Progress\ProgressStream`), and the browser
reads them as they arrive.

**Nothing to configure.** For the response that streams (and only that one) the
app itself:

- turns PHP's `zlib.output_compression` off and closes PHP's output buffers
  (`output_buffering` in php.ini) once the headers are out;
- sends `Content-Encoding: none` and `Cache-Control: no-transform`, so Apache's
  mod_deflate and compressing proxies pass it through, and `X-Accel-Buffering: no`
  (Livewire's own) for nginx in front;
- under mod_php also sets Apache's `no-gzip` for the request.

Verified locally under Apache 2.4 + mod_php with `output_buffering=4096`,
`zlib.output_compression=On` and `SetOutputFilter DEFLATE` (the worst a host can
set): four messages one second apart arrived one second apart, uncompressed.
With Livewire's `stream()` alone, the same probe arrived all at once at the end,
gzipped.

**Do not** add `text/event-stream` to the `AddOutputFilterByType DEFLATE` line
in the root `.htaccess`.

**What the app cannot switch off from PHP:** a FastCGI layer that collects the
whole response first (mod_fcgid's `FcgidOutputBufferSize`, 64 KB by default;
LiteSpeed's response buffering; some proxies). There the messages still arrive,
just all together at the end - the cover then shows its plain spinner and line
for the whole run, exactly as before. Nothing breaks.

**How to check on live** (read-only): open an import page, F12 → Network, press
Check with a real file, click the `update` request. Its `Content-Type` is
`text/event-stream`, and the cover shows "Step 1 of 4…" moving during the run.
If the cover stays on the plain spinner until the end, the host is buffering.
