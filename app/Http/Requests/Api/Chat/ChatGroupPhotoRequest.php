<?php

namespace App\Http\Requests\Api\Chat;

use App\Http\Requests\Chat\ChatGroupRequest;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /chat/conversations/{id}/photo - a new group photo (multipart), with
 * the photo rules of making a group.
 */
class ChatGroupPhotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'photo' => ['required', ...array_values(array_diff(ChatGroupRequest::rulesFor()['photo'], ['nullable']))],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ChatGroupRequest::messagesFor() + ['photo.required' => __('Choose a photo first.')];
    }
}
