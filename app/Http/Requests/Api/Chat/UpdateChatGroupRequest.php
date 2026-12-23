<?php

namespace App\Http\Requests\Api\Chat;

use App\Http\Requests\Chat\ChatGroupRequest;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /chat/conversations/{id} - a new name, "Only admins can send", or
 * both. The name's rules are ChatGroupRequest's, as on the Chat page.
 */
class UpdateChatGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $title = ChatGroupRequest::rulesFor(false)['title'];

        return [
            'title' => ['required_without:only_admins_send', ...$title],
            'only_admins_send' => ['required_without:title', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ChatGroupRequest::messagesFor();
    }
}
