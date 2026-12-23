<?php

namespace App\Http\Requests\Api\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /chat/conversations/{id}/messages - the newest page, the page before
 * message `before` (scrolling up), or the messages after `after` (catching
 * up). Not both.
 */
class ChatMessagesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'before' => ['nullable', 'integer', 'min:1', 'prohibits:after'],
            'after' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
