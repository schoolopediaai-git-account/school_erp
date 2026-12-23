<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Http\Controllers\Api\V1\Concerns\PresentsChat;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Chat\AddChatMembersRequest;
use App\Http\Requests\Api\Chat\ChatGroupPhotoRequest;
use App\Http\Requests\Api\Chat\ChatStaffRequest;
use App\Http\Requests\Api\Chat\UpdateChatGroupRequest;
use App\Http\Requests\Chat\ChatGroupRequest;
use App\Models\User;
use App\Services\Chat\GroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Groups on the app (docs/design/staff-chat-plan.md 7, 12): make one, group
 * info, add and remove people, admins, rename, photo, "Only admins can
 * send", leave. Every rule - who may, the size limit, the last admin, the
 * grey lines - is GroupService's, the one the Chat page calls (ADR-002).
 *
 * Every change answers the group info again, so the app redraws from one
 * shape.
 */
class GroupController extends Controller
{
    use PresentsChat;

    public function __construct(private readonly GroupService $groups) {}

    /** POST /chat/conversations/group - 201 with the new chat's list entry. */
    public function store(ChatGroupRequest $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();

        $conversation = $this->groups->create(
            $me,
            $request->string('title')->toString(),
            array_values(array_map('intval', (array) $request->input('members', []))),
            $request->file('photo'),
            $request->boolean('only_admins_send'),
        );

        return response()->json(['data' => $this->conversationEntry($me, $conversation->id)], 201);
    }

    /** GET /chat/conversations/{id}/members */
    public function show(Request $request, int $conversation): JsonResponse
    {
        return $this->details($request->user(), $conversation);
    }

    /** GET /chat/conversations/{id}/candidates?search=&role= - admins only. */
    public function candidates(ChatStaffRequest $request, int $conversation): JsonResponse
    {
        $found = $this->groups->candidates(
            $request->user(),
            $conversation,
            $request->string('search')->toString(),
            $request->string('role')->toString() ?: null,
        );

        return response()->json(['data' => $found['people'], 'meta' => ['more' => $found['more']]]);
    }

    /** POST /chat/conversations/{id}/members  {"user_ids": [..]} */
    public function add(AddChatMembersRequest $request, int $conversation): JsonResponse
    {
        $this->groups->addMembers($request->user(), $conversation, $request->userIds());

        return $this->details($request->user(), $conversation);
    }

    /** DELETE /chat/conversations/{id}/members/{user} - yourself is leaving. */
    public function remove(Request $request, int $conversation, int $user): JsonResponse
    {
        $this->groups->removeMember($request->user(), $conversation, $user);

        return $this->details($request->user(), $conversation);
    }

    /** POST /chat/conversations/{id}/admins/{user} */
    public function makeAdmin(Request $request, int $conversation, int $user): JsonResponse
    {
        $this->groups->makeAdmin($request->user(), $conversation, $user);

        return $this->details($request->user(), $conversation);
    }

    /** DELETE /chat/conversations/{id}/admins/{user} */
    public function removeAdmin(Request $request, int $conversation, int $user): JsonResponse
    {
        $this->groups->removeAdmin($request->user(), $conversation, $user);

        return $this->details($request->user(), $conversation);
    }

    /** POST /chat/conversations/{id}/leave */
    public function leave(Request $request, int $conversation): JsonResponse
    {
        $heir = $this->groups->leave($request->user(), $conversation);

        return response()->json(['data' => ['new_admin_user_id' => $heir]]);
    }

    /** PATCH /chat/conversations/{id}  {"title"?, "only_admins_send"?} */
    public function update(UpdateChatGroupRequest $request, int $conversation): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();

        if ($request->has('title')) {
            $this->groups->rename($me, $conversation, $request->string('title')->toString());
        }

        if ($request->has('only_admins_send')) {
            $this->groups->setOnlyAdminsSend($me, $conversation, $request->boolean('only_admins_send'));
        }

        return $this->details($me, $conversation);
    }

    /** POST /chat/conversations/{id}/photo (multipart) */
    public function photo(ChatGroupPhotoRequest $request, int $conversation): JsonResponse
    {
        $this->groups->changePhoto($request->user(), $conversation, $request->file('photo'));

        return $this->details($request->user(), $conversation);
    }

    /** DELETE /chat/conversations/{id}/photo */
    public function removePhoto(Request $request, int $conversation): JsonResponse
    {
        $this->groups->changePhoto($request->user(), $conversation, null);

        return $this->details($request->user(), $conversation);
    }

    private function details(User $me, int $conversation): JsonResponse
    {
        return response()->json(['data' => $this->groups->details($me, $conversation)]);
    }
}
