<?php

namespace App\Support\Access;

use App\Models\AppointmentSetting;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\AppointmentService;
use App\Support\License\LicenseModules;
use Insidedigit\ErpLicence\License;
use Throwable;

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
 *
 * Then the person: a `user_abilities` row adds a page their role lacks or
 * takes away one it has (Staff -> Login access). Super admin is never
 * narrowed, and the always-on pages are never taken away.
 *
 * Last, the licence: a module the License Admin has switched off takes its
 * abilities out of the answer - for everybody, super admin included
 * (Support\License\LicenseModules). Only here, so the sidebar, every Gate,
 * #[Can], the routes' `can:`, a new Sanctum token and the dashboard all lose
 * the module together. forRole() is left as the school set it, so
 * Settings -> Permissions saves nothing it cannot see, and switching the
 * module back on restores everybody's pages as they were.
 */
class RoleAbilities
{
    /** @var array<int, list<string>> role id => abilities */
    private array $resolved = [];

    /** @var array<int, array<string, bool>> user id => ability => granted */
    private array $overrides = [];

    private bool $handlerRead = false;

    private ?int $handler = null;

    private bool $parentRoleRead = false;

    private ?Role $parentRole = null;

    /** @return list<string> */
    public function for(?User $user): array
    {
        return LicenseModules::strip($this->beforeLicence($user, asViewed: true), app(License::class)->current()->disabledModules());
    }

    /**
     * What the school gave this person, before the licence has its say -
     * what a phone token is minted with (AuthController, PhoneTokens). The
     * licence is applied to a token on every request instead (User::tokenCan),
     * so a module the License Admin switches on later reaches a phone that
     * is already signed in, with no new sign-in.
     *
     * @return list<string>
     */
    public function granted(?User $user): array
    {
        // Always the login's own (staff) abilities, whatever face the app is
        // showing: the token itself stays a staff token (ViewAs).
        return $this->beforeLicence($user, asViewed: false);
    }

    /**
     * @param  bool  $asViewed  read a member of staff in the app's Parent
     *                          view (ViewAs) as the parent role
     * @return list<string>
     */
    private function beforeLicence(?User $user, bool $asViewed): array
    {
        if ($asViewed && $user !== null && app(ViewAs::class)->isParent($user)) {
            // The parent role exactly as a parent's own login has it: never
            // the staff role, never this person's own ticks.
            $parent = $this->parentRole();

            if (! $parent) {
                return [];
            }

            // Staff only stays staff only in the Parent view, whatever the
            // role row's scope says (chat is the staff's).
            return AccountsAbilities::derive(array_values(array_filter(
                $this->fixedRules($parent, $this->forRole($parent)),
                fn (string $ability) => ! Abilities::isStaffOnly($ability),
            )));
        }

        $role = $user?->role;

        if (! $role) {
            return [];
        }

        $abilities = $this->forRole($role);

        if ($role->isSuperAdmin()) {
            return $abilities;
        }

        return AccountsAbilities::derive($this->narrowed($user, $role, $abilities));
    }

    /** The parent role, read once per request; null when it is missing. */
    private function parentRole(): ?Role
    {
        if (! $this->parentRoleRead) {
            $this->parentRole = Role::query()->where('code', 'parent')->first();
            $this->parentRoleRead = true;
        }

        return $this->parentRole;
    }

    /**
     * The role's abilities with the person's own ticks and the fixed rules
     * applied.
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    private function narrowed(User $user, Role $role, array $abilities): array
    {
        $overrides = $this->overridesFor($user);

        if ($overrides !== []) {
            $added = array_intersect(array_keys(array_filter($overrides)), Abilities::all());
            $taken = array_diff(array_keys(array_filter($overrides, fn (bool $granted) => ! $granted)), Abilities::ALWAYS);
            $abilities = array_values(array_unique([...array_diff($abilities, $taken), ...$added]));
        }

        // The member of staff named to check appointments has what the job
        // needs, for as long as they are named - nothing to tick or untick.
        if ($this->appointmentHandler() === $user->id) {
            $abilities = array_values(array_unique([...$abilities, ...AppointmentService::HANDLER_ABILITIES]));
        }

        return $this->fixedRules($role, $abilities);
    }

    /**
     * The rules no role edit and no tick can change.
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    private function fixedRules(Role $role, array $abilities): array
    {
        // System (owner, 2026-12-07): nine pages are super admin's alone - no
        // role edit and no person's tick gives them. Super admin returned above.
        // The rest of System is ticked on Permissions like any page.
        $superAdminOnly = array_merge(...array_map(
            fn (string $page) => [$page, ...array_map(fn (string $action) => PageActions::ability($page, $action), PageActions::of($page))],
            Abilities::SUPER_ADMIN_ONLY,
        ));
        $abilities = array_values(array_diff($abilities, $superAdminOnly));

        // Staff chat is staff only (Abilities::STAFF_ONLY): a parent's or a
        // student's login never holds it, whatever a role or a tick says.
        if (in_array($role->scope, ['parent', 'student'], true)) {
            $abilities = array_values(array_filter($abilities, fn (string $ability) => ! Abilities::isStaffOnly($ability)));
        }

        return $abilities;
    }

    /** Who the school named to check appointments; null for nobody. */
    private function appointmentHandler(): ?int
    {
        if ($this->handlerRead) {
            return $this->handler;
        }

        try {
            $id = AppointmentSetting::query()->value('handler_user_id');
        } catch (Throwable) {
            // Files uploaded before the update SQL: the column is not there yet.
            $id = null;
        }

        $this->handlerRead = true;

        return $this->handler = $id === null ? null : (int) $id;
    }

    /** @return array<string, bool> ability => granted, for one person */
    public function overridesFor(User $user): array
    {
        return $this->overrides[$user->id] ??= AccountsAbilities::upgradeOverrides(UserAbility::query()
            ->where('user_id', $user->id)
            ->pluck('granted', 'ability')
            ->map(fn ($granted) => (bool) $granted)
            ->all());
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
        //
        // Read once per role and remembered: every #[Can] on a button press
        // asks, and forget() clears it the moment anything changes.
        return $this->resolved[$role->id] ??= (function () use ($role) {
            $configured = Role::query()->whereKey($role->id)->value('abilities_configured_at') !== null;

            return array_values(array_unique([
                ...Abilities::ALWAYS,
                ...($configured
                    ? AccountsAbilities::upgrade(RoleAbility::query()->where('role_id', $role->id)->pluck('ability')->all())
                    : Abilities::defaults($role->code)),
            ]));
        })();
    }

    public function forget(): void
    {
        $this->resolved = [];
        $this->overrides = [];
        $this->handlerRead = false;
        $this->handler = null;
        $this->parentRoleRead = false;
        $this->parentRole = null;
    }
}
