<?php

namespace Insidedigit\ErpLicence\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Insidedigit\ErpLicence\License;
use Symfony\Component\HttpFoundation\Response;

/**
 * The website runs only while the licence allows it on this web address.
 *
 * On the whole `web` group - signed in or not, the sign-in page and the
 * public admission form included - a licence that is not active sends every
 * address to the one public page, /licence. Nothing else works, because the
 * point is that nothing else works: a menu that hid a few entries would
 * leave the school running on addresses it had bookmarked. A Livewire call
 * from a page that was already open is refused with 419, so the browser
 * reloads and lands on /licence too.
 *
 * Let through regardless: the /licence pages themselves (`licence.*`), the
 * health check and the static files a page draws with.
 *
 * Put on the group by the package's service provider, not by
 * bootstrap/app.php, so taking a line out there does not switch it off.
 */
class EnforceLicense
{
    public function __construct(private readonly License $license) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Every request asks afresh, for its own host: the answer may have
        // changed since the last one on this process.
        $this->license->useRequest($request);

        if (self::exempt($request)) {
            return $next($request);
        }

        $state = $this->license->current();

        if (! $state->isAllowed()) {
            return self::refuse($request);
        }

        // A module that is off takes its public pages with it (config
        // license.module_routes) - as if the school never had them.
        foreach ((array) config('license.module_routes', []) as $module => $patterns) {
            if (! $state->hasModule((string) $module) && $request->routeIs(...(array) $patterns)) {
                abort(404);
            }
        }

        return $next($request);
    }

    /** What stays reachable while the licence is not active. */
    public static function exempt(Request $request): bool
    {
        return $request->routeIs('licence.*')
            || $request->is('up', 'favicon.ico', 'build/*', 'livewire/livewire.js', 'livewire/livewire.min.js', 'livewire/livewire.min.js.map');
    }

    /** The refusal for a web request: to /licence, or a reload for Livewire. */
    public static function refuse(Request $request): Response
    {
        if ($request->hasHeader('X-Livewire')) {
            abort(419);
        }

        return redirect()->route('licence.show');
    }
}
