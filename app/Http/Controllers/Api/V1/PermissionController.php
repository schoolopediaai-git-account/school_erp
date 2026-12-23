<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use Illuminate\Http\JsonResponse;

/**
 * Who may do what, read (M01-09).
 *
 * **Read-only on purpose**, like the notice board. Deciding what a whole role
 * may open is a considered act done at a desk on Settings → Permissions, and a
 * phone that could hand out access is a phone that will. What one person may do
 * is already on `/auth/me` as `abilities`; this is the office's view of every
 * role at once.
 */
class PermissionController extends Controller
{
    public function index(PermissionService $permissions): JsonResponse
    {
        return response()->json([
            'data' => [
                // Staff roles only, so never the parents' own box.
                'catalogue' => collect(Abilities::catalogue(false))
                    ->map(fn (array $items, string $group) => ['group' => $group, 'items' => $items])
                    ->values(),
                'roles' => Role::query()->forStaff()->ordered()->get()
                    ->map(fn (Role $role) => [
                        'id' => $role->id,
                        'code' => $role->code,
                        'name' => $role->name,
                        'editable' => $permissions->isEditable($role),
                        'follows_defaults' => $permissions->followsDefaults($role),
                        'abilities' => $permissions->abilitiesOf($role),
                    ])
                    ->values(),
            ],
        ]);
    }
}
