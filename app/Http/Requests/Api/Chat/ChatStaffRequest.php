<?php

namespace App\Http\Requests\Api\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /chat/staff?search=&role= - the staff picker. `role` is a role code
 * from the roles table (meta.roles lists them).
 */
class ChatStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.use') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'string', 'max:64'],
        ];
    }
}
