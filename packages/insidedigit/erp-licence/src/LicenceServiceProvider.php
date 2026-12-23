<?php

namespace Insidedigit\ErpLicence;

use Illuminate\Auth\Events\Validated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Insidedigit\ErpLicence\Console\LicenseCheck;
use Insidedigit\ErpLicence\Console\LicenseCode;
use Insidedigit\ErpLicence\Console\LicenseInstall;
use Insidedigit\ErpLicence\Console\LicenseStatus;
use Insidedigit\ErpLicence\Http\Middleware\EnforceLicense;
use Insidedigit\ErpLicence\Http\Middleware\EnforceLicenseApi;
use Laravel\Sanctum\Sanctum;

/**
 * Switches the licence on for the whole application by itself - discovered
 * by Composer (extra.laravel.providers), not listed anywhere in the app.
 *
 * It binds the licence service, puts its own middleware on the `web` and
 * `api` groups, and registers /licence, its views and the `license:*`
 * commands. Nothing in bootstrap/app.php or routes/ has to mention it, so
 * deleting a line there does not switch the licence off.
 *
 * Two further guards, for a middleware taken off after all:
 *   - License::middlewareInPlace() - with the middleware missing from either
 *     group the licence is UNVERIFIED;
 *   - on every matched route, if the route's own middleware list does not
 *     carry the licence check (removed from the group, or skipped with
 *     withoutMiddleware), the refusal is given here instead.
 *
 * And the licence is asked about on every sign-in (License::checkAtLogin),
 * from here too, so no login screen of the application can skip it:
 *   - website: on the guard's Validated event - the password is right and
 *     the session is not made yet - refused as a validation error on the
 *     login field;
 *   - app: when an API token (Sanctum) is about to be created - refused
 *     with the API's 402 license_inactive.
 * The licence administrator's access sign-in on /licence uses neither, so
 * it keeps working while the licence does not.
 */
class LicenceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/license.php', 'license');

        // Verified once per request: the middleware, the menu, every Gate
        // and the banner all ask.
        $this->app->singleton(License::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'erp-licence');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        if ($this->app->runningInConsole()) {
            $this->commands([LicenseCode::class, LicenseInstall::class, LicenseStatus::class, LicenseCheck::class]);
        }

        // Resolving the kernel runs the application's own middleware
        // configuration first (bootstrap/app.php), so these land on top of
        // it rather than being overwritten by it.
        $kernel = $this->app->make(HttpKernel::class);

        if ($kernel instanceof Kernel) {
            // After the session, so /licence knows its licence administrator.
            $kernel->appendMiddlewareToGroup('web', EnforceLicense::class);
            // Before anything else on the API, sign-in included.
            $kernel->prependMiddlewareToGroup('api', EnforceLicenseApi::class);
            // Before `auth`: a signed-out visitor to /dashboard is told about
            // the licence, not sent to a sign-in that cannot work.
            $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, EnforceLicense::class);
        }

        // The Access code is a secret: never flashed back into the form.
        $dontFlash = function ($handler): void {
            if (is_object($handler) && method_exists($handler, 'dontFlash')) {
                $handler->dontFlash(['access_code']);
            }
        };

        $this->app->resolved(ExceptionHandler::class)
            ? $dontFlash($this->app->make(ExceptionHandler::class))
            : $this->app->afterResolving(ExceptionHandler::class, $dontFlash);

        RateLimiter::for('erp-licence-sign-in', fn (Request $request) => Limit::perMinute(5)
            ->by('erp-licence-sign-in|'.$request->ip())
            ->response(fn () => back()
                ->withErrors(['access' => __('Too many attempts. Wait a minute, then try again.')])
                ->onlyInput('access_id')));

        Event::listen(RouteMatched::class, function (RouteMatched $event): void {
            $this->guardRoute($event);
        });

        Event::listen(Validated::class, function (): void {
            $refusal = $this->app->make(License::class)->checkAtLogin();

            if ($refusal !== null) {
                throw ValidationException::withMessages([(string) config('license.login_field', 'email') => $refusal]);
            }
        });

        // After every provider has booted: the application may have swapped
        // in its own token model (Sanctum::usePersonalAccessTokenModel).
        $this->app->booted(function (): void {
            if (! class_exists(Sanctum::class)) {
                return;
            }

            /** @var class-string<Model> $model */
            $model = Sanctum::$personalAccessTokenModel;

            $model::creating(function (): void {
                $license = $this->app->make(License::class);
                $refusal = $license->checkAtLogin();

                if ($refusal !== null) {
                    throw LicenseRefusal::signIn($license->current(), $refusal);
                }
            });
        });
    }

    /**
     * Every routed request: answer for its host, and refuse here if the
     * route would otherwise run without the licence check.
     */
    private function guardRoute(RouteMatched $event): void
    {
        $license = $this->app->make(License::class);
        $license->useRequest($event->request);

        $middleware = $this->app->make(Router::class)->gatherRouteMiddleware($event->route);

        if (in_array(EnforceLicense::class, $middleware, true) || in_array(EnforceLicenseApi::class, $middleware, true)) {
            return;
        }

        if (EnforceLicense::exempt($event->request) || $license->current()->isAllowed()) {
            return;
        }

        // The API's refusal is the exception itself, so the application's
        // API renderer gives it the usual envelope (and its own render()
        // does, without one).
        if ($event->request->is('api/*')) {
            throw LicenseRefusal::inactive($license->current());
        }

        throw new HttpResponseException(EnforceLicense::refuse($event->request));
    }
}
