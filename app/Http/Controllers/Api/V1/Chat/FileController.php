<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\SendChatFilesRequest;
use App\Models\Chat\Message;
use App\Models\User;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatFiles;
use App\Services\Chat\ChatSettingsService;
use App\Support\Chat\ChatScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Files on the app (docs/design/staff-chat-plan.md 9, 12): sending them,
 * and what may be sent. ChatFiles holds every rule - chat.send_files, the
 * school's types and size, program files never - the same ones the Chat
 * page meets (ADR-002). Downloading is the web's own door,
 * ChatController::file, routed for the token too: one place that streams a
 * chat file.
 */
class FileController extends Controller
{
    public function __construct(private readonly ChatFiles $files) {}

    /** POST /chat/conversations/{id}/files (multipart) - 201 with the messages, one per file, in order. */
    public function store(SendChatFilesRequest $request, ChatFeed $feed, ChatScope $scope, int $conversation): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();

        $sent = $this->files->send(
            $me,
            $conversation,
            array_values($request->file('files', [])),
            array_values(array_map('strval', (array) $request->input('client_uuids', []))),
            $request->filled('reply_to_id') ? $request->integer('reply_to_id') : null,
        );

        $member = $scope->authorize($me, $conversation);

        return response()->json([
            'data' => $feed->present($me, collect($sent), collect([$conversation => $member])),
        ], 201);
    }

    /** GET /chat/limits - what this person may send, for the app's menus and file picker. */
    public function limits(Request $request, ChatSettingsService $settings): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $current = $settings->current();

        return response()->json(['data' => [
            'max_length' => Message::MAX_LENGTH,
            'edit_minutes' => $current->edit_minutes,
            'delete_minutes' => $current->delete_minutes,
            'can_send_files' => $this->files->canSendFiles($me),
            'can_create_group' => Gate::forUser($me)->allows('chat.create_group'),
            'files' => $this->files->limits(),
        ]]);
    }
}
