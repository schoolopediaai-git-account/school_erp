<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Role;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Settings → Permissions: which pages each role may open (M01-09).
 *
 * One role at a time rather than a grid of every role against every page -
 * eighteen roles across thirty-odd pages is a table nobody reads correctly, and
 * none of it fits a phone. The question somebody arrives with is "what can a
 * teacher open?", so that is what the page asks first.
 *
 * Thin by ADR-002. The lists come from the sidebar's own definition
 * (Support\Navigation\Menu) through Support\Access\Abilities, and every rule -
 * super admin fixed, nobody locks themselves out, the dashboard always on - is
 * PermissionService's. The route's `can:settings.permissions` guards the page
 * and, through Livewire, every click on it.
 */
class Permissions extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'role')]
    public ?int $roleId = null;

    /**
     * Bumped after every attempt, refused or not, so each box is redrawn from
     * the server's answer. A refused click has already flipped the box in the
     * browser; without a fresh key it would stay flipped and lie.
     */
    public int $version = 0;

    public function mount(): void
    {
        if (! $this->roleId || ! Role::query()->forStaff()->whereKey($this->roleId)->exists()) {
            $this->roleId = Role::query()->forStaff()->where('code', 'teacher')->value('id')
                ?? Role::query()->forStaff()->ordered()->value('id');
        }
    }

    public function toggle(string $ability, PermissionService $permissions): void
    {
        $role = $this->role();
        $granting = ! in_array($ability, $permissions->abilitiesOf($role), true);

        $this->attempt(function () use ($permissions, $role, $ability, $granting) {
            $permissions->set($role, $ability, $granting, auth()->user());

            $this->toast($granting
                ? __(':role can now use :page.', ['role' => $role->name, 'page' => self::labelOf($ability)])
                : __(':role can no longer use :page.', ['role' => $role->name, 'page' => self::labelOf($ability)]));
        });
    }

    /** Tick or untick a whole menu group. */
    public function setGroup(string $group, bool $on, PermissionService $permissions): void
    {
        $role = $this->role();
        $abilities = collect(Abilities::catalogue()[$group] ?? [])
            ->reject(fn (array $row) => $row['locked'])
            ->pluck('ability')
            ->all();

        $this->attempt(function () use ($permissions, $role, $abilities, $on, $group) {
            $changed = $permissions->setMany($role, $abilities, $on, auth()->user());

            $changed
                ? $this->toast($on
                    ? __(':role can now use everything under :group.', ['role' => $role->name, 'group' => $group])
                    : __(':role can no longer use anything under :group.', ['role' => $role->name, 'group' => $group]))
                : $this->toastInfo(__('Nothing to change.'));
        });
    }

    public function resetRole(PermissionService $permissions): void
    {
        $role = $this->role();

        $this->attempt(function () use ($permissions, $role) {
            $permissions->reset($role, auth()->user());
            $this->toast(__(':role is back to the defaults.', ['role' => $role->name]));
        });
    }

    /** The one try/catch on this screen, around every service call. */
    private function attempt(callable $work): void
    {
        try {
            $work();
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());
        }

        $this->version++;
    }

    private function role(): Role
    {
        return Role::query()->forStaff()->findOrFail($this->roleId);
    }

    private static function labelOf(string $ability): string
    {
        return collect(Abilities::catalogue())->flatten(1)->firstWhere('ability', $ability)['label'] ?? $ability;
    }

    #[Layout('components.layouts.app')]
    public function render(PermissionService $permissions)
    {
        $roles = Role::query()->forStaff()->ordered()->withCount('users')->get();
        $role = $roles->firstWhere('id', $this->roleId);
        $catalogue = Abilities::catalogue();
        $granted = $role ? $permissions->abilitiesOf($role) : [];
        $choosable = collect($catalogue)->flatten(1)->reject(fn (array $row) => $row['locked'])->pluck('ability');

        return view('livewire.settings.permissions', [
            'roles' => $roles,
            'role' => $role,
            'catalogue' => $catalogue,
            'granted' => $granted,
            'grantedCount' => $choosable->intersect($granted)->count(),
            'choosableCount' => $choosable->count(),
            'editable' => $role ? $permissions->isEditable($role) : false,
            'followsDefaults' => $role ? $permissions->followsDefaults($role) : true,
            'ownRole' => $role !== null && auth()->user()?->role_id === $role->id,
        ])->title(__('Permissions'));
    }
}
