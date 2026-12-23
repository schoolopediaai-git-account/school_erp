<?php

namespace App\Http\Controllers\Api\V1\Chat;

use App\Http\Controllers\Api\V1\Concerns\PresentsChat;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Chat\ChatMessagesRequest;
use App\Http\Requests\Api\Chat\DeleteChatMessageRequest;
use App\Http\Requests\Api\Chat\EditChatMessageRequest;
use App\Http\Requests\Chat\SendChatMessageRequest;
use App\Models\Chat\Message;
use App\Models\User;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatHistory;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Messages in a chat (docs/design/staff-chat-plan.md 5, 6, 12): a page of
 * them, send, Message info, edit, and delete for me / for everyone. The
 * rules - who may, the 4,000 characters, the edit and delete time limits,
 * one save per client_uuid - are all ChatService's, the ones the Chat page
 * meets (ADR-002).
 */
class MessageController extends Controller
{
    use PresentsChat;

    public function __construct(
        private readonly ChatService $chat,
        private readonly ChatFeed $feed,
        private readonly ChatHistory $history,
    ) {}

    /** GET /chat/conversations/{id}/messages?before=|after= - 50 at a time, oldest first. */
    public function index(ChatMessagesRequest $request, int $conversation): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();

        $page = $request->filled('after')
            ? $this->history->after($me, $conversation, $request->integer('after'))
            : $this->history->page($me, $conversation, $request->filled('before') ? $request->integer('before') : null);

        return response()->json([
            'data' => $page['messages'],
            'meta' => [
                'has_more' => $page['has_more'],
                'ticks' => $this->feed->ticks($me, [$conversation])[$conversation] ?? ['delivered' => 0, 'read' => 0],
            ],
        ])->header('Cache-Control', 'no-store');
    }

    /** POST /chat/conversations/{id}/messages - 201 when saved now, 200 when this client_uuid was saved before. */
    public function store(SendChatMessageRequest $request, int $conversation): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();

        $message = $this->chat->send(
            $me,
            $conversation,
            $request->string('body')->toString(),
            $request->string('client_uuid')->toString(),
            $request->filled('reply_to_id') ? $request->integer('reply_to_id') : null,
        );

        return response()->json(['data' => $this->messageEntry($me, $message)], $message->wasRecentlyCreated ? 201 : 200);
    }

    /** GET /chat/messages/{id}/info - Read by / Delivered to / not yet, for the sender's own message. */
    public function info(Request $request, int $message, ChatPeople $people): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $info = $this->chat->info($me, $message);
        $row = Message::query()->findOrFail($message);

        $people->load(array_map(fn (array $r) => $r['user_id'], [...$info['read'], ...$info['delivered'], ...$info['waiting']]));

        $list = fn (array $rows) => array_map(fn (array $r) => [
            'user_id' => $r['user_id'],
            'name' => $people->label($r['user_id']),
            'photo_url' => $people->get($r['user_id'])['photo_url'],
            'at' => $r['at'] instanceof Carbon ? $r['at']->toIso8601String() : null,
        ], $rows);

        return response()->json(['data' => [
            'message_id' => $row->id,
            'body' => $row->isDeleted() ? null : $row->body,
            'sent_at' => $row->created_at?->toIso8601String(),
            'read' => $list($info['read']),
            'delivered' => $list($info['delivered']),
            'waiting' => $list($info['waiting']),
        ]]);
    }

    /** PATCH /chat/messages/{id} - new text, within the edit time limit. */
    public function update(EditChatMessageRequest $request, int $message): JsonResponse
    {
        /** @var User $me */
        $me = $request->user();
        $edited = $this->chat->edit($me, $message, $request->string('body')->toString());

        return response()->json(['data' => $this->messageEntry($me, $edited)]);
    }

    /** DELETE /chat/messages/{id}?for=me|everyone */
    public function destroy(DeleteChatMessageRequest $request, int $message): JsonResponse|Response
    {
        /** @var User $me */
        $me = $request->user();

        if ($request->input('for') === 'me') {
            $this->chat->deleteForMe($me, $message);

            return response()->noContent();
        }

        return response()->json(['data' => $this->messageEntry($me, $this->chat->deleteForEveryone($me, $message))]);
    }
}
