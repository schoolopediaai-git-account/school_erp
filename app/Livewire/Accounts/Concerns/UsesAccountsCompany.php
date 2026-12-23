<?php

namespace App\Livewire\Accounts\Concerns;

use App\Support\Accounts\CompanyAccess;
use App\Support\Context\AccountsContext;
use Livewire\Livewire;

/**
 * Every Accounts screen reads and writes the books of the company the user
 * has open (accounts multi-company contract §3). Livewire boots this on the
 * first render and on every update request, which carries no route
 * middleware.
 *
 * A user who may open none of the school's companies (CompanyAccess): the
 * first render goes on - the layout shows a refusal panel in place of the
 * page - but every later action answers 403.
 */
trait UsesAccountsCompany
{
    public function bootUsesAccountsCompany(): void
    {
        app(AccountsContext::class)->followUser();

        if (Livewire::isLivewireRequest() && CompanyAccess::refused()) {
            abort(403, CompanyAccess::message());
        }
    }
}
