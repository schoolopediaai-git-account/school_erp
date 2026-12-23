<?php

namespace App\Http\Requests\Chat;

use App\Models\Chat\Message;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Sending (or changing) a text message (docs/design/staff-chat-plan.md 5.3,
 * 12): up to 4,000 characters, with the uuid the page or app made for this
 * one send. The Chat page checks the same rules through rulesFor().
 */
class SendChatMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::messagesFor();
    }

    /** @return array<string, mixed> */
    public static function rulesFor(bool $editing = false): array
    {
        return array_filter([
            'body' => ['required', 'string', 'max:'.Message::MAX_LENGTH],
            'client_uuid' => $editing ? null : ['required', 'uuid'],
            'reply_to_id' => $editing ? null : ['nullable', 'integer', 'min:1'],
        ]);
    }

    /** @return array<string, string> */
    public static function messagesFor(): array
    {
        return [
            'body.required' => __('Type a message first.'),
            'body.max' => __('A message can be at most :max characters long.', ['max' => number_format(Message::MAX_LENGTH)]),
            'client_uuid.*' => __('The message could not be sent. Please reload the page.'),
        ];
    }
}
