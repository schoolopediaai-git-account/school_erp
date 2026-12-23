<?php

namespace App\Http\Middleware;

use App\Support\Access\ViewAs;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the app's `X-View` header for the signed-in login (Support\Access\
 * ViewAs). On the token routes only, after auth:sanctum, so the user is
 * known; cleared once the response has gone.
 */
class ApplyViewAs
{
    public function __construct(private readonly ViewAs $viewAs) {}

    public function handle(Request $request, Closure $next): Response
    {
        $header = $request->header(ViewAs::HEADER);
        $this->viewAs->apply($request->user(), is_string($header) ? strtolower(trim($header)) : null);

        return $next($request);
    }

    /** After the response has gone - a streamed PDF included. */
    public function terminate(Request $request, Response $response): void
    {
        $this->viewAs->clear();
    }
}
