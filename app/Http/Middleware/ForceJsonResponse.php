<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Everything under /api/v1 answers in JSON, whatever the client asked for.
 *
 * Without this, a request that forgets `Accept: application/json` - which is
 * every first attempt from curl, Postman and a half-written mobile client -
 * gets Laravel's HTML error page for a 401 or a 422, and the developer on the
 * other end sees a wall of markup instead of the sentence telling them what
 * they got wrong.
 */
class ForceJsonResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
