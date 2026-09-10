# Deploying to the live server

Target: **<https://insidedigit.com/schoo-erp>** on StackCP shared hosting.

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

Laravel serves from `public/`, never from the project root. Everything above
`public/` — `.env` included — must sit outside what the web server will serve.

The tidy arrangement on StackCP:

```
/home/sites/…/public_html/
    schoo-erp/            <- document root for the URL, this IS public/
    school-erp-app/       <- the rest of the project, one level up and not served
```

So: upload the project to `school-erp-app/`, upload the contents of its `public/`
to `schoo-erp/`, and edit `schoo-erp/index.php` so its two `require` lines point
one directory up:

```php
require __DIR__.'/../school-erp-app/vendor/autoload.php';
$app = require_once __DIR__.'/../school-erp-app/bootstrap/app.php';
```

If the host will not let you split them, point the subfolder's document root at
`public/` in the control panel instead. **Do not** leave the project root
web-servable — `.env` would be downloadable.

---

## 3. First run on the server

```bash
php artisan migrate --force          # --force: production refuses otherwise
php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

**Never** run `migrate:fresh`, `migrate:refresh` or `db:seed` here. The first two
drop every table; the third adds ten fictional students to a real register.

If you are restoring the database from a dump instead of migrating, import the
dump first and then run `php artisan migrate --force` to pick up anything newer
than the dump.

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
- **Queues run on the `database` driver but nothing runs the worker.** Shared
  hosting has no supervisor, so add a cron entry when the first queued job
  ships:
  `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`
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

**The URL reads `schoo-erp`, not `school-erp`.** `.env.production` uses exactly
what the host gave. If that is a typo in the hosting setup, fix it there and in
`APP_URL` together — a wrong `APP_URL` breaks password-reset links, signed URLs
and anything else built with `url()`.
