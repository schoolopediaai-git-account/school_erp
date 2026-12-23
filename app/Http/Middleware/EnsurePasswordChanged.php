<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A login still on the shared first password (config/erp.php,
 * users.must_change_password) does one thing before anything else: chooses
 * its own password.
 *
 * - Website: every page behind a login sends them to "Choose a new password"
 *   (password.change-first). Signing out still works.
 * - Phone app: every endpoint answers 403 with the code
 *   `password_change_required`, except who-am-I, signing out and the
 *   password endpoint itself, so the app can show its own "new password"
 *   screen and send it.
 *
 * The flag clears itself the moment the password changes to anything else
 * (User::booted), whichever page or endpoint changed it.
 */
class EnsurePasswordChanged
{
    /** Website pages a held login may still open. */
    private const WEB_OPEN = ['password.change-first', 'password.change-first.update', 'logout'];

    /** API addresses (after /api/v1/) a held token may still call. */
    private const API_OPEN = ['auth/login', 'auth/me', 'auth/logout', 'auth/logout/all', 'me/password', 'me/profile', 'sign-in', 'sign-in/logo'];

    public function handle(Request $request, Closure $next): Response
    {
        return $request->is('api/*') ? $this->api($request, $next) : $this->web($request, $next);
    }

    private function web(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();
        $route = $request->route();

        if (! $user instanceof User || ! $user->mustChangePassword() || $route === null
            || in_array($route->getName(), self::WEB_OPEN, true)
            || ! in_array('auth', $route->gatherMiddleware(), true)) {
            return $next($request);
        }

        // A button press on a page already open: "page expired" makes the
        // browser reload, and the reload lands on the new-password page.
        if ($request->hasHeader('X-Livewire')) {
            abort(419);
        }

        return redirect()->route('password.change-first');
    }

    private function api(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $uri = $route ? preg_replace('#^api/v1/?#', '', $route->uri()) : '';

        if (in_array($uri, self::API_OPEN, true)) {
            return $next($request);
        }

        // The token's owner, resolved the way auth:sanctum resolves it; no
        // token at all is auth:sanctum's to refuse, not this.
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof User || ! $user->mustChangePassword()) {
            return $next($request);
        }

        return response()->json([
            'message' => __('Choose a new password first. This login still has the password the school gave it.'),
            'code' => 'password_change_required',
        ], 403);
    }
}
