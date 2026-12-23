<?php

namespace App\Http\Requests\Api\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /chat/conversations/{id}/read - "I have read up to message X": the
 * newest message on screen while the chat is open.
 */
class ChatReadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'up_to' => ['required', 'integer', 'min:1'],
        ];
    }
}
