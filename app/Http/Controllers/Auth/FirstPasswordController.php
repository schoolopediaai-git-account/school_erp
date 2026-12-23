<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\FirstPasswordRequest;
use App\Models\User;
use App\Services\FirstPasswordService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Choose a new password": where EnsurePasswordChanged holds a login that is
 * still on the shared first password. Plain Blade and a form POST, like the
 * sign-in page - there is no component state here (PROJECT_PLAN 7.2).
 */
class FirstPasswordController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        $user = $this->user($request);

        if (! $user->mustChangePassword()) {
            return redirect()->route('dashboard');
        }

        return view('auth.first-password', ['user' => $user]);
    }

    public function update(FirstPasswordRequest $request, FirstPasswordService $passwords): RedirectResponse
    {
        try {
            $passwords->choose($this->user($request), (string) $request->string('password'), $request->session()->getId());
        } catch (DomainRefusal $e) {
            return redirect()->route('dashboard');
        }

        // A new password is a new sign-in: a fresh session id.
        $request->session()->regenerate(true);

        return redirect()->route('dashboard')->with('status', __('Your new password is saved. Use it from now on.'));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
