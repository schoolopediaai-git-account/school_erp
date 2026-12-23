<?php

namespace App\Http\Requests\Api\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /chat/delivered - "my phone has received up to these messages", one
 * entry per chat: after a push arrives, or a fetch the poll did not make.
 */
class ChatDeliveredRequest extends FormRequest
{
    /** The most chats one report may name. */
    public const MAX = 200;

    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'deliveries' => ['required', 'array', 'min:1', 'max:'.self::MAX],
            'deliveries.*.conversation_id' => ['required', 'integer', 'min:1'],
            'deliveries.*.message_id' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * Conversation id => the newest message id received (the larger one if
     * a chat is named twice).
     *
     * @return array<int, int>
     */
    public function upTo(): array
    {
        $upTo = [];

        /** @var list<array{conversation_id: int|string, message_id: int|string}> $rows */
        $rows = $this->validated('deliveries');

        foreach ($rows as $row) {
            $id = (int) $row['conversation_id'];
            $upTo[$id] = max($upTo[$id] ?? 0, (int) $row['message_id']);
        }

        return $upTo;
    }
}
