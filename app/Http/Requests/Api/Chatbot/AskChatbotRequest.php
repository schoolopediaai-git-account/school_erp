<?php

namespace App\Http\Requests\Api\Chatbot;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A question for the school assistant from the app. What it may answer, and
 * for whom, is ChatbotService's - the same service the chat window asks.
 */
class AskChatbotRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // As the chat window: 300 letters at most.
            'text' => ['required', 'string', 'max:300'],
        ];
    }
}
