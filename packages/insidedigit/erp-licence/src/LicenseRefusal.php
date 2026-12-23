<?php

namespace Insidedigit\ErpLicence;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The licence said no, over /api/v1.
 *
 * About the whole installation, not one request - nothing else on the API
 * will work either - so it carries its own status and a stable `code` the
 * app switches on to draw its "licence" screen instead of an error toast:
 *
 *   402 license_inactive  details {reason, support {name, phone, email}}
 *   403 module_disabled   details {module}
 *
 * The application's API exception renderer puts it in the usual envelope.
 * render() is the same envelope for an application that has none, so the
 * refusal is never a stack trace.
 */
class LicenseRefusal extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $kind,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function inactive(LicenseState $state): self
    {
        return new self(
            $state->apiMessage(),
            402,
            'license_inactive',
            ['reason' => $state->reason, 'support' => $state->support],
        );
    }

    /**
     * A sign-in on the app refused by the check made at sign-in
     * (License::checkAtLogin): the same 402 as every other refusal, with the
     * sign-in's own sentence.
     */
    public static function signIn(LicenseState $state, string $sentence): self
    {
        return new self(
            $sentence,
            402,
            'license_inactive',
            ['reason' => $state->reason ?? LicenseState::UNVERIFIED, 'support' => $state->support],
        );
    }

    public static function moduleDisabled(string $module): self
    {
        return new self(
            $module === 'mobile_app'
                ? __('The mobile app is not part of this school’s licence.')
                : __('This part of the ERP is not part of this school’s licence.'),
            403,
            'module_disabled',
            ['module' => $module],
        );
    }

    public function render(): JsonResponse
    {
        return new JsonResponse([
            'message' => $this->getMessage(),
            'code' => $this->kind,
            'details' => $this->details,
        ], $this->status);
    }
}
