<?php

namespace App\Http\Controllers\Api\V1\Elibrary;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\SmartClass\SmartClassModules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /smart-class/modules - what the app's Smart class tile holds for this
 * person (docs/design/smart-class-elibrary-plan.md 10B, 11.0): each
 * sub-module they may use, `ready` or `coming_soon`, with its words already
 * translated. The same answer as the web sidebar (SmartClassModules).
 *
 * No ability and never a licence error: a sub-module the person may not use
 * (licence off, no tick) is simply not in the list, and an empty list means
 * no Smart class tile at all.
 */
class SmartClassModulesController extends Controller
{
    public function __construct(private readonly SmartClassModules $modules) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $modules = array_map(fn (array $module) => [
            'code' => $module['code'],
            'label' => $module['label'],
            'status' => $module['status'],
            'badge' => $module['badge'],
            'message' => $module['message'],
        ], $this->modules->forUser($user));

        return response()->json(['data' => [
            'title' => __('Smart class'),
            'modules' => $modules,
        ]]);
    }
}
