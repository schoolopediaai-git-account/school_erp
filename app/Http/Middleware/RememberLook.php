<?php

namespace App\Http\Middleware;

use App\Services\AppearanceService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the signed-in person's look (theme, sizes, light or dark) in a cookie
 * on this browser, so the sign-in page wears the same look as the panel they
 * just left (owner, 2026-09-14).
 *
 * Runs after the request, so a look saved or toggled during it is the one
 * kept. Signing out leaves the cookie where it is - that is the point.
 */
class RememberLook
{
    /** Five years, in minutes. */
    private const LIFETIME = 60 * 24 * 365 * 5;

    public function __construct(private readonly AppearanceService $look) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();

        if ($user === null) {
            return $response;
        }

        $value = json_encode($this->look->remembered($user));

        if ($request->cookie(AppearanceService::DEVICE_COOKIE) !== $value) {
            Cookie::queue(AppearanceService::DEVICE_COOKIE, $value, self::LIFETIME);
        }

        return $response;
    }
}
