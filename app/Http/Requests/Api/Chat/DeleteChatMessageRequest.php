<?php

namespace App\Http\Requests\Api\Chat;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * DELETE /chat/messages/{id}?for=me|everyone - off this person's screen, or
 * "This message was deleted" for everybody (ChatService's time limit).
 */
class DeleteChatMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'for' => ['required', Rule::in(['me', 'everyone'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'for.*' => __('Say whether to delete it for you (me) or for everyone.'),
        ];
    }
}
