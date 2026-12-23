<?php

namespace App\Support\Accounts;

use App\Models\User;
use App\Support\Context\AccountsContext;

/**
 * Whether the signed-in user may read the books Accounts has open for them
 * (multi-company plan §5.6, contract §9 "followUser()").
 *
 * AccountsContext::followUser() falls back to the default company when the
 * user may open none of the school's companies (a school with two companies
 * and nobody has ticked one for them). Such a user must see a refusal, not
 * the default company's books: the Accounts layout shows a panel in place of
 * the page, Livewire actions and PDFs / exports answer 403.
 */
final class CompanyAccess
{
    /** True when Accounts must refuse this user: they may open none of the companies. */
    public static function refused(?User $user = null): bool
    {
        $user ??= auth()->user();
        if (! $user instanceof User) {
            return false;
        }

        $context = app(AccountsContext::class);
        if (! $context->isFollowingUser()) {
            return false;
        }

        $id = $context->companyIdOrNull();

        return $id !== null && ! $context->canAccess($id, $user);
    }

    public static function message(): string
    {
        return __('You have not been given any of the school’s accounts companies, so Accounts cannot show you any books. Ask the admin to tick a company for you on your login page.');
    }
}
