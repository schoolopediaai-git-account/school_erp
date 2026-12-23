<?php

namespace Insidedigit\ErpLicence\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseRefusal;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/v1 runs only while the licence allows it on this web address - every
 * route, sign-in and the sign-in screen included, so a phone cannot be the
 * way round a licence that is not active.
 *
 * Two refusals, each a stable `code` the app switches on (LicenseRefusal):
 *
 *   - 402 `license_inactive` while the licence is not active;
 *   - 403 `module_disabled` when the licence does not include `mobile_app`.
 *
 * Prepended to the `api` group by the package's service provider.
 */
class EnforceLicenseApi
{
    public function __construct(private readonly License $license) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->license->useRequest($request);
        $state = $this->license->current();

        if (! $state->isAllowed()) {
            throw LicenseRefusal::inactive($state);
        }

        if (! $state->hasModule('mobile_app')) {
            throw LicenseRefusal::moduleDisabled('mobile_app');
        }

        return $next($request);
    }
}
