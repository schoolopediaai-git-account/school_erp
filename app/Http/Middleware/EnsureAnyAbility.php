<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * `can:` for a page that opens with any one of several abilities - Manage
 * E-library is for elibrary.manage (class subjects) or elibrary.general
 * (general subjects). Used as EnsureAnyAbility::class.':a,b'.
 */
class EnsureAnyAbility
{
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        abort_unless($request->user() !== null && Gate::forUser($request->user())->any($abilities), 403);

        return $next($request);
    }
}
