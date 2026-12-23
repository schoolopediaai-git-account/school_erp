<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Role;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\AppCatalogue;
use App\Support\Access\PageActions;
use Illuminate\Support\Facades\Gate;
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
     * Which half of the list: 'web' (the School ERP) or 'app' (the mobile
     * app, in the app's own order). The same ticks either way (AppCatalogue).
     */
    #[Url(as: 'for')]
    public string $for = 'web';

    /**
     * Bumped after every attempt, refused or not, so each box is redrawn from
     * the server's answer. A refused click has already flipped the box in the
     * browser; without a fresh key it would stay flipped and lie.
     */
    public int $version = 0;

    public function mount(): void
    {
        $this->for = $this->for === 'app' ? 'app' : 'web';

        if (! $this->roleId || ! Role::query()->signsIn()->whereKey($this->roleId)->exists()) {
            $this->roleId = Role::query()->signsIn()->where('code', 'teacher')->value('id')
                ?? Role::query()->signsIn()->ordered()->value('id');
        }
    }

    #[Can('settings.permissions:edit')]
    public function toggle(string $ability, PermissionService $permissions): void
    {
        $role = $this->role();
        $held = $permissions->abilitiesOf($role);
        $granting = ! in_array($ability, $held, true);

        // Add, Edit or Delete on a page the role cannot open means nothing.
        if ($granting && PageActions::isAction($ability) && ! in_array(PageActions::pageOf($ability), $held, true)) {
            $this->toastError(__('Tick :page first, so they can open it.', ['page' => self::labelOf(PageActions::pageOf($ability))]));
            $this->version++;

            return;
        }

        $this->attempt(function () use ($permissions, $role, $ability, $granting) {
            $permissions->set($role, $ability, $granting, auth()->user());

            // Taking a page away takes what it let them change with it.
            if (! $granting && ! PageActions::isAction($ability)) {
                $permissions->setMany($role, PageActions::forPages([$ability]), false, auth()->user());
            }

            $this->toast($granting
                ? __(':role can now use :page.', ['role' => $role->name, 'page' => self::labelOf($ability)])
                : __(':role can no longer use :page.', ['role' => $role->name, 'page' => self::labelOf($ability)]));
        });
    }

    /** Tick or untick a whole menu group. */
    #[Can('settings.permissions:edit')]
    public function setGroup(string $group, bool $on, PermissionService $permissions): void
    {
        $this->setRows($group, $this->catalogue()[$group] ?? [], $on, $permissions);
    }

    /**
     * Tick or untick every group one accordion panel holds - "Dashboard"
     * carries the dashboard's boxes ("Dashboard · fees", …) as sub-groups.
     */
    #[Can('settings.permissions:edit')]
    public function setPanel(string $panel, bool $on, PermissionService $permissions): void
    {
        $rows = collect($this->catalogue())
            ->filter(fn (array $rows, string $heading) => str_starts_with($heading, $panel.' · '))
            ->flatten(1)
            ->all();

        $this->setRows($panel, $rows, $on, $permissions);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function setRows(string $group, array $rows, bool $on, PermissionService $permissions): void
    {
        $role = $this->role();
        // Each page with its Add, Edit and Delete.
        $abilities = collect($rows)
            ->reject(fn (array $row) => $row['locked'])
            ->flatMap(fn (array $row) => [$row['ability'], ...array_column($row['actions'], 'ability')])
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

    #[Can('settings.permissions:edit')]
    public function resetRole(PermissionService $permissions): void
    {
        $role = $this->role();

        $this->attempt(function () use ($permissions, $role) {
            $permissions->reset($role, auth()->user());
            $this->toast(__(':role is back the way it came.', ['role' => $role->name]));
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

    public function showHalf(string $for): void
    {
        $this->for = $for === 'app' ? 'app' : 'web';
    }

    /**
     * The ticks this role is offered on the half shown: the parent app's own
     * box only on the parents' role, so nobody ticks "Fees of my children"
     * for a teacher.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function catalogue(): array
    {
        return self::half($this->role(), $this->for);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function half(Role $role, string $view): array
    {
        $all = Abilities::forViewer(Abilities::catalogue($role->isForParents()), auth()->user());

        return $view === 'app' ? AppCatalogue::app($all, $role->isForParents()) : AppCatalogue::web($all);
    }

    private function role(): Role
    {
        return Role::query()->signsIn()->findOrFail($this->roleId);
    }

    private static function labelOf(string $ability): string
    {
        if (PageActions::isAction($ability)) {
            return self::labelOf(PageActions::pageOf($ability)).' · '.PageActions::actionLabel($ability);
        }

        return collect(Abilities::catalogue())->flatten(1)->firstWhere('ability', $ability)['label'] ?? $ability;
    }

    #[Layout('components.layouts.app')]
    public function render(PermissionService $permissions)
    {
        $roles = Role::query()->signsIn()->ordered()->withCount('users')->get();
        $role = $roles->firstWhere('id', $this->roleId);
        // System ticks: super admin and the principal only (owner, 2026-12-07).
        $catalogue = $role ? self::half($role, $this->for) : [];
        $granted = $role ? $permissions->abilitiesOf($role) : [];
        // Super admin's list is fixed; everybody else's is changed only by
        // somebody who holds Edit here - without it the page is read-only.
        $roleEditable = $role !== null && $permissions->isEditable($role);
        // Counted over both halves, each tick once.
        $choosable = collect($role ? [...array_values(self::half($role, 'web')), ...array_values(self::half($role, 'app'))] : [])
            ->flatten(1)->reject(fn (array $row) => $row['locked'])
            ->flatMap(fn (array $row) => [$row['ability'], ...array_column($row['actions'], 'ability')])
            ->unique();

        return view('livewire.settings.permissions', [
            'roles' => $roles,
            'role' => $role,
            'catalogue' => $catalogue,
            'granted' => $granted,
            'grantedCount' => $choosable->intersect($granted)->count(),
            'choosableCount' => $choosable->count(),
            'roleEditable' => $roleEditable,
            'editable' => $roleEditable && Gate::allows('settings.permissions:edit'),
            'followsDefaults' => $role ? $permissions->followsDefaults($role) : true,
            'ownRole' => $role !== null && auth()->user()?->role_id === $role->id,
            'appTitle' => $role ? AppCatalogue::title($role->isForParents()) : '',
        ])->title(__('Permissions'));
    }
}
