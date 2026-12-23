<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Http\Controllers\Api\V1\Concerns\PresentsChat;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Chat\ChatReadRequest;
use App\Http\Requests\Api\Chat\ChatSwitchRequest;
use App\Http\Requests\Api\Chat\OpenDirectChatRequest;
use App\Models\User;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatService;
use App\Support\Chat\ChatScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The chat list and a person's own settings on a chat
 * (docs/design/staff-chat-plan.md 12). Every answer is ChatFeed's, every
 * change ChatService's - the calls the Chat page makes (ADR-002).
 *
 * The {conversation} in the address is only ever opened through ChatScope
 * (inside the services): a chat this person was never in is a 403.
 */
class ConversationController extends Controller
{
    use PresentsChat;

    public function __construct(
        private readonly ChatFeed $feed,
        private readonly ChatService $chat,
    ) {}

    /** GET /chat/conversations - pinned first, then the newest message first. */
    public function index(Request $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();

        $list = collect($this->feed->conversations($me))
            ->sort(function (array $a, array $b) {
                if ($a['pinned'] !== $b['pinned']) {
                    return $a['pinned'] ? -1 : 1;
                }

                if ($a['pinned'] && $a['pinned_at'] !== $b['pinned_at']) {
                    return strcmp((string) $b['pinned_at'], (string) $a['pinned_at']);
                }

                return strcmp((string) $b['sort_at'], (string) $a['sort_at']) ?: $b['id'] <=> $a['id'];
            })
            ->values()
            ->all();

        return response()->json([
            'data' => $list,
            'meta' => [
                'badge' => $this->feed->badgeCount((int) $me->id),
                'cursor' => $this->feed->cursor($me),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    /** GET /chat/conversations/{id} */
    public function show(Request $request, int $conversation): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        app(ChatScope::class)->authorize($me, $conversation);

        return response()->json(['data' => $this->conversationEntry($me, $conversation)]);
    }

    /** POST /chat/conversations/direct - the chat with this person, made if there is none. */
    public function direct(OpenDirectChatRequest $request): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $conversation = $this->chat->openDirect($me, $request->integer('user_id'));

        return response()->json(
            ['data' => $this->conversationEntry($me, $conversation->id)],
            $conversation->wasRecentlyCreated ? 201 : 200,
        );
    }

    /** POST /chat/conversations/{id}/read - up to the newest message on screen. */
    public function read(ChatReadRequest $request, int $conversation): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $this->chat->markRead($me, $conversation, $request->integer('up_to'));

        return $this->entryAndBadge($me, $conversation);
    }

    /** POST /chat/conversations/{id}/mute  {"on": true} */
    public function mute(ChatSwitchRequest $request, int $conversation): JsonResponse
    {
        $this->chat->mute($request->user(), $conversation, $request->boolean('on'));

        return $this->entryAndBadge($request->user(), $conversation);
    }

    /** POST /chat/conversations/{id}/pin  {"on": true} */
    public function pin(ChatSwitchRequest $request, int $conversation): JsonResponse
    {
        $this->chat->pin($request->user(), $conversation, $request->boolean('on'));

        return $this->entryAndBadge($request->user(), $conversation);
    }

    /** POST /chat/conversations/{id}/unread  {"on": true} - "Mark as unread". */
    public function unread(ChatSwitchRequest $request, int $conversation): JsonResponse
    {
        $this->chat->markUnread($request->user(), $conversation, $request->boolean('on'));

        return $this->entryAndBadge($request->user(), $conversation);
    }

    /** POST /chat/conversations/{id}/clear - every message so far off this person's screen. */
    public function clear(Request $request, int $conversation): JsonResponse
    {
        $this->chat->clear($request->user(), $conversation);

        return $this->entryAndBadge($request->user(), $conversation);
    }

    private function entryAndBadge(User $me, int $conversation): JsonResponse
    {
        return response()->json([
            'data' => $this->conversationEntry($me, $conversation),
            'meta' => ['badge' => $this->feed->badgeCount((int) $me->id)],
        ]);
    }
}
