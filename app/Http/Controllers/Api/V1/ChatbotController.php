<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Chatbot\AskChatbotRequest;
use App\Http\Requests\Api\Chatbot\ChatbotFeedbackRequest;
use App\Http\Requests\Api\Chatbot\PickChatbotRequest;
use App\Http\Resources\ChatReplyResource;
use App\Models\ChatLog;
use App\Models\User;
use App\Services\Chatbot\ChatbotService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The school assistant for the app (docs/api.md, "School assistant"): the
 * same ChatbotService the chat window asks (ADR-002), so a question gets the
 * same answer on the phone and on the web, under the same role and scope.
 *
 * chatbot.use guards the routes; canUse() is asked again here (never a
 * student's login; the school's switch on Settings -> Permissions). A log_id
 * belongs to the person who asked: another person's is a 404.
 */
class ChatbotController extends Controller
{
    /** POST /chatbot/ask */
    public function ask(AskChatbotRequest $request): JsonResponse
    {
        $user = $this->user($request);

        return (new ChatReplyResource($this->bot()->ask($user, (string) $request->validated('text'))))->response();
    }

    /** POST /chatbot/pick - a "Did you mean" choice. */
    public function pick(PickChatbotRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $logId = $this->ownLog($user, (int) $request->validated('log_id'));

        return (new ChatReplyResource($this->bot()->pick($user, $logId, (string) $request->validated('key'))))->response();
    }

    /** POST /chatbot/feedback - thumbs up or down on an answer; up on a data answer approves its saved query. */
    public function feedback(ChatbotFeedbackRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $logId = $this->ownLog($user, (int) $request->validated('log_id'));
        $helpful = (bool) $request->validated('helpful');

        $this->bot()->feedback($user, $logId, $helpful);

        return response()->json(['data' => ['log_id' => $logId, 'helpful' => $helpful]]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User || ! $this->bot()->canUse($user)) {
            throw new AuthorizationException(__('The assistant is not switched on for your role.'));
        }

        return $user;
    }

    private function ownLog(User $user, int $logId): int
    {
        ChatLog::query()->where('user_id', $user->id)->findOrFail($logId);

        return $logId;
    }

    /**
     * No native return type on purpose: ChatbotService is final, and tests
     * hand the container a stand-in with the same methods.
     *
     * @return ChatbotService
     */
    private function bot()
    {
        return app(ChatbotService::class);
    }
}
