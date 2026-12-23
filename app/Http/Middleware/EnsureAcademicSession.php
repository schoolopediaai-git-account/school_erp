<?php

namespace App\Http\Middleware;

use App\Models\AcademicSession;
use App\Support\Context\SchoolContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * A brand-new install has no academic session: the licence file made the
 * school and its super admin, and nothing else. Students, attendance, exams
 * and fees all work within a session, so until one exists the person who
 * can add it is sent to Settings -> Academic sessions, with the reason,
 * instead of landing on pages that are empty for a reason they cannot see.
 *
 * Only a page opened in the browser (GET, asking for HTML, behind `auth`;
 * not a Livewire update, a logo or a file), only for
 * someone with `settings.sessions`, and never away from Settings itself -
 * the school profile, classes and lists can be set up first. Everyone else
 * carries on as before.
 */
class EnsureAcademicSession
{
    public function __construct(private readonly SchoolContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        // A page, not a logo, a file or a Livewire round trip.
        if (! $request->isMethod('GET') || $request->hasHeader('X-Livewire')
            || ! str_contains((string) $request->header('Accept'), 'text/html')) {
            return $next($request);
        }

        $user = Auth::guard('web')->user();
        $route = $request->route();
        $name = $route?->getName() ?? '';

        if ($user === null || $route === null || ! in_array('auth', $route->gatherMiddleware(), true)
            || str_starts_with($name, 'settings.')) {
            return $next($request);
        }

        // The context first (already resolved for most pages); asked afresh
        // only when it has none, in case it was resolved before one was added.
        if ($this->context->session() !== null || AcademicSession::query()->exists()
            || ! Gate::forUser($user)->allows('settings.sessions')) {
            return $next($request);
        }

        return redirect()->route('settings.sessions');
    }
}
