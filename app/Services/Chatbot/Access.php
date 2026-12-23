<?php

namespace App\Services\Chatbot;

use App\Models\Role;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\PageActions;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\License\LicenseModules;
use App\Support\Navigation\Menu;
use Insidedigit\ErpLicence\License;

/**
 * The permission questions the chatbot asks, answered the way every screen
 * answers them: Abilities::allows - the same list the Gates, the routes'
 * `can:` and #[Can] read, so a page a person cannot open is never an answer
 * the bot gives them, nor a suggestion.
 */
final class Access
{
    /** @var list<Role>|null the roles that sign in, read once */
    private ?array $roles = null;

    public function allows(?User $user, ?string $ability): bool
    {
        return $ability === null || $ability === '' || Abilities::allows($user, $ability);
    }

    /** @param  list<string>  $abilities */
    public function allowsAny(?User $user, array $abilities): bool
    {
        foreach ($abilities as $ability) {
            if ($this->allows($user, $ability)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What Settings -> Permissions calls an ability: "Parents", or
     * "Students — Edit" for a page action.
     */
    public function label(string $ability): string
    {
        $page = PageActions::pageOf($ability);
        $name = null;

        foreach (Menu::sections() as $items) {
            foreach ($items as $item) {
                if ($item['ability'] === $page) {
                    $name = $item['permission'] ?? $item['label'];

                    break 2;
                }
            }
        }

        $name ??= $page;

        if (! PageActions::isAction($ability)) {
            return $name;
        }

        $action = explode(':', $ability, 2)[1];

        return $name.' — '.(in_array($action, PageActions::ALL, true) ? PageActions::actionLabel($ability) : ucfirst($action));
    }

    /**
     * Whether this login is a parent's: a parent reads parent help articles
     * only, and staff ones never. A parent-role login not yet linked to a
     * family is a parent too - the same test ChatbotService::isParent makes,
     * so it never gets staff articles either.
     */
    public function isParent(?User $user): bool
    {
        return $user?->role?->scope === 'parent' || app(ParentScope::class)->isParent($user);
    }

    /**
     * The roles that hold this ability, by display name - for "this step is
     * done by Accountant, Admin". Read the way every screen reads a role
     * (RoleAbilities::forRole: the school's own choice once it has made one,
     * else the shipped defaults), over the roles that sign in and are not
     * removed. Super admin is left out: it holds everything, so naming it
     * says nothing. An ability whose module the licence switched off is
     * nobody's.
     *
     * @return list<string>
     */
    public function rolesWith(string $ability): array
    {
        if ($ability === '' || LicenseModules::isOff($ability, app(License::class)->current()->disabledModules())) {
            return [];
        }

        $resolver = app(RoleAbilities::class);
        $names = [];

        // One query per answer: an article's every blocked step asks.
        $this->roles ??= Role::query()->signsIn()->ordered()->get()->all();

        foreach ($this->roles as $role) {
            if (! $role->isSuperAdmin() && in_array($ability, $resolver->forRole($role), true)) {
                $names[] = (string) $role->name;
            }
        }

        return array_values(array_unique($names));
    }
}
