<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Chat\ChatDeliveredRequest;
use App\Http\Requests\Chat\ChatPollRequest;
use App\Models\User;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Staying up to date without a WebSocket (docs/design/staff-chat-plan.md
 * 8.2): the app polls while a chat screen is open, and reports "delivered"
 * when a push or a fetch brought messages the poll did not hand out.
 *
 * The poll is ChatFeed::poll - the very answer the Chat page's script reads
 * from GET /chat/poll on the web.
 */
class SyncController extends Controller
{
    public function __construct(
        private readonly ChatFeed $feed,
        private readonly ChatService $chat,
    ) {}

    /** GET /chat/poll?after=&since=&ev=&open=&typing= */
    public function poll(ChatPollRequest $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();

        $answer = $this->feed->poll(
            $me,
            $request->integer('after'),
            $request->string('since')->toString() ?: null,
            $request->integer('ev'),
            $request->filled('open') ? $request->integer('open') : null,
            $request->filled('typing') ? $request->integer('typing') : null,
        );

        return response()->json(['data' => $answer])->header('Cache-Control', 'no-store');
    }

    /** POST /chat/delivered  {"deliveries": [{"conversation_id": 12, "message_id": 340}]} */
    public function delivered(ChatDeliveredRequest $request): Response
    {
        $this->chat->markDelivered($request->user(), $request->upTo());

        return response()->noContent();
    }
}
