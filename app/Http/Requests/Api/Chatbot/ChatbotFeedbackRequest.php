<?php

namespace App\Http\Requests\Api\Chatbot;

use Illuminate\Foundation\Http\FormRequest;

/** Thumbs up or down on an answer, by its log_id. */
class ChatbotFeedbackRequest extends FormRequest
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
            'helpful' => ['required', 'boolean'],
        ];
    }
}
