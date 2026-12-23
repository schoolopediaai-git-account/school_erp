<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Screens authenticate against Laravel's own session guard - HttpOnly cookie
 * plus CSRF (ADR-003). Sanctum personal access tokens are for /api/v1 only.
 *
 * Login is deliberately plain Blade and a form POST, not Livewire: there is no
 * component state here, so Livewire would only add attack surface (7.2).
 */
class LoginController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /**
     * An open page asks every few seconds whether it is still signed in
     * (session-watch.js), so a person the office signs out lands on the
     * sign-in page at once. EnsureLoginAllowed answers for a session the
     * office ended; this answers for one simply gone.
     */
    public function check(): JsonResponse
    {
        return Auth::guard('web')->check()
            ? response()->json(['signed_in' => true])
            : response()->json(['signed_in' => false], 401);
    }
}
