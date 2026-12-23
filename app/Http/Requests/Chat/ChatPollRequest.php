<?php

namespace App\Http\Requests\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /chat/poll (docs/design/staff-chat-plan.md 8.1): what the page last
 * saw - the newest message id (after), the time of its last poll (since)
 * and the newest log row (ev) - plus the chat open on screen and the chat
 * the person is typing in, if any.
 */
class ChatPollRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'after' => ['nullable', 'integer', 'min:0'],
            'since' => ['nullable', 'string', 'max:40'],
            'ev' => ['nullable', 'integer', 'min:0'],
            'open' => ['nullable', 'integer', 'min:1'],
            'typing' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
