<?php

namespace App\Support\Api;

use App\Exceptions\DomainRefusal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Insidedigit\ErpLicence\LicenseRefusal;
use InvalidArgumentException;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Every /api/v1 failure, in one shape, from one place.
 *
 * **Why this is not a try/catch in each controller.** A try/catch per action
 * is the same five lines copied into every endpoint, and it is wrong in three
 * ways: it is forgotten on the endpoint written in a hurry, so that one
 * returns a stack trace; it catches what the developer thought of and nothing
 * else, so a null dereference still escapes as HTML; and it puts a second
 * opinion about status codes next to every action, so /students says 400 and
 * /staff says 422 for the same kind of refusal. Laravel already routes every
 * uncaught exception through one handler - this is that handler, and the
 * controllers stay as thin as the Livewire components beside them (ADR-002).
 *
 * The envelope never changes:
 *
 *     {
 *       "message": "There is no Casual leave left.",   // for a person to read
 *       "code":    "domain_refusal",                   // for code to branch on
 *       "errors":  { "from_date": ["..."] },           // only when per-field
 *       "details": { "reason": "EXPIRED", ... }        // only on a licence refusal
 *     }
 *
 * `message` is always present and always a sentence. `code` is stable across
 * versions - a mobile client may switch on it, never on the wording, because
 * the wording is translated. `errors` appears only when the failure belongs
 * to named inputs, and is the shape Laravel validation already produces, so a
 * client has one parser for both.
 */
class ApiExceptionRenderer
{
    /**
     * Returns null for anything that is not an API request, which leaves the
     * screens' own error pages exactly as they were.
     */
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        [$status, $code, $message, $errors] = self::classify($e);

        return response()->json(array_filter([
            'message' => $message,
            'code' => $code,
            'errors' => $errors ?: null,
            // What a client needs to act on a refusal that is not about a
            // field - the licence's reason and whom to call.
            'details' => $e instanceof LicenseRefusal && $e->details !== [] ? $e->details : null,
            // Only ever in local development, and never for a client to read:
            // production must not describe its own internals to the network.
            'debug' => $status === 500 && config('app.debug') ? [
                'exception' => $e::class,
                'at' => basename($e->getFile()).':'.$e->getLine(),
            ] : null,
        ], fn ($value) => $value !== null), $status);
    }

    /**
     * @return array{0: int, 1: string, 2: string, 3: array<string, list<string>>}
     */
    private static function classify(Throwable $e): array
    {
        /*
         | Laravel turns some exceptions into HTTP ones **before** any render
         | callback runs - an AuthorizationException becomes an
         | AccessDeniedHttpException, a ModelNotFoundException becomes a
         | NotFoundHttpException - and keeps the original as the previous.
         |
         | Without looking through that wrapper, every one of those lands in
         | the generic HttpExceptionInterface arm below and is reported as
         | "http_error" with the framework's own wording. That is exactly what
         | happened the first time this shipped: a token missing an ability
         | came back as {"code":"http_error","message":"Invalid ability
         | provided."} - which reads like the client sent something malformed,
         | and names nothing it could fix.
         */
        if ($e instanceof HttpExceptionInterface && ($original = $e->getPrevious()) !== null) {
            return self::classify($original);
        }

        return match (true) {
            // The rule of the school said no. Well-formed, allowed, refused -
            // and the message was written for the person to read.
            $e instanceof DomainRefusal => [
                422,
                $e->kind,
                $e->getMessage(),
                $e->field ? [$e->field => [$e->getMessage()]] : [],
            ],

            // The installation's licence, not this request: 402 while it is
            // not active, 403 for a module it does not include.
            $e instanceof LicenseRefusal => [
                $e->status, $e->kind, $e->getMessage(), [],
            ],

            $e instanceof ValidationException => [
                422,
                'validation_failed',
                __('The details sent are not valid.'),
                $e->errors(),
            ],

            // A status code this app sends on purpose, so the caller can tell
            // a bad value apart from a bad rule.
            $e instanceof InvalidArgumentException => [
                422, 'invalid_argument', $e->getMessage(), [],
            ],

            $e instanceof AuthenticationException => [
                401, 'unauthenticated', __('Sign in to continue.'), [],
            ],

            // A token that was not granted this. Sanctum's own wording is
            // "Invalid ability provided", which reads like the client sent a
            // malformed request rather than that it is not allowed - and it
            // names nothing a developer can act on.
            $e instanceof MissingAbilityException => [
                403,
                'missing_ability',
                __('This token may not do that. It needs: :abilities.', [
                    'abilities' => implode(', ', $e->abilities()),
                ]),
                [],
            ],

            $e instanceof AuthorizationException => [
                403, 'forbidden', $e->getMessage() ?: __('You may not do that.'), [],
            ],

            // Route model binding failing is a missing record, not a bug: a
            // mobile client asking for a student who has left must be told so.
            $e instanceof ModelNotFoundException => [
                404, 'not_found', __('That record does not exist.'), [],
            ],

            $e instanceof NotFoundHttpException => [
                404, 'not_found', __('There is nothing at that address.'), [],
            ],

            $e instanceof MethodNotAllowedHttpException => [
                405, 'method_not_allowed', __('That address does not answer to this method.'), [],
            ],

            $e instanceof TooManyRequestsHttpException => [
                429, 'too_many_requests', __('Too many requests. Wait a moment and try again.'), [],
            ],

            // Any other HTTP exception keeps its own status - 413 on an upload
            // that is too big, 503 while the app is down for maintenance.
            $e instanceof HttpExceptionInterface => [
                $e->getStatusCode(),
                'http_error',
                $e->getMessage() ?: __('The request could not be completed.'),
                [],
            ],

            // Everything else is a bug. It is logged in full by the framework;
            // the caller is told only that it broke, because a stack trace on
            // the wire is how a database name reaches a stranger.
            default => [
                500, 'server_error', __('Something went wrong at our end.'), [],
            ],
        };
    }
}
