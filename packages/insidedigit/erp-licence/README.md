# insidedigit/erp-licence

The School ERP's licence core, as a Composer package that is **copied into
`vendor/`** and switches itself on. Nothing in `bootstrap/app.php` or
`routes/` mentions it.

## What it does

- **Binds to the domain, and only the domain.** The host of the current
  request (lower case, no `www.`, no port; APP_URL on the command line) plus a
  secret made once in the licence storage directory gives the 12-character
  install id. Another domain, or `localhost`, is another installation.
- **Installation key** `IK1-…` - the id and host sealed
  (`crypto_box_seal`) to the curve25519 form of the licence Ed25519 public
  key. The school copies it; only the License Admin can open it.
- **Access sign-in** on `/licence` - Access ID (the licence id) + Access code
  `AC1-…` (8-byte nonce + Ed25519 signature over
  `school-erp-access/1|<ACCESS_ID>|<nonce hex>`). A session-only licence
  administrator (no user row) sees the key and uploads the licence file.
- **Licence file** `school-erp-licence/1` - verified on upload and on every
  request: format, signature, domain = request host, installation_code =
  install id for that host, status ACTIVE, valid_until.
- **First administrator** - a file may carry
  `first_admin: {name, email, password_hash}` (bcrypt, `$2y$`). After the
  file is accepted (upload on `/licence` or `license:install`),
  `License::bootstrapFirstAdmin()` hands it to the application's
  `Contracts\CreatesFirstAdmin` binding, which makes the super admin only
  when the install has no users at all (the ERP's
  `App\Support\License\FirstAdminInstaller`). The upload then says "Licence
  activated for <school>. Sign in with the login details Schoolopedia sent
  you."; if the account cannot be made the licence stays installed and the
  licence administrator stays signed in to upload again. A missing or
  unusable `first_admin` is ignored (logged) and the file still activates.
- **Enforcement** - `EnforceLicense` is appended to the `web` group (every
  page but `/licence` redirects there while the licence is not active) and
  `EnforceLicenseApi` is prepended to the `api` group (402
  `license_inactive`, 403 `module_disabled`). Both are added by
  `LicenceServiceProvider` itself. If either is missing from its group the
  state is `UNVERIFIED`, and a route that runs without the check is refused
  on `RouteMatched`.
- **Modules** - the licence server's last signed answer decides which
  modules are on when it carries `modules` (and `catalogue`, if sent);
  otherwise the uploaded file's lists do. The answer is saved on disk, so
  the owner switches a module on or off in the License Admin and the school
  gets it at the next online check (a sign-in, the periodic check or Check
  now) - no new file. While the server cannot be reached the last answer's
  list stays; uploading a new file drops the saved answer until the next
  check. A code the licence's catalogue does not know is on - except the
  paid add-ons in `LicenseState::OPT_IN_MODULES` (`smart_class`,
  `smart_elibrary`, `smart_games`, `smart_quiz`, `gallery`), which are on only
  when the list names them.
- **Check now ping** - `POST /licence/refresh` (`licence.refresh`): the
  License Admin calls it when it changes a client's modules, status, dates,
  student limit, domains or key. No session, no CSRF, outside the licence
  check (works while blocked or expired), throttled to 6 a minute per IP.
  Body `{ts, signature}`: the License Admin's Ed25519 signature over
  `school-erp-licence-refresh/1|<this host>|<ts>`, `ts` within 10 minutes.
  A good ping only marks the next check due (`License::acceptRefreshPing`,
  cache key `license:due-now`, kept until a signed answer is saved; the retry
  pause still applies after a failed call) and answers 204; anything else is
  403. The licence server is never called inside the ping itself.
- **Commands** - `license:code`, `license:install <path>`, `license:status`,
  `license:check`.
- **Always enforced, never configured.** There are no `LICENSE_*` environment
  variables and no switch: `APP_ENV`, `APP_DEBUG` or anything else in `.env`
  changes nothing about the licence, on a school's server, on `localhost` or
  on a developer's machine. The only licence server is the uploaded file's
  `server_url` - a file without one counts as "could not be reached" and the
  grace period decides.

## Constants (src/License.php)

| Constant | Value | What it is |
|---|---|---|
| `PUBLIC_KEY` | production Ed25519 key, base64 | the only key files, Access codes and online answers are checked with |
| `GRACE_HOURS` | 72 | how long the last good online answer carries the school while the server cannot be reached |
| `TIMEOUT_SECONDS` | 5 | the online call's timeout (a sign-in waits on it) |
| `RETRY_AFTER_SECONDS` | 300 | the pause after a failed call before a page asks again |
| `TIMEZONE` | Asia/Kolkata | the calendar day an expiry date ends on |
| `SUPPORT_NAME` / `SUPPORT_EMAIL` / `SUPPORT_PHONE` | Schoolopedia / schoolopediainfo@gmail.com / (empty) | the contact on `/licence` before a licence file names one - fill them in here for a release |

The licence files (`license.lic`, `.bak`, `license-check.json`,
`license-instance`) live in `storage/app/private`, never under `public/`.
Losing `license-instance` changes the installation key.

`config/license.php` keeps only wiring (`login_field`, `module_routes`) and
reads no environment.

## Testing

The test seam is **code, not configuration**: static methods a test calls
itself. No environment variable, config value or request input reaches them,
and they throw outside the command-line SAPI, so a web server (php-fpm,
Apache, `php -S`/`artisan serve`) can never run with them.

- `License::fake(?LicenseState $state = null)` - every request gets `$state`,
  by default an activated licence with every module, no student limit and no
  end date; nothing is read, verified or asked online. The ERP's
  `tests/TestCase.php` calls it in `setUp()`, so ordinary feature tests run
  as an activated install.
- `License::useKeysForTesting(?string $publicKeyBase64, string $storagePath)`
  - the real licence, verified for real, with the test's own Ed25519 public
  key (or `PUBLIC_KEY` when null) and licence files in `$storagePath`.
  `tests/Feature/LicenseTest.php` uses it with a keypair made per test.
- `License::resetForTesting()` - back to the production key and storage.

Each lasts for the PHP process until another of them is called.

The application keeps only glue: Settings -> Licence (Livewire), the warning
banner, module -> ability stripping (`App\Support\License\LicenseModules`),
the student counter (`License::countStudentsUsing()` in AppServiceProvider)
and the API envelope mapping of `LicenseRefusal`.

## Layout

```
packages/insidedigit/erp-licence/
  composer.json            name, PSR-4 Insidedigit\ErpLicence\ => src/, extra.laravel.providers
  config/license.php       merged as config('license') - wiring only, no env
  routes/web.php           /licence, /licence/sign-in, /sign-out, /upload, /check
  resources/views/         page.blade.php, partials/{key,upload,contact}.blade.php  (erp-licence::)
  src/
    LicenceServiceProvider.php
    License.php            the service (state, install, inspect, access, online check)
    LicenseState.php  LicenseFileRefusal.php  LicenseRefusal.php
    Support/               Crockford, Host, InstallationKey, AccessCode
    Http/                  Middleware/, Controllers/LicenceController, Requests/, LicenceAdminSession
    Console/               LicenseCode, LicenseInstall, LicenseStatus, LicenseCheck
```

## Changing it

The root `composer.json` requires it from a `path` repository with
`"options": {"symlink": false}`, so `vendor/insidedigit/erp-licence` is a
**copy**. Editing `vendor/` directly is lost on the next install; editing
`packages/` does nothing until it is copied again:

1. Edit the files under `packages/insidedigit/erp-licence/`.
2. Copy them into vendor: `composer update insidedigit/erp-licence`
   (bump `version` in this package's composer.json for a release). Without
   a version bump Composer may see nothing to update - then
   `composer reinstall insidedigit/erp-licence` copies the files again.
3. `php artisan package:discover` (Composer runs it) must list
   `insidedigit/erp-licence`.
4. `php artisan view:clear` if a view changed; `npm run build` if a view
   uses a Tailwind class the app does not use elsewhere.
5. Run `tests/Feature/LicenseTest.php`.

`License::PUBLIC_KEY` is the License Admin's production public key. A new
admin keypair means a new package release with the new key in it.
