<?php

namespace App\Http\Middleware;

use App\Services\LoginControlService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a website session whose login has since been blocked or kept off the
 * website, or that the office signed out (Staff -> Login access).
 * LoginControlService deletes the stored sessions too; this is what makes it
 * true on the very next click whatever the session store is, and for a
 * "remember me" cookie as well.
 */
class EnsureLoginAllowed
{
    public function handle(Request $request, Closure $next): Response
    {
        $sessionId = $request->hasSession() ? $request->session()->getId() : null;

        // Signed out from Login access: this browser's session was ended,
        // even if a page still loading at that moment wrote it back.
        if ($sessionId !== null && LoginControlService::sessionEnded($sessionId)) {
            LoginControlService::forgetEndedSession($sessionId);

            return $this->signOut($request, __('You have been signed out by the school office. Sign in again to carry on.'));
        }

        $user = Auth::guard('web')->user();

        if ($user && ! $user->canUseWeb()) {
            return $this->signOut($request, $user->isBlocked()
                ? __('This login has been blocked. Ask the school office.')
                : __('This login is for the phone app only. Ask the school office if you need the School ERP.'));
        }

        return $next($request);
    }

    private function signOut(Request $request, string $message): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // A button press on a Livewire page, or the open page's check
        // (session-watch.js): a 401 sends the browser straight to the
        // sign-in page, which shows why.
        if ($request->hasHeader('X-Livewire') || $request->expectsJson()) {
            $request->session()->flash('errors', (new ViewErrorBag)->put('default', new MessageBag(['email' => $message])));

            return response()->json(['signed_in' => false, 'message' => $message], 401);
        }

        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
