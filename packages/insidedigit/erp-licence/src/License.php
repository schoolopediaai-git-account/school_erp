<?php

namespace Insidedigit\ErpLicence;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Insidedigit\ErpLicence\Contracts\CreatesFirstAdmin;
use Insidedigit\ErpLicence\Http\Middleware\EnforceLicense;
use Insidedigit\ErpLicence\Http\Middleware\EnforceLicenseApi;
use Insidedigit\ErpLicence\Support\AccessCode;
use Insidedigit\ErpLicence\Support\Host;
use Insidedigit\ErpLicence\Support\InstallationKey;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Whether this installation may run on the web address it is being opened
 * at: the licence file the school uploaded, checked again on every request
 * rather than believed.
 *
 * **Bound to the domain, and only the domain.** One school is one domain;
 * any number of people use it from anywhere, on the website and the app. So
 * nothing here looks at a user, an IP, a device or a browser - only the host
 * of the current request (Support\Host; APP_URL on the command line) and a
 * secret made once on this server. Together they give the 12-character
 * install id (Support\InstallationKey). Another domain, or `localhost`, is a
 * different id and needs its own licence file.
 *
 * **Activation.** The License Admin gives the school's administrator an
 * Access ID and Access code (Support\AccessCode). Signed in with them on
 * /licence, the administrator sees the installation key - the id and host,
 * sealed to the admin's key so the school cannot read or edit it - and sends
 * it to the admin, who issues a licence file:
 * `{"format": "school-erp-licence/1", "payload": base64(JSON),
 * "signature": base64(Ed25519 detached signature over that JSON)}`. It is
 * accepted only when inspect() finds nothing wrong - the format, the
 * signature, this domain, this install id, status ACTIVE and an end date
 * still to come - and kept as license.lic (the one before as .bak).
 *
 * **Checked every time.** The saved file goes through the same inspection on
 * every request, against the host of that request, so a file edited by
 * hand, copied to another server or opened on another domain stops working
 * at once.
 *
 * **Online checks, always.** Every installed licence is also checked with
 * the licence server at the file's `server_url` - and only there: a file
 * without one counts as "could not be reached", and the grace period decides.
 * The file's `online_check` flag is no longer read. The server is asked:
 *   - on every sign-in, once the password is right and before the session
 *     or token exists (checkAtLogin(), hooked by LicenceServiceProvider);
 *   - now and then for people already signed in (check_again_after), under
 *     a cache lock;
 *   - at the next request after the License Admin pinged POST
 *     /licence/refresh (a module, the status, the dates or the student limit
 *     changed there) - acceptRefreshPing() only marks the check due, it
 *     never calls the server inside the ping itself.
 * The server's signed answer can suspend the licence for the whole
 * installation, and it must have confirmed the licence within the grace
 * period (72 hours): past that, a server that cannot be reached blocks too.
 *
 * **Always enforced, and nothing outside the code changes it.** There is no
 * switch: no LICENSE_* environment variable exists, and no config value
 * decides anything about the licence.
 * The public key, the grace period, the timeouts, the storage directory, the
 * calendar and the fallback support contact are constants of this class, so
 * a school editing .env (APP_ENV=local, APP_DEBUG=true or anything else)
 * runs under exactly the same licence as before.
 *
 * **Tests** get a seam in code only - fake() and useKeysForTesting(), static
 * calls a test makes itself, refused outside the command-line SAPI. See the
 * package README.
 */
class License
{
    /**
     * The License Admin's Ed25519 public key (base64, 32 bytes) - production.
     * The only key a licence file, an Access code or an online answer is
     * checked with: there is no config or environment override, so editing
     * .env cannot swap in a key somebody else signs with.
     */
    public const PUBLIC_KEY = '0KCzw1llDI0xmf43TQqSBEj1NdFAVqB7sJUSYhOKbqI=';

    /**
     * How long the last good online answer carries the school while the
     * licence server cannot be reached; after that, sign-ins and pages are
     * refused.
     */
    public const GRACE_HOURS = 72;

    /** Seconds for the whole online call (a sign-in waits on it). */
    public const TIMEOUT_SECONDS = 5;

    /** After a failed call, how long before a page tries again by itself. */
    public const RETRY_AFTER_SECONDS = 300;

    /** The school's calendar day: an expiry date ends at midnight in India. */
    public const TIMEZONE = 'Asia/Kolkata';

    /*
    | Whom to call, on /licence while there is no licence file to name
    | anybody (a licence file's own `support` wins). Fill these in here, in
    | the package source, for a release - they are deliberately not settings.
    */
    public const SUPPORT_NAME = 'Schoolopedia';

    public const SUPPORT_EMAIL = 'schoolopediainfo@gmail.com';

    public const SUPPORT_PHONE = '';

    public const FORMAT = 'school-erp-licence/1';

    /** Largest licence file accepted, in bytes. A real one is about 1 KB. */
    public const MAX_FILE_BYTES = 20480;

    private const FILE = 'license.lic';

    private const REMOTE_FILE = 'license-check.json';

    private const INSTANCE_FILE = 'license-instance';

    private const LOCK = 'license:refresh';

    private const RETRY_AT = 'license:retry-at';

    private const LAST_ERROR = 'license:last-error';

    /** Set by a License Admin ping: ask the server at the next request. */
    private const DUE_NOW = 'license:due-now';

    /** What a refresh ping's signature covers: `<prefix>|<host>|<unix time>`. */
    public const REFRESH_PING = 'school-erp-licence-refresh/1';

    /** How far a ping's time may be from ours, either way, in seconds. */
    public const REFRESH_PING_WINDOW_SECONDS = 600;

    /** How the application counts the students the licence limit is about. */
    private static ?Closure $studentCounter = null;

    /** Test seam (fake()): the state every request gets, nothing checked. */
    private static ?LicenseState $fake = null;

    /** Test seam (useKeysForTesting()): the raw public key in place of PUBLIC_KEY. */
    private static ?string $testPublicKey = null;

    /** Test seam (useKeysForTesting()): the licence storage directory. */
    private static ?string $testStoragePath = null;

    /**
     * Signatures already checked in this process, by hash of key, signature
     * and message. Without ext-sodium one check costs about 100 ms, and the
     * same saved file is asked about several times in one request.
     *
     * @var array<string, bool>
     */
    private static array $verified = [];

    /** The host of the request being served; null means APP_URL's (command line, queue). */
    private ?string $requestHost = null;

    private ?LicenseState $state = null;

    /** @var array<string, mixed>|false|null false: read and refused; null: not read yet */
    private array|false|null $installed = null;

    private ?LicenseFileRefusal $installedRefusal = null;

    /** @var array{instance: string, secret: string}|null */
    private ?array $instanceData = null;

    /** The request being answered for; a new one starts a new call record. */
    private ?Request $request = null;

    /**
     * Whether the licence server was called during this request, and how it
     * went: null not called, true a signed answer was saved, false no signed
     * answer. One call per request at most - the periodic refresh and the
     * sign-in check share it.
     */
    private ?bool $called = null;

    /**
     * checkAtLogin()'s answer for this request, once asked.
     *
     * @var array{0: ?string}|null
     */
    private ?array $loginVerdict = null;

    // ------------------------------------------------------------ the request

    /**
     * Answer for this request's host from now on, afresh. Called before any
     * middleware runs (on RouteMatched) and again by the middleware.
     */
    public function useRequest(Request $request): void
    {
        if ($request !== $this->request) {
            $this->request = $request;
            $this->called = null;
            $this->loginVerdict = null;
        }

        $this->requestHost = Host::normalise($request->getHost());
        $this->forget();
    }

    /** Answer for APP_URL's host: the command line and queue workers. */
    public function useConsole(): void
    {
        $this->request = null;
        $this->called = null;
        $this->loginVerdict = null;
        $this->requestHost = null;
        $this->forget();
    }

    /** The answer for this request - verified once, remembered until forget(). */
    public function current(): LicenseState
    {
        if ($this->state !== null) {
            return $this->state;
        }

        if (self::$fake !== null) {
            return $this->state = self::$fake;
        }

        // Never a second call in the same request: a sign-in that has just
        // asked, or a refresh that has just failed, is the answer for now.
        if ($this->called === null && $this->onlineCheckEnabled() && $this->isDue()) {
            $this->refreshUnderLock();
        }

        return $this->state = $this->evaluate();
    }

    /** Read the saved file afresh on the next current(). */
    public function forget(): void
    {
        $this->state = null;
        $this->installed = null;
        $this->installedRefusal = null;
    }

    /**
     * The host being answered for. Server side only: it is logged and sent
     * to the licence server, and never shown on a page - the installation
     * key carries it sealed.
     */
    public function host(): string
    {
        return $this->requestHost ?? Host::fromAppUrl();
    }

    // ------------------------------------------------------------ identity

    /** This installation's 12-character id at the current host. */
    public function installId(): string
    {
        return InstallationKey::id($this->host(), (string) hex2bin($this->instanceData()['secret']));
    }

    /**
     * The `IK1-…` installation key for the current host, sealed to the
     * licence public key - different on every call, the same id and host
     * inside. Null while there is no public key to seal it to.
     */
    public function installationKey(): ?string
    {
        $publicKey = $this->publicKey();

        return $publicKey === null ? null : InstallationKey::seal($this->installId(), $this->host(), $publicKey, CarbonImmutable::now()->getTimestamp());
    }

    /**
     * Whether an Access ID and Access code may open the licence
     * administrator's view: the code must be signed by the License Admin for
     * that Access ID, and - once a licence file is stored - the Access ID
     * must be that licence's id, so the administrator of one school cannot
     * replace another school's licence with theirs.
     */
    public function acceptsAccess(string $accessId, string $code): bool
    {
        $publicKey = $this->publicKey();

        if ($publicKey === null || ! AccessCode::verify($accessId, $code, $publicKey)) {
            return false;
        }

        $stored = $this->storedLicenceId();

        return $stored === null || hash_equals(AccessCode::normaliseId($stored), AccessCode::normaliseId($accessId));
    }

    // ------------------------------------------------------------ the file

    /**
     * Check a licence file and, if nothing is wrong with it, make it this
     * installation's licence. The previous file is kept as license.lic.bak;
     * any online answer about it is dropped.
     *
     * @return array<string, mixed> the accepted payload
     *
     * @throws LicenseFileRefusal naming the check that failed
     */
    public function install(string $contents): array
    {
        $payload = $this->inspect($contents, forInstall: true);

        $path = $this->path(self::FILE);
        File::ensureDirectoryExists(dirname($path));

        if (File::exists($path)) {
            File::copy($path, $path.'.bak');
        }

        // Written whole and then moved into place, so a request reading at
        // the same moment sees the old file or the new, never half.
        File::put($path.'.tmp', $contents);
        File::move($path.'.tmp', $path);

        File::delete($this->path(self::REMOTE_FILE));
        Cache::forget(self::RETRY_AT);
        Cache::forget(self::LAST_ERROR);

        Log::info('Licence file installed', [
            'licence_id' => $payload['licence_id'] ?? null,
            'valid_until' => $payload['valid_until'] ?? null,
            'host' => $this->host(),
        ]);

        $this->forget();

        return $payload;
    }

    /**
     * The first administrator a licence file names for a brand-new install -
     * `first_admin: {name, email, password_hash}` - or null when the file
     * names none, or names one that is not usable (logged: the file is
     * signed, so that is a License Admin fault, not the school's).
     *
     * @param  array<string, mixed>  $payload
     * @return array{name: string, email: string, password_hash: string}|null
     */
    public function firstAdmin(array $payload): ?array
    {
        $given = $payload['first_admin'] ?? null;

        if ($given === null) {
            return null;
        }

        $name = is_array($given) && is_string($given['name'] ?? null) ? trim($given['name']) : '';
        $email = is_array($given) && is_string($given['email'] ?? null) ? strtolower(trim($given['email'])) : '';
        $hash = is_array($given) && is_string($given['password_hash'] ?? null) ? $given['password_hash'] : '';

        if ($name === '' || mb_strlen($name) > 255
            || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/^\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}$/', $hash) !== 1) {
            Log::warning('Licence file names a first administrator that cannot be used', [
                'licence_id' => $payload['licence_id'] ?? null,
            ]);

            return null;
        }

        return ['name' => $name, 'email' => $email, 'password_hash' => $hash];
    }

    /**
     * After a licence file is accepted: on a brand-new install, make the
     * first administrator the file names, through the application's
     * CreatesFirstAdmin. True when an account was made; false when the file
     * names none, the application binds nothing, or the install already has
     * users. A failure to make the account is thrown - the licence itself
     * stays installed, and uploading the file again tries again.
     *
     * @param  array<string, mixed>  $payload  the accepted payload, as install() returned it
     */
    public function bootstrapFirstAdmin(array $payload): bool
    {
        $admin = $this->firstAdmin($payload);

        if ($admin === null || ! app()->bound(CreatesFirstAdmin::class)) {
            return false;
        }

        $created = app(CreatesFirstAdmin::class)->createFirstAdmin(
            $admin['name'],
            $admin['email'],
            $admin['password_hash'],
            is_string($payload['school'] ?? null) && trim($payload['school']) !== '' ? trim($payload['school']) : null,
        );

        if ($created) {
            Log::info('First administrator created from the licence file', ['licence_id' => $payload['licence_id'] ?? null]);
        }

        return $created;
    }

    /**
     * The payload of a licence file, or the refusal naming what is wrong
     * with it. In this order: the format, the public key being there to
     * check with, the signature, this host, this install id, status ACTIVE -
     * and, for a new upload only, an end date still to come (the saved file
     * reaching its end is EXPIRED, not a refusal).
     *
     * @return array<string, mixed>
     *
     * @throws LicenseFileRefusal
     */
    public function inspect(string $contents, bool $forInstall = false): array
    {
        $payload = $this->verifiedPayload($contents);

        $domain = is_string($payload['domain'] ?? null) ? Host::normalise($payload['domain']) : '';
        $id = is_string($payload['installation_code'] ?? null) ? strtoupper(trim($payload['installation_code'])) : '';

        if ($domain === '' || ! hash_equals($this->host(), $domain) || ! hash_equals($this->installId(), $id)) {
            // The hosts go to the log, never into the sentence: the page is
            // public, and the file's domain is the licensed school's.
            if ($forInstall) {
                Log::warning('Licence file refused: made for another installation or web address', [
                    'file_domain' => $domain, 'file_installation_code' => $id,
                    'host' => $this->host(), 'installation_code' => $this->installId(),
                ]);
            }

            throw new LicenseFileRefusal(
                __('This licence file was made for a different installation or web address. Send the key shown here to Schoolopedia for a new file.'),
                $domain !== '' && hash_equals($this->host(), $domain) ? LicenseFileRefusal::INSTALLATION : LicenseFileRefusal::DOMAIN,
            );
        }

        $status = strtoupper(is_string($payload['status'] ?? null) ? $payload['status'] : '');

        if ($status !== 'ACTIVE') {
            throw new LicenseFileRefusal(
                __('This licence file is not an active licence. Contact Schoolopedia.'),
                LicenseFileRefusal::STATUS,
            );
        }

        $validUntil = $this->parseDate($payload['valid_until'] ?? null);

        if ($validUntil === null) {
            throw $this->notALicence();
        }

        if ($forInstall && $validUntil->lessThan($this->today())) {
            throw new LicenseFileRefusal(
                __('This licence file ended on :date. Ask Schoolopedia for a renewed file.', ['date' => $validUntil->format('d/m/Y')]),
                LicenseFileRefusal::DATE,
            );
        }

        return $payload;
    }

    public function isActivated(): bool
    {
        return File::exists($this->path(self::FILE));
    }

    /** The public key is there to check a file with. */
    public function isConfigured(): bool
    {
        return $this->publicKey() !== null;
    }

    /**
     * Whether this package's middleware still sits on the `web` and `api`
     * groups. The service provider puts it there itself; if it has been
     * taken off since, nothing may be trusted to have been checked, and the
     * licence is UNVERIFIED.
     */
    public function middlewareInPlace(): bool
    {
        $groups = app('router')->getMiddlewareGroups();

        return in_array(EnforceLicense::class, $groups['web'] ?? [], true)
            && in_array(EnforceLicenseApi::class, $groups['api'] ?? [], true);
    }

    // ------------------------------------------------------------ online checks

    /**
     * Whether the licence is checked online: always, once a licence file
     * verifies for this host. (The file's own `online_check` flag is no
     * longer read.) A licence without any server to ask is still "checked" -
     * every call fails, and the grace period decides.
     */
    public function onlineCheckEnabled(): bool
    {
        return $this->installedPayload() !== null;
    }

    /**
     * The licence server to ask: the installed file's `server_url`, and
     * nothing else - no config, no environment. Null for a file without one
     * (every check then counts as "could not be reached").
     */
    public function serverUrl(): ?string
    {
        $fromFile = $this->installedPayload()['server_url'] ?? null;

        if (is_string($fromFile) && trim($fromFile) !== '') {
            return rtrim(trim($fromFile), '/');
        }

        return null;
    }

    /**
     * Ask the licence server now, whatever the schedule says ("Check now",
     * "Check again", license:check). Still under the lock.
     *
     * @return bool whether a new signed answer was saved
     */
    public function checkNow(): bool
    {
        if (! $this->onlineCheckEnabled()) {
            return false;
        }

        Cache::forget(self::RETRY_AT);
        $saved = $this->refreshUnderLock();
        $this->forget();

        return $saved;
    }

    /**
     * The License Admin's "check now" ping (POST /licence/refresh): when its
     * signature holds, the next request asks the licence server, whatever
     * check_again_after or the retry pause say. Nothing is called here - the
     * ping is answered at once, and a stream of pings costs at most one call
     * per request that follows.
     *
     * The ping carries no secret: `signature` is the License Admin's Ed25519
     * signature over `school-erp-licence-refresh/1|<this host>|<ts>`, so a
     * ping made for another school, or by anybody else, is ignored; `ts`
     * must be within REFRESH_PING_WINDOW_SECONDS of now.
     *
     * @return bool whether the ping was taken
     */
    public function acceptRefreshPing(mixed $timestamp, mixed $signature): bool
    {
        $publicKey = $this->publicKey();

        if ($publicKey === null || ! is_numeric($timestamp) || ! is_string($signature)) {
            return false;
        }

        $ts = (int) $timestamp;
        $raw = base64_decode($signature, true);

        if (abs(time() - $ts) > self::REFRESH_PING_WINDOW_SECONDS || $raw === false || strlen($raw) !== 64) {
            return false;
        }

        try {
            $valid = sodium_crypto_sign_verify_detached($raw, self::REFRESH_PING.'|'.$this->host().'|'.$ts, $publicKey);
        } catch (Throwable) {
            $valid = false;
        }

        if ($valid) {
            $this->markDue();
        }

        return $valid;
    }

    /** Ask the licence server at the next request, and keep asking until an answer is saved. */
    public function markDue(): void
    {
        Cache::put(self::DUE_NOW, true, now()->addDays(7));
        Cache::forget(self::RETRY_AT);
    }

    /** Whether a ping is waiting for the next request's check. */
    public function isMarkedDue(): bool
    {
        return Cache::get(self::DUE_NOW) === true;
    }

    /**
     * The sign-in check: called once the credentials are right and before
     * the session or token exists (LicenceServiceProvider hooks it on the
     * guard's Validated event and on the creation of an API token).
     *
     * Asks the licence server synchronously - one call per sign-in, shared
     * with a periodic refresh the same request may already have made - and
     * saves a signed answer whatever it says, so a licence the admin has
     * removed, suspended or ended stops the whole installation, not only
     * this sign-in. With no signed answer (timeout, network, an unsigned or
     * foreign reply) the last good answer carries the sign-in only within
     * the grace period.
     *
     * @return string|null why the sign-in is refused, in one sentence; null to let it through
     */
    public function checkAtLogin(): ?string
    {
        if (self::$fake !== null) {
            return self::$fake->isAllowed() ? null : self::$fake->reasonText();
        }

        if ($this->loginVerdict !== null) {
            return $this->loginVerdict[0];
        }

        $this->forget();

        if ($this->called === null && $this->onlineCheckEnabled()) {
            $this->refreshForLogin();
        }

        $this->forget();
        $state = $this->current();
        $refusal = $state->isAllowed() ? null : $this->loginRefusalText($state);

        if ($refusal !== null) {
            Log::notice('Sign-in refused by the licence', ['reason' => $state->reason, 'host' => $this->host()]);
        }

        $this->loginVerdict = [$refusal];

        return $refusal;
    }

    /**
     * When the licence server last confirmed this licence as ACTIVE, with a
     * signed answer we trust.
     */
    public function lastVerifiedAt(): ?CarbonImmutable
    {
        $remote = $this->remotePayload();
        $issued = $remote['issued_at'] ?? null;

        if (! is_string($issued) || strtoupper(is_string($remote['status'] ?? null) ? $remote['status'] : '') !== 'ACTIVE') {
            return null;
        }

        return $this->parseTime($issued);
    }

    /** The status in the licence server's last signed answer (ACTIVE, BLOCKED…), or null if none is saved. */
    public function lastAnswerStatus(): ?string
    {
        $status = $this->remotePayload()['status'] ?? null;

        return is_string($status) && $status !== '' ? strtoupper($status) : null;
    }

    /** Why the last call did not produce an answer, if it did not. */
    public function lastError(): ?string
    {
        $error = Cache::get(self::LAST_ERROR);

        return is_string($error) ? $error : null;
    }

    // ------------------------------------------------------------ students

    /**
     * How the application counts the students on its roll - it owns the
     * students; this package only compares the count with the licence.
     */
    public static function countStudentsUsing(?Closure $counter): void
    {
        self::$studentCounter = $counter;
    }

    /** Students on the roll now, as the application counts them. */
    public function activeStudents(): int
    {
        return self::$studentCounter === null ? 0 : (int) (self::$studentCounter)();
    }

    /**
     * Why one more student does not fit, or null when they do (or there is
     * no limit). Asked by every way a student reaches the roll, inside the
     * caller's own transaction.
     */
    public function studentLimitRefusal(): ?string
    {
        $limit = $this->current()->studentLimit;

        if ($limit === null || $this->activeStudents() < $limit) {
            return null;
        }

        return trans_choice('{1}Your licence covers 1 student.|[0,*]Your licence covers :limit students.', $limit, [
            'limit' => number_format($limit),
        ]).' '.__(':contact to add more.', ['contact' => $this->contactLine()]);
    }

    /** "Contact Schoolopedia Support (98xxxxxxxx, help@…)" - whatever the licence names. */
    public function contactLine(): string
    {
        $support = $this->current()->support;
        $reach = implode(', ', array_filter([$support['phone'], $support['email']]));
        $name = $support['name'] ?: __('your ERP provider');

        return $reach === ''
            ? __('Contact :name', ['name' => $name])
            : __('Contact :name (:reach)', ['name' => $name, 'reach' => $reach]);
    }

    /**
     * A random id made once and kept, sent with every online check so the
     * admin can tell two copies of one licence apart.
     */
    public function instance(): string
    {
        return $this->instanceData()['instance'];
    }

    public function appVersion(): string
    {
        $file = base_path('VERSION');

        return File::exists($file) ? trim((string) File::get($file)) : 'unknown';
    }

    // ------------------------------------------------------------ deciding

    private function evaluate(): LicenseState
    {
        $today = $this->today();
        $fallbackSupport = $this->support([]);

        if (! $this->isConfigured()) {
            return new LicenseState(LicenseState::NOT_CONFIGURED, support: $fallbackSupport, today: $today);
        }

        if (! $this->middlewareInPlace()) {
            Log::warning('Licence middleware is missing from the web or api middleware group');

            return new LicenseState(LicenseState::UNVERIFIED, support: $fallbackSupport, today: $today);
        }

        if (! $this->isActivated()) {
            return new LicenseState(LicenseState::NOT_ACTIVATED, support: $fallbackSupport, today: $today);
        }

        $payload = $this->installedPayload();

        if ($payload === null) {
            $reason = match ($this->installedRefusal?->check) {
                LicenseFileRefusal::DOMAIN, LicenseFileRefusal::INSTALLATION => LicenseState::DOMAIN_MISMATCH,
                default => LicenseState::UNVERIFIED,
            };

            return new LicenseState($reason, support: $fallbackSupport, today: $today);
        }

        $validUntil = $this->parseDate($payload['valid_until'] ?? null);
        $issuedAt = is_string($payload['issued_at'] ?? null) ? $this->parseTime($payload['issued_at']) : null;
        // Always, for a file that verifies (which this one has).
        $online = true;
        $message = is_string($payload['message'] ?? null) && $payload['message'] !== '' ? $payload['message'] : null;

        // Not waiting for anybody to say so: the date is in the signed file,
        // and this machine can read a calendar.
        $reason = $validUntil === null || $validUntil->lessThan($today) ? LicenseState::EXPIRED : null;
        $remote = $this->remotePayload();

        if ($reason === null && $online) {
            $remoteStatus = strtoupper(is_string($remote['status'] ?? null) ? $remote['status'] : '');
            $confirmed = is_string($remote['issued_at'] ?? null) ? $this->parseTime($remote['issued_at']) : $issuedAt;

            if ($remote !== null && is_string($remote['message'] ?? null) && $remote['message'] !== '') {
                $message = $remote['message'];
            }

            $reason = match (true) {
                $remote !== null && $remoteStatus !== 'ACTIVE' => in_array($remoteStatus, [LicenseState::EXPIRED, LicenseState::BLOCKED, LicenseState::DOMAIN_MISMATCH, LicenseState::UNKNOWN_KEY], true)
                    ? $remoteStatus
                    : LicenseState::BLOCKED,
                $confirmed === null || $confirmed->lessThan(CarbonImmutable::now()->subHours(self::GRACE_HOURS)) => LicenseState::UNVERIFIED,
                default => null,
            };
        }

        [$modules, $catalogue] = $this->moduleList($payload, $remote);
        $limit = $payload['student_limit'] ?? null;

        return new LicenseState(
            reason: $reason,
            school: is_string($payload['school'] ?? null) ? $payload['school'] : null,
            validUntil: $validUntil,
            warnFrom: $this->parseDate($payload['warn_from'] ?? null),
            studentLimit: is_numeric($limit) ? (int) $limit : null,
            modules: is_array($modules) ? array_values(array_filter($modules, 'is_string')) : null,
            message: $message,
            support: $this->support(is_array($payload['support'] ?? null) ? $payload['support'] : []),
            issuedAt: $issuedAt,
            today: $today,
            licenceId: is_string($payload['licence_id'] ?? null) ? $payload['licence_id'] : null,
            onlineCheck: $online,
            catalogue: is_array($catalogue) ? array_values(array_filter($catalogue, 'is_string')) : null,
        );
    }

    /**
     * Which modules are on: the licence server's last signed answer when it
     * names them, else the uploaded file's list.
     *
     * So the License Admin switches a module on or off for one school without
     * a new file: the change arrives with the next online check (every
     * sign-in, now and then for people signed in, or Check now). The answer is
     * kept on disk (license-check.json), so while the server cannot be
     * reached the list it last sent still holds - a module switched off stays
     * off when the internet goes. Only before the first answer, and right
     * after a new file is uploaded (which drops the saved answer), does the
     * file's own list count.
     *
     * The catalogue travels with the list it explains: the answer's, or - from
     * a server that sends none - the file's.
     *
     * @param  array<string, mixed>  $payload  the installed file's
     * @param  array<string, mixed>|null  $remote  the saved answer, if trusted
     * @return array{0: ?list<string>, 1: ?list<string>} modules, catalogue
     */
    private function moduleList(array $payload, ?array $remote): array
    {
        $strings = fn (mixed $list): ?array => is_array($list) ? array_values(array_filter($list, 'is_string')) : null;

        $catalogue = $strings($payload['catalogue'] ?? null);

        if ($remote !== null && is_array($remote['modules'] ?? null)) {
            return [$strings($remote['modules']), $strings($remote['catalogue'] ?? null) ?? $catalogue];
        }

        return [$strings($payload['modules'] ?? null), $catalogue];
    }

    /**
     * The installed file's payload if it still passes inspection for this
     * host, once per request.
     *
     * @return array<string, mixed>|null
     */
    private function installedPayload(): ?array
    {
        if ($this->installed === null) {
            $path = $this->path(self::FILE);

            try {
                $this->installed = File::exists($path) ? $this->inspect((string) File::get($path)) : false;
            } catch (LicenseFileRefusal $refusal) {
                $this->installed = false;
                $this->installedRefusal = $refusal;
            }
        }

        return $this->installed === false ? null : $this->installed;
    }

    /**
     * The licence id of the stored file, if its signature holds - whatever
     * host it names. It decides which Access ID may sign in once a licence
     * exists, including after a move to a new domain.
     */
    private function storedLicenceId(): ?string
    {
        $path = $this->path(self::FILE);

        if (! File::exists($path)) {
            return null;
        }

        try {
            $id = $this->verifiedPayload((string) File::get($path))['licence_id'] ?? null;
        } catch (LicenseFileRefusal) {
            return null;
        }

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * The payload of a file in the licence format whose signature holds.
     *
     * @return array<string, mixed>
     *
     * @throws LicenseFileRefusal
     */
    private function verifiedPayload(string $contents): array
    {
        $envelope = strlen($contents) <= self::MAX_FILE_BYTES ? json_decode($contents, true) : null;

        if (! is_array($envelope) || ($envelope['format'] ?? null) !== self::FORMAT
            || ! is_string($envelope['payload'] ?? null) || ! is_string($envelope['signature'] ?? null)) {
            throw $this->notALicence();
        }

        $publicKey = $this->publicKey();

        if ($publicKey === null) {
            throw new LicenseFileRefusal(
                __('This installation cannot check licence files yet. Contact Schoolopedia.'),
                LicenseFileRefusal::NO_PUBLIC_KEY,
            );
        }

        $json = $this->verify($envelope, $publicKey);

        if ($json === null) {
            throw new LicenseFileRefusal(
                __('This licence file was not issued by Schoolopedia or has been changed: its signature does not match. Upload the file exactly as you received it.'),
                LicenseFileRefusal::SIGNATURE,
            );
        }

        $payload = json_decode($json, true);

        if (! is_array($payload)) {
            throw $this->notALicence();
        }

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    private function notALicence(): LicenseFileRefusal
    {
        return new LicenseFileRefusal(
            __('This is not a licence file for this ERP. Upload the .lic file you received from Schoolopedia.'),
            LicenseFileRefusal::FORMAT,
        );
    }

    /**
     * The JSON string the envelope carries, if its signature holds.
     *
     * @param  array<mixed>  $envelope
     */
    private function verify(array $envelope, string $publicKey): ?string
    {
        $json = is_string($envelope['payload'] ?? null) ? base64_decode($envelope['payload'], true) : false;
        $signature = is_string($envelope['signature'] ?? null) ? base64_decode($envelope['signature'], true) : false;

        if ($json === false || $signature === false || strlen($signature) !== 64) {
            return null;
        }

        $memo = hash('sha256', $publicKey.$signature.$json);

        if (! isset(self::$verified[$memo])) {
            try {
                self::$verified[$memo] = sodium_crypto_sign_verify_detached($signature, $json, $publicKey);
            } catch (Throwable) {
                self::$verified[$memo] = false;
            }
        }

        return self::$verified[$memo] ? $json : null;
    }

    /** PUBLIC_KEY - or, in a test that asked for it in code, the test's key. */
    private function publicKey(): ?string
    {
        $key = self::$testPublicKey ?? base64_decode(self::PUBLIC_KEY, true);

        return $key !== false && strlen($key) === 32 ? $key : null;
    }

    // ------------------------------------------------------------ asking

    /**
     * The licence server's last saved answer, only if its signature holds and
     * it is about the installed licence.
     *
     * @return array<string, mixed>|null
     */
    private function remotePayload(): ?array
    {
        $path = $this->path(self::REMOTE_FILE);

        if (! File::exists($path)) {
            return null;
        }

        $saved = json_decode((string) File::get($path), true);

        return is_array($saved) ? $this->openRemote($saved) : null;
    }

    /**
     * `{payload, signature}` from the licence server -> the payload, or null
     * when it is not signed by the admin or not about this licence (its
     * `key` - or `licence_id` - must be the installed file's licence id).
     *
     * @param  array<mixed>  $envelope
     * @return array<string, mixed>|null
     */
    private function openRemote(array $envelope): ?array
    {
        $publicKey = $this->publicKey();
        $licenceId = $this->installedPayload()['licence_id'] ?? null;

        if ($publicKey === null || ! is_string($licenceId) || $licenceId === '') {
            return null;
        }

        $json = $this->verify($envelope, $publicKey);
        $payload = $json === null ? null : json_decode($json, true);

        if (! is_array($payload) || (($payload['key'] ?? null) !== $licenceId && ($payload['licence_id'] ?? null) !== $licenceId)) {
            return null;
        }

        // The server echoes the domain it was asked about: an answer given
        // about another web address is not an answer about this one.
        if (is_string($payload['domain'] ?? null) && $payload['domain'] !== '' && ! hash_equals($this->host(), Host::normalise($payload['domain']))) {
            return null;
        }

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    /** Nothing trusted yet, or the admin asked to be asked again by now. */
    private function isDue(): bool
    {
        $retryAt = Cache::get(self::RETRY_AT);

        if (is_int($retryAt) && $retryAt > time()) {
            return false;
        }

        // The License Admin pinged: something in the answer has changed.
        if ($this->isMarkedDue()) {
            return true;
        }

        $payload = $this->remotePayload();
        $issued = is_string($payload['issued_at'] ?? null) ? $this->parseTime($payload['issued_at']) : null;

        if ($payload === null || $issued === null) {
            return true;
        }

        $after = is_numeric($payload['check_again_after'] ?? null) ? (int) $payload['check_again_after'] : 86400;

        // Never later than half the grace period: an admin that asks to be
        // asked in a week must not leave the school to run out of grace
        // before the question is put.
        $after = min(max(60, $after), intdiv(self::GRACE_HOURS * 3600, 2));

        return $issued->addSeconds($after)->lessThanOrEqualTo(CarbonImmutable::now());
    }

    /** One caller at a time; anybody else keeps the answer already saved. */
    private function refreshUnderLock(): bool
    {
        $lock = Cache::lock(self::LOCK, self::TIMEOUT_SECONDS + 10);

        if (! $lock->get()) {
            return false;
        }

        try {
            return $this->refresh();
        } finally {
            $lock->release();
        }
    }

    /**
     * The sign-in's call: waits for the lock no longer than the call's own
     * timeout (somebody else's check is then taken as no answer - the grace
     * period decides), and ignores the retry pause, since every sign-in asks.
     */
    private function refreshForLogin(): void
    {
        $timeout = self::TIMEOUT_SECONDS;
        $lock = Cache::lock(self::LOCK, $timeout + 10);

        try {
            if (! $lock->block($timeout)) {
                $this->called = false;

                return;
            }
        } catch (LockTimeoutException) {
            Log::warning('Licence check at sign-in skipped: another check held the lock');
            $this->called = false;

            return;
        }

        try {
            $this->refresh();
        } finally {
            $lock->release();
        }
    }

    /** The sentence a refused sign-in is given. */
    private function loginRefusalText(LicenseState $state): string
    {
        // No signed answer this time, and the last good one is too old.
        if ($state->reason === LicenseState::UNVERIFIED && $this->called === false) {
            return __('This school’s licence could not be verified. Please try again later or contact Schoolopedia.');
        }

        // The admin's own words for this school, when the server gave some.
        $remote = $this->remotePayload();
        $status = strtoupper(is_string($remote['status'] ?? null) ? $remote['status'] : '');

        if ($status !== '' && $status !== 'ACTIVE' && is_string($remote['message'] ?? null) && trim($remote['message']) !== '') {
            return trim($remote['message']);
        }

        $reach = implode(', ', array_filter([$state->support['phone'], $state->support['email']]));
        $name = $state->support['name'] ?: 'Schoolopedia';

        return $reach === ''
            ? __('This school’s licence is not active. Please contact :name.', ['name' => $name])
            : __('This school’s licence is not active. Please contact :name, :reach.', ['name' => $name, 'reach' => $reach]);
    }

    private function refresh(): bool
    {
        $this->called = false;
        $payload = $this->installedPayload() ?? [];
        $server = $this->serverUrl();

        if ($server === null) {
            return $this->failed(__('No licence server is set: the licence file names none.'));
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->asJson()
                ->post($server.'/api/license/check', [
                    'key' => $payload['licence_id'] ?? null,
                    'installation_code' => $this->installId(),
                    // The host of the request that triggered the check.
                    'domain' => $this->host(),
                    'app_version' => $this->appVersion(),
                    'students_count' => $this->studentsForReport(),
                    'instance' => $this->instance(),
                ]);

            $envelope = $response->json();

            // Any status: what counts is whether the body is signed by the
            // admin. An unsigned 500 page is a failure; a signed BLOCKED is
            // an answer.
            if (! is_array($envelope) || $this->openRemote($envelope) === null) {
                return $this->failed(__('The licence server answered, but not with a signed licence (HTTP :status).', ['status' => $response->status()]));
            }

            $path = $this->path(self::REMOTE_FILE);
            File::ensureDirectoryExists(dirname($path));
            File::put($path.'.tmp', (string) json_encode([
                'payload' => $envelope['payload'],
                'signature' => $envelope['signature'],
                'fetched_at' => now()->toIso8601String(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            File::move($path.'.tmp', $path);

            Cache::forget(self::LAST_ERROR);
            Cache::forget(self::RETRY_AT);
            Cache::forget(self::DUE_NOW);
            $this->called = true;

            return true;
        } catch (Throwable $e) {
            return $this->failed(__('The licence server could not be reached: :error', ['error' => $e->getMessage()]));
        }
    }

    private function failed(string $error): bool
    {
        Log::warning('Licence check failed', ['error' => $error]);
        Cache::put(self::LAST_ERROR, $error, now()->addDays(7));
        Cache::put(self::RETRY_AT, time() + self::RETRY_AFTER_SECONDS, now()->addDay());

        return false;
    }

    /** A failed count must not stop the check: the admin still needs to hear from us. */
    private function studentsForReport(): ?int
    {
        try {
            return $this->activeStudents();
        } catch (Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------ small parts

    /**
     * The instance id and the secret behind the install id, made once and
     * kept in `license-instance`. Never made again while a readable file is
     * there, or the key would change under the school's feet. A damaged file
     * is set aside (not overwritten) before a new one is made, so the old
     * secret can still be recovered by hand.
     *
     * @return array{instance: string, secret: string}
     */
    private function instanceData(): array
    {
        if ($this->instanceData !== null) {
            return $this->instanceData;
        }

        $path = $this->path(self::INSTANCE_FILE);

        if (($data = $this->readInstance($path)) !== null) {
            return $this->instanceData = $data;
        }

        File::ensureDirectoryExists(dirname($path));

        // Two first requests at once must not make two secrets: the second
        // waits for the first and reads what it wrote.
        $lock = fopen($path.'.lock', 'c');

        try {
            if ($lock !== false) {
                flock($lock, LOCK_EX);
            }

            if (($data = $this->readInstance($path)) !== null) {
                return $this->instanceData = $data;
            }

            if (File::exists($path)) {
                Log::error('Licence instance file is damaged; set aside and a new one made', ['path' => $path]);
                File::move($path, $path.'.damaged-'.time());
            }

            $data = ['instance' => bin2hex(random_bytes(16)), 'secret' => bin2hex(random_bytes(32))];

            File::put($path.'.tmp', (string) json_encode($data, JSON_PRETTY_PRINT));
            File::move($path.'.tmp', $path);

            return $this->instanceData = $data;
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** @return array{instance: string, secret: string}|null */
    private function readInstance(string $path): ?array
    {
        if (! File::exists($path)) {
            return null;
        }

        $data = json_decode((string) File::get($path), true);

        if (! is_array($data) || ! is_string($data['instance'] ?? null) || ! is_string($data['secret'] ?? null)
            || strlen($data['secret']) !== 64 || ! ctype_xdigit($data['secret'])) {
            return null;
        }

        return ['instance' => $data['instance'], 'secret' => $data['secret']];
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value, self::TIMEZONE) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    private function parseTime(string $value): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<mixed>  $given
     * @return array{name: ?string, phone: ?string, email: ?string}
     */
    private function support(array $given): array
    {
        $pick = fn (string $field) => is_string($given[$field] ?? null) && $given[$field] !== ''
            ? $given[$field]
            : (match ($field) {
                'name' => self::SUPPORT_NAME,
                'phone' => self::SUPPORT_PHONE,
                default => self::SUPPORT_EMAIL,
            } ?: null);

        return ['name' => $pick('name'), 'phone' => $pick('phone'), 'email' => $pick('email')];
    }

    private function path(string $file): string
    {
        return rtrim(self::$testStoragePath ?? storage_path('app/private'), '/\\').DIRECTORY_SEPARATOR.$file;
    }

    // ------------------------------------------------------------ test seam

    /**
     * Tests only: every request gets this state - by default an activated
     * licence with every module, no student limit and no end date - and
     * nothing is read, verified or asked online. Call it from the test
     * suite's own setUp; it lasts for the PHP process until fake(),
     * useKeysForTesting() or resetForTesting() is called again.
     *
     * A static call in PHP is the only way in: no environment variable, no
     * config value and nothing in a request reaches it, and it refuses to
     * run outside the command-line SAPI, so a web server never has it.
     */
    public static function fake(?LicenseState $state = null): void
    {
        self::resetForTesting();
        self::$fake = $state ?? new LicenseState(reason: null);
    }

    /**
     * Tests only: the real licence, verified for real - but with the test's
     * own Ed25519 public key (base64) in place of PUBLIC_KEY, or PUBLIC_KEY
     * itself when null, and the licence files in $storagePath. Same guard as
     * fake().
     */
    public static function useKeysForTesting(?string $publicKey, string $storagePath): void
    {
        self::resetForTesting();

        $raw = $publicKey === null ? null : base64_decode($publicKey, true);

        if ($raw === false || ($raw !== null && strlen($raw) !== 32)) {
            throw new InvalidArgumentException('The test public key must be 32 bytes, base64.');
        }

        self::$testPublicKey = $raw;
        self::$testStoragePath = $storagePath;
    }

    /** Tests only: back to the production licence (PUBLIC_KEY, storage/app/private). */
    public static function resetForTesting(): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('The licence test seam is for the test suite only.');
        }

        self::$fake = null;
        self::$testPublicKey = null;
        self::$testStoragePath = null;
    }
}
