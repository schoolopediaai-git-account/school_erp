<?php

namespace App\Http\Requests\Api\Chatbot;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A "Did you mean" choice picked in the app: the reply's log_id and the
 * suggestion's key, both as the earlier reply gave them.
 */
class PickChatbotRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'log_id' => ['required', 'integer', 'min:1'],
            'key' => ['required', 'string', 'max:200'],
        ];
    }
}
