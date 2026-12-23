<?php

namespace Insidedigit\ErpLicence;

use Carbon\CarbonImmutable;

/**
 * What the licence says right now, for this web address - one answer, read
 * once per request by the middleware, the menu, the banner and the student
 * limit alike.
 *
 * Built only by License, from the uploaded licence file whose signature has
 * just been checked, and the licence server's last signed answer. A state that lets the school in exists only because
 * the admin signed it for this host and this installation.
 *
 * `reason` is null exactly when the school is allowed in. Otherwise it is
 * one of the codes below - the licence server's own status, or one this
 * installation decides for itself.
 */
final class LicenseState
{
    /**
     * Every module code the License Admin may send, in the admin's order.
     * What each one switches off is the application's business
     * (App\Support\License\LicenseModules).
     */
    public const MODULES = [
        'students', 'attendance', 'timetable', 'academics', 'exams', 'fees', 'homework',
        'notices', 'admissions', 'id_cards', 'certificates', 'reports', 'staff', 'leave', 'mobile_app',
        'library', 'inventory', 'front_desk', 'accounts', 'payroll', 'chatbot', 'staff_chat',
        'smart_class', 'smart_elibrary', 'smart_games', 'smart_quiz', 'gallery',
    ];

    /**
     * Paid add-ons: on only when the licence names them. Unlike every other
     * code, one of these that the licence's catalogue does not know about is
     * OFF, not on - so an ERP updated before the licence server knows the
     * code, or a school whose licence file predates it, does not get the
     * add-on for free.
     */
    public const OPT_IN_MODULES = [
        'smart_class', 'smart_elibrary', 'smart_games', 'smart_quiz', 'gallery',
    ];

    /**
     * Sub-modules and the main module each needs: a sub-module is off while
     * its main module is off, whatever the licence says about the
     * sub-module itself - so the Licence page, the menu and the API all show
     * E-library, Games and Quiz off together with Smart class. The licence
     * server drops such a sub-module from its list too; this keeps the ERP
     * right with an answer or file that still carries one.
     */
    public const MODULE_PARENTS = [
        'smart_elibrary' => 'smart_class',
        'smart_games' => 'smart_class',
        'smart_quiz' => 'smart_class',
    ];

    /**
     * The codes every licence file knew before files carried their own
     * "catalogue". A code a file does not know about was not on sale when it
     * was issued, so it stays on until a newer file says otherwise.
     */
    public const FIRST_MODULES = [
        'students', 'attendance', 'timetable', 'academics', 'exams', 'fees', 'homework',
        'notices', 'admissions', 'id_cards', 'certificates', 'reports', 'staff', 'leave', 'mobile_app',
    ];

    public const EXPIRED = 'EXPIRED';

    public const BLOCKED = 'BLOCKED';

    /** The saved file is for another web address or another installation. */
    public const DOMAIN_MISMATCH = 'DOMAIN_MISMATCH';

    public const UNKNOWN_KEY = 'UNKNOWN_KEY';

    /**
     * The saved licence file no longer verifies, the licence middleware has
     * been taken off the web or API group, or the licence server has not
     * confirmed the licence within the grace period.
     */
    public const UNVERIFIED = 'UNVERIFIED';

    /** An enforcing install without the licence public key: nothing can be checked. */
    public const NOT_CONFIGURED = 'NOT_CONFIGURED';

    /** No licence file has been uploaded on this installation yet. */
    public const NOT_ACTIVATED = 'NOT_ACTIVATED';

    /**
     * @param  list<string>|null  $modules  null: every module
     * @param  list<string>|null  $catalogue  the codes the licence was issued knowing; null: FIRST_MODULES
     * @param  array{name: ?string, phone: ?string, email: ?string}  $support
     */
    public function __construct(
        public readonly ?string $reason,
        public readonly ?string $school = null,
        public readonly ?CarbonImmutable $validUntil = null,
        public readonly ?CarbonImmutable $warnFrom = null,
        public readonly ?int $studentLimit = null,
        public readonly ?array $modules = null,
        public readonly ?string $message = null,
        public readonly array $support = ['name' => null, 'phone' => null, 'email' => null],
        public readonly ?CarbonImmutable $issuedAt = null,
        public readonly ?CarbonImmutable $today = null,
        public readonly ?string $licenceId = null,
        public readonly bool $onlineCheck = false,
        public readonly ?array $catalogue = null,
    ) {}

    public function isAllowed(): bool
    {
        return $this->reason === null;
    }

    /** Whole days until the last valid day; 0 on the day itself. Null with no date. */
    public function daysLeft(): ?int
    {
        if ($this->validUntil === null || $this->today === null) {
            return null;
        }

        return max(0, (int) $this->today->diffInDays($this->validUntil, false));
    }

    /** From warn_from until the end, while still allowed: the banner's cue. */
    public function isWarning(): bool
    {
        return $this->isAllowed()
            && $this->warnFrom !== null
            && $this->today !== null
            && $this->today->greaterThanOrEqualTo($this->warnFrom);
    }

    /**
     * Whether a module is on. A licence that does not list modules at all
     * has every module (only the test fake does that - the licence server
     * always sends the list); an empty list has none of the modules it knew
     * of. A module newer than the licence (not in its catalogue) is on -
     * except an OPT_IN_MODULES code, which is on only when the list names it.
     * A sub-module (MODULE_PARENTS) is off whenever its main module is off.
     */
    public function hasModule(string $code): bool
    {
        if (isset(self::MODULE_PARENTS[$code]) && ! $this->hasModule(self::MODULE_PARENTS[$code])) {
            return false;
        }

        if ($this->modules === null || in_array($code, $this->modules, true)) {
            return true;
        }

        if (in_array($code, self::OPT_IN_MODULES, true)) {
            return false;
        }

        return ! in_array($code, $this->catalogue ?? self::FIRST_MODULES, true);
    }

    /** @return list<string> the codes switched off, from MODULES */
    public function disabledModules(): array
    {
        return array_values(array_filter(self::MODULES, fn (string $code) => ! $this->hasModule($code)));
    }

    /**
     * What the mobile app is told, on /auth/me and /dashboard, for its own
     * "licence ending" banner. Only ever sent while the licence is allowed -
     * otherwise the request never got this far (402 license_inactive).
     *
     * @return array{valid_until: ?string, days_left: ?int, warning: bool}
     */
    public function forApp(): array
    {
        return [
            'valid_until' => $this->validUntil?->toDateString(),
            'days_left' => $this->daysLeft(),
            'warning' => $this->isWarning(),
        ];
    }

    /**
     * One plain sentence about the licence, for the public /licence page and
     * Settings -> Licence. Names no school and no web address: the page is
     * shown to anybody who opens the address.
     */
    public function reasonText(): string
    {
        return match ($this->reason) {
            null => $this->validUntil
                ? __('This ERP’s licence is active until :date.', ['date' => $this->validUntil->format('d/m/Y')])
                : __('This ERP’s licence is active.'),
            // The date only when it is the reason - the licence server can
            // end a licence before the date written in the file.
            self::EXPIRED => $this->validUntil && $this->today && $this->validUntil->lessThan($this->today)
                ? __('This ERP’s licence ended on :date.', ['date' => $this->validUntil->format('d/m/Y')])
                : __('This ERP’s licence has ended.'),
            self::BLOCKED => __('This ERP’s licence has been suspended.'),
            self::UNVERIFIED => __('This ERP’s licence could not be confirmed on this web address.'),
            default => __('This ERP is not active on this web address yet.'),
        };
    }

    /**
     * The 402 message for the mobile app: what is wrong, and that only the
     * school can put it right - on its website, where /licence is.
     */
    public function apiMessage(): string
    {
        return match ($this->reason) {
            self::EXPIRED => __('This school’s ERP licence has ended. The school must renew it on its website before the app can be used.'),
            self::BLOCKED => __('This school’s ERP licence has been suspended. The school must contact its ERP provider.'),
            default => __('This school’s ERP is not active. The school must activate it on its website before the app can be used.'),
        };
    }
}
