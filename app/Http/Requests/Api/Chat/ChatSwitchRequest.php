<?php

namespace App\Http\Requests\Api\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Turning one of a person's own settings on a chat on or off - mute, pin,
 * mark as unread: `{"on": true}`.
 */
class ChatSwitchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'on' => ['required', 'boolean'],
        ];
    }
}
