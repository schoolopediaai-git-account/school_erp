<?php

use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\RememberLook;
use App\Support\Api\ApiExceptionRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // Versioned from day one (PROJECT_PLAN.md 7.4): a breaking change is
        // /api/v2, never a quiet edit here, or every mobile build in every
        // parent's pocket breaks at once.
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            ForceJsonResponse::class,
        ]);

        // The sign-in page shows the look last used on this browser.
        $middleware->web(append: [
            RememberLook::class,
        ]);

        // Sanctum's own ability checks, for tokens issued with a narrower
        // grant than the account holds (ADR-003, ADR-004).
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // One place turns a failure into a response for /api/v1 - see the
        // renderer for why this is not a try/catch in every controller.
        $exceptions->render(ApiExceptionRenderer::render(...));
    })->create();
