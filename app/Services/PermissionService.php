<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\PhoneTokens;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Who may open which page (Settings → Permissions, M01-09).
 *
 * The one writer (G-3). Three rules live here and nowhere else:
 *
 *   - **super admin is not editable.** It always has everything, so however
 *     the other roles are set, somebody can always get back in;
 *   - **nobody takes Permissions away from their own role.** An admin who
 *     unticks it for Administrator would lose this page mid-click and could
 *     not put it back - another admin, or the super admin, has to;
 *   - **the dashboard is always on**, because every sign-in lands there.
 *
 * And one consequence worth knowing: when a role **loses** something, every
 * phone signed in with that role is signed out. An API token is minted with
 * the abilities its owner had at the time; without this, a teacher whose
 * access was withdrawn at 10:00 would keep it on their phone until they
 * happened to sign out.
 */
class PermissionService
{
    /** The page that hands out access. */
    public const MANAGE = 'settings.permissions';

    /** Changing permissions at all - without it the page opens read-only. */
    public const MANAGE_EDIT = 'settings.permissions:edit';

    public function __construct(
        private readonly RoleAbilities $registry,
        private readonly PhoneTokens $phones,
    ) {}

    /** @return list<string> what this role may do right now */
    public function abilitiesOf(Role $role): array
    {
        return $this->registry->forRole($role);
    }

    public function isEditable(Role $role): bool
    {
        return ! $role->isSuperAdmin();
    }

    /** Whether the role follows the shipped defaults, untouched by the school. */
    public function followsDefaults(Role $role): bool
    {
        return $role->abilities_configured_at === null;
    }

    public function set(Role $role, string $ability, bool $granted, ?User $actor = null): int
    {
        return $this->setMany($role, [$ability], $granted, $actor);
    }

    /**
     * Grant or withdraw several at once - a whole menu group.
     *
     * @param  list<string>  $abilities
     * @return int how many actually changed
     */
    public function setMany(Role $role, array $abilities, bool $granted, ?User $actor = null): int
    {
        $this->assertEditable($role);

        $known = Abilities::all();

        foreach ($abilities as $ability) {
            if (! in_array($ability, $known, true)) {
                throw new DomainRefusal(__('There is no page or action called :ability.', ['ability' => $ability]));
            }
        }

        // A parent's app screens are the parents' role's own (Abilities::PARENT_APP):
        // never given to another role. Taking them away is always allowed - a
        // staff role does not hold them, so it changes nothing ("everything but
        // X off" includes them).
        if ($granted && ! $role->isForParents() && array_intersect($abilities, Abilities::PARENT_APP) !== []) {
            throw new DomainRefusal(__('That is for the parents’ role only.'));
        }

        // And the other way round: staff chat is never a parent's.
        if ($granted && $role->isForParents() && array_filter($abilities, Abilities::isStaffOnly(...)) !== []) {
            throw new DomainRefusal(__('Chat is for staff only.'));
        }

        // System is handed out by super admin and whoever holds
        // Abilities::SYSTEM_GRANT - the principal by default (owner, 2026-12-07,
        // a tick since 2026-12-11). No actor (a migration, a test) is the school itself.
        if ($actor !== null && ! Abilities::managesSystem($actor) && array_filter($abilities, Abilities::isSystemTick(...)) !== []) {
            throw new DomainRefusal(__('Only somebody allowed to give System permissions can change System pages.'));
        }

        // Always-on pages are not a choice, so a request about them changes nothing.
        $abilities = array_values(array_diff(array_unique($abilities), Abilities::ALWAYS));

        $current = $this->registry->forRole($role);
        $next = $granted
            ? array_values(array_unique([...$current, ...$abilities]))
            : array_values(array_diff($current, $abilities));

        $this->assertNotLockingOut($role, $next, $actor);

        $added = array_diff($next, $current);
        $removed = array_diff($current, $next);

        if ($added === [] && $removed === []) {
            return 0;
        }

        // The first edit to a role writes its whole current set, defaults and
        // all - otherwise ticking one box would silently drop everything the
        // role had by default.
        DB::transaction(fn () => $this->store($role, $next));

        $this->registry->forget();

        // Taken away: those phones sign in again. Only given: they get it
        // where they are, without signing out (PhoneTokens).
        if ($removed !== []) {
            $this->signOutPhones($role);
        } else {
            $this->phones->refresh($role->users()->pluck('id'));
        }

        return count($added) + count($removed);
    }

    /** Back to what the application ships with for this role. */
    public function reset(Role $role, ?User $actor = null): void
    {
        $this->assertEditable($role);

        $current = $this->registry->forRole($role);
        $defaults = array_values(array_unique([...Abilities::ALWAYS, ...Abilities::defaults($role->code)]));

        $this->assertNotLockingOut($role, $defaults, $actor);

        DB::transaction(function () use ($role) {
            RoleAbility::query()->where('role_id', $role->id)->delete();
            $role->forceFill(['abilities_configured_at' => null])->save();
        });

        $this->registry->forget();

        if (array_diff($current, $defaults) !== []) {
            $this->signOutPhones($role);
        } elseif (array_diff($defaults, $current) !== []) {
            $this->phones->refresh($role->users()->pluck('id'));
        }
    }

    /** People who sign in with this role - who a change reaches. */
    public function holders(Role $role): int
    {
        return $role->users()->count();
    }

    /** @param  list<string>  $abilities */
    private function store(Role $role, array $abilities): void
    {
        RoleAbility::query()->where('role_id', $role->id)->delete();

        $now = now();
        $rows = array_map(
            fn (string $ability) => ['role_id' => $role->id, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now],
            array_values(array_diff($abilities, Abilities::ALWAYS)),
        );

        if ($rows !== []) {
            RoleAbility::query()->insert($rows);
        }

        $role->forceFill(['abilities_configured_at' => $now])->save();
    }

    private function assertEditable(Role $role): void
    {
        if (! $this->isEditable($role)) {
            throw new DomainRefusal(__('Super admin always has everything, so the school can never be locked out of its own installation.'));
        }
    }

    /** @param  list<string>  $next */
    private function assertNotLockingOut(Role $role, array $next, ?User $actor): void
    {
        if ($actor && $actor->role_id === $role->id && (! in_array(self::MANAGE, $next, true) || ! in_array(self::MANAGE_EDIT, $next, true))) {
            throw new DomainRefusal(__('You cannot take Permissions away from your own role — you would lock yourself out of this page. Another admin or the super admin can.'));
        }
    }

    private function signOutPhones(Role $role): void
    {
        PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn('tokenable_id', $role->users()->pluck('id'))
            ->delete();
    }
}
