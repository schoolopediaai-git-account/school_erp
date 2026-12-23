<?php

namespace App\Http\Middleware;

use App\Support\Accounts\CompanyAccess;
use App\Support\Context\AccountsContext;
use Closure;
use Illuminate\Http\Request;
use Livewire\Component;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `accounts.company`, on every routes/accounts*.php route: an Accounts
 * page, PDF or print reads the books of the company the signed-in user has
 * open (AccountsContext::followUser), not the default company.
 *
 * A user who may open none of the school's companies (CompanyAccess): a
 * screen still loads - the layout shows a refusal panel in place of it -
 * while a PDF, print or export answers 403. Companies setup itself is not
 * one company's books, so it is never refused here.
 */
class FollowAccountsCompany
{
    public function handle(Request $request, Closure $next): Response
    {
        app(AccountsContext::class)->followUser();

        if (! $request->routeIs('accounts.companies') && CompanyAccess::refused()) {
            $controller = $request->route()?->getControllerClass();

            if (! is_string($controller) || ! is_subclass_of($controller, Component::class)) {
                abort(403, CompanyAccess::message());
            }
        }

        return $next($request);
    }
}
