<?php

namespace App\Http\Middleware;

use App\Support\License\LicenseModules;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseRefusal;
use Symfony\Component\HttpFoundation\Response;

/**
 * An /api/v1 group whose licence module is switched off answers
 * `403 module_disabled` with details.module - before the token's ability is
 * looked at, so a phone signed in while the module was on is told the whole
 * of it is shut rather than `missing_ability`.
 *
 * Used as `EnsureLicensedModule::class.':elibrary.view'`: the ability names
 * the module through LicenseModules::MAP. The group code wins over its
 * sub-module's (smart_class before smart_elibrary), so the app is told the
 * outermost switch that is off.
 *
 * The E-library API (docs/design/smart-class-elibrary-plan.md 3.1, 10B).
 */
class EnsureLicensedModule
{
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $disabled = array_values(array_unique([...app(License::class)->current()->disabledModules(), ...LicenseModules::withdrawn()]));

        if (LicenseModules::isOff($ability, $disabled)) {
            throw LicenseRefusal::moduleDisabled(self::moduleFor($ability, $disabled));
        }

        return $next($request);
    }

    /** @param  list<string>  $disabled */
    private static function moduleFor(string $ability, array $disabled): string
    {
        foreach (LicenseModules::MAP as $code => $patterns) {
            if (in_array($code, $disabled, true) && Str::is($patterns, $ability)) {
                return $code;
            }
        }

        return $disabled[0];
    }
}
