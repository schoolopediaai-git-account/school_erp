<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Chatbot\AiTrainer;
use App\Services\Chatbot\QuestionShape;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;

/**
 * Ask the AI which answer a question the chatbot could not answer means -
 * after the reply has gone back, not while the person waits.
 *
 * A free OpenRouter model took over 30 seconds to read the catalogue
 * (2026-10-05), and nobody should watch a chat window that long. So the chat
 * answers at once with what the rules found and this learns in the
 * background: the default queue, worked by the web runner on a host with no
 * worker (App\Support\Queue\WebQueueRunner). The next person to ask gets the
 * learned answer, free.
 *
 * It carries the typed text, never a reply: the question is read again here,
 * and AiTrainer masks names before anything leaves the server.
 */
class LearnChatbotQuestion implements ShouldQueue
{
    use Queueable;

    /** A failed call is retried on the next asking, not here: limits and cost. */
    public int $tries = 1;

    /** Free models are slow; the HTTP call itself stops at 90 seconds. */
    public int $timeout = 150;

    public function __construct(
        public int $userId,
        public string $text,
        public string $language,
    ) {}

    public function handle(QuestionShape $shape, AiTrainer $trainer): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null) {
            return;
        }

        // The session in context and the call's log row follow this person.
        Auth::setUser($user);

        [$tokens, $slots, $used] = $shape->read($this->text);
        $trainer->learn($user, $this->text, $tokens, $used, $slots, $this->language);
    }
}
