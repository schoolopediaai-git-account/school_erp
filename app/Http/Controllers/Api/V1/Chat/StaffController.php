<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Chat\ChatStaffRequest;
use App\Services\Chat\ChatDirectory;
use Illuminate\Http\JsonResponse;

/**
 * The staff picker for a new chat or group (docs/design/staff-chat-plan.md
 * 3.1, 7) - ChatDirectory, the list + New shows on the web: active staff
 * with a login that is not blocked and holding chat.use, never the person
 * asking.
 */
class StaffController extends Controller
{
    public function __construct(private readonly ChatDirectory $directory) {}

    /** GET /chat/staff?search=&role= */
    public function index(ChatStaffRequest $request): JsonResponse
    {
        $found = $this->directory->search(
            $request->user(),
            $request->string('search')->toString(),
            $request->string('role')->toString() ?: null,
        );

        return response()->json([
            'data' => $found['people'],
            'meta' => [
                'more' => $found['more'],
                'roles' => collect($this->directory->roleOptions())
                    ->map(fn (string $name, string $code) => ['code' => $code, 'name' => $name])
                    ->values()
                    ->all(),
            ],
        ]);
    }
}
