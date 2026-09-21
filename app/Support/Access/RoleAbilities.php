<?php

namespace App\Support\Access;

use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\User;

/**
 * The live answer to "what may this role do", read once per role per request.
 *
 * The sidebar alone asks the question some thirty times a page - once for
 * every entry - so each role is resolved once and remembered. PermissionService
 * calls `forget()` after a change, so the very next question in the same
 * request already has the new answer.
 *
 * The rule, in order:
 *
 *   1. super admin has everything, always - never read from the database, so
 *      no edit can lock a school out of its own installation;
 *   2. a role the school has edited has exactly its `role_abilities` rows,
 *      even when that is none;
 *   3. a role nobody has edited follows the shipped defaults;
 *
 * and every role, whichever of those applies, can open the dashboard.
 */
class RoleAbilities
{
    /** @var array<int, list<string>> role id => abilities */
    private array $resolved = [];

    /** @return list<string> */
    public function for(?User $user): array
    {
        $role = $user?->role;

        return $role ? $this->forRole($role) : [];
    }

    /** @return list<string> */
    public function forRole(Role $role): array
    {
        if ($role->isSuperAdmin()) {
            return Abilities::all();
        }

        // Whether the school has edited this role is read from the row, not
        // from the Role instance handed in. That instance is usually the
        // signed-in user's cached `role` relation, loaded before this request
        // changed anything - so an admin editing their own role would get the
        // old answer in the very response that saved the new one.
        $configured = Role::query()->whereKey($role->id)->value('abilities_configured_at') !== null;

        return $this->resolved[$role->id] ??= array_values(array_unique([
            ...Abilities::ALWAYS,
            ...($configured
                ? RoleAbility::query()->where('role_id', $role->id)->pluck('ability')->all()
                : Abilities::defaults($role->code)),
        ]));
    }

    public function forget(): void
    {
        $this->resolved = [];
    }
}
