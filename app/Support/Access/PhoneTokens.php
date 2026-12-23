<?php

namespace App\Support\Access;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Brings the abilities on phones already signed in up to date.
 *
 * A token is minted with what the person could do at sign-in (ADR-003). When
 * the admin or principal **gives** a page on Settings -> Permissions or a
 * person's Login access, the phone should not have to sign out to get it: the
 * token's list is rewritten here, and the app picks the new menu up from
 * /auth/me. A page **taken away** still signs those phones out
 * (PermissionService, LoginControlService) - that part is unchanged.
 *
 * A token holds what the school gave the person, before the licence
 * (Abilities::granted): the licence is applied per request by
 * User::tokenCan. Tokens minted before 1.25.1 were minted with the licence
 * already applied, so a module that was off then was missing from them for
 * good; the update marks those with LICENCE_STRIPPED and renew() rewrites
 * each one the first time it is used.
 */
class PhoneTokens
{
    /**
     * Not an ability: the mark the 1.25.1 update puts on every token minted
     * before it (migration 2026_11_16_100000_mark_licence_stripped_tokens).
     */
    public const LICENCE_STRIPPED = 'licence:stripped';

    public function __construct(private readonly RoleAbilities $registry) {}

    /**
     * A marked token, rewritten to what the person holds now (before the
     * licence) - the same list a fresh sign-in would mint. The mark goes with
     * it, so this happens once per token.
     */
    public function renew(PersonalAccessToken $token, User $user): void
    {
        $token->forceFill(['abilities' => $this->registry->granted($user)])->save();
    }

    /** @param  iterable<int>  $userIds */
    public function refresh(iterable $userIds): void
    {
        $this->registry->forget();

        $morph = (new User)->getMorphClass();
        $withTokens = PersonalAccessToken::query()
            ->where('tokenable_type', $morph)
            ->whereIn('tokenable_id', collect($userIds)->all())
            ->distinct()
            ->pluck('tokenable_id');

        User::query()->with('role')->whereIn('id', $withTokens)->each(function (User $user) use ($morph) {
            PersonalAccessToken::query()
                ->where('tokenable_type', $morph)
                ->where('tokenable_id', $user->id)
                ->update(['abilities' => json_encode($this->registry->granted($user))]);
        });
    }
}
