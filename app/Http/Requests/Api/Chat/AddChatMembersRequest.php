<?php

namespace App\Http\Requests\Api\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /chat/conversations/{id}/members - the people to add. Whether they
 * may join, and the group size, is GroupService's rule.
 */
class AddChatMembersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'user_ids.*' => __('Pick at least one staff member who is not in the group yet.'),
        ];
    }

    /** @return list<int> */
    public function userIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('user_ids')));
    }
}
