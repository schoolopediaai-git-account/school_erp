<?php

use App\Http\Middleware\CollectScreenText;
use App\Http\Middleware\DrainQueueAfterResponse;
use App\Http\Middleware\EnsureAcademicSession;
use App\Http\Middleware\EnsureLoginAllowed;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\FollowAccountsCompany;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\RememberLook;
use App\Http\Middleware\RunDailyTasksAfterResponse;
use App\Support\Api\ApiExceptionRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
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
        // The licence is not configured here: the insidedigit/erp-licence
        // package puts its own middleware on the web and api groups
        // (LicenceServiceProvider), so no line in this file switches it off.
        $middleware->api(prepend: [
            ForceJsonResponse::class,
        ], append: [
            // A token whose login is still on the shared first password may
            // only change it (403 password_change_required).
            EnsurePasswordChanged::class,
            // No cron on the live host: an app call starts the day's tasks
            // too (web-scheduler-plan.md). Before the drain, which works them.
            RunDailyTasksAfterResponse::class,
            // The same after-response queue run as the website's: a push
            // queued by an app call (a parent's leave note) goes out once
            // the phone has its answer, not at the next web page.
            DrainQueueAfterResponse::class,
        ]);

        // The sign-in page shows the look last used on this browser.
        $middleware->web(append: [
            // The pencil: note every string a page says, from its first line.
            CollectScreenText::class,
            RememberLook::class,
            // A login blocked or kept off the website is signed out on its next click.
            EnsureLoginAllowed::class,
            // A login still on the shared first password chooses its own first.
            EnsurePasswordChanged::class,
            // A brand-new install has no academic session yet: the super admin
            // is sent to Settings -> Academic sessions to add one first.
            EnsureAcademicSession::class,
            // No cron on the school's host either: once a page has gone out,
            // queue any daily task whose time has come (fees:assign...).
            // Listed before the drain, so the same request works it.
            RunDailyTasksAfterResponse::class,
            // No worker on the school's host: once a page has gone to the
            // browser, the same request works the queue for a few seconds.
            DrainQueueAfterResponse::class,
        ]);

        // The Owner Portal posts its one-click sign-in from its own page, so
        // it cannot carry our CSRF token; the signed single-use token is the
        // proof instead (OwnerSsoController).
        $middleware->validateCsrfTokens(except: [
            'sso/owner',
        ]);

        // Sanctum's own ability checks, for tokens issued with a narrower
        // grant than the account holds (ADR-003, ADR-004).
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            // Accounts pages follow the company the user has open.
            'accounts.company' => FollowAccountsCompany::class,
        ]);

        // Before route-model binding: a voucher or donation in the URL is
        // looked up in the company the user has open, not the default one -
        // or a print of company B's voucher is a 404 for B's own accountant.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: FollowAccountsCompany::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // One place turns a failure into a response for /api/v1 - see the
        // renderer for why this is not a try/catch in every controller.
        $exceptions->render(ApiExceptionRenderer::render(...));

        // A book zip batch bigger than PHP's post_max_size is dropped before
        // any route runs (ValidatePostSize, 413). The browser uploader shows
        // a 422 `message` in its centred modal, so say it in those words
        // (docs/design/elibrary-flipbook-plan.md 14.3).
        $exceptions->render(function (PostTooLargeException $e, Request $request) {
            if (! $request->is('smart-class/elibrary/manage/books', 'smart-class/elibrary/manage/books/*')) {
                return null;
            }

            $message = __('This batch was too big for the server, so no pages arrived. Send fewer pages at once, or make the pages smaller.');

            return response()->json(['message' => $message, 'errors' => ['pages' => [$message]]], 422);
        });
    })->create();
