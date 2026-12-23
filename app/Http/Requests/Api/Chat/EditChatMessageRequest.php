<?php

namespace App\Http\Requests\Api\Chat;

use App\Http\Requests\Chat\SendChatMessageRequest;

/**
 * PATCH /chat/messages/{id} - the new text. The same rules as sending,
 * without the uuid (SendChatMessageRequest::rulesFor(editing: true)), as
 * the Chat page checks them.
 */
class EditChatMessageRequest extends SendChatMessageRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor(true);
    }
}
