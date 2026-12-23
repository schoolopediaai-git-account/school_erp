<?php

namespace App\Http\Requests\Chat;

use App\Services\Chat\GroupService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Making a group, or renaming one (docs/design/staff-chat-plan.md 7, 12):
 * a name of up to 100 characters, the staff in it, an optional photo. The
 * Chat page checks the same rules through rulesFor(); who may be added and
 * how many is GroupService's rule.
 */
class ChatGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.create_group') ?? false;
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

    /**
     * @param  bool  $creating  false: renaming only - the name alone
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $creating = true, string $prefix = ''): array
    {
        $rules = [
            $prefix.'title' => ['required', 'string', 'max:'.GroupService::MAX_TITLE],
        ];

        if ($creating) {
            $rules[$prefix.'members'] = ['required', 'array', 'min:1'];
            $rules[$prefix.'members.*'] = ['integer', 'min:1'];
            $rules[$prefix.'photo'] = ['nullable', 'image', 'mimes:jpg,jpeg,png,webp'];
            $rules[$prefix.'only_admins_send'] = ['nullable', 'boolean'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public static function messagesFor(string $prefix = ''): array
    {
        return [
            $prefix.'title.required' => __('Give the group a name.'),
            $prefix.'title.max' => __('A group name can be at most :max characters long.', ['max' => GroupService::MAX_TITLE]),
            $prefix.'members.required' => __('Pick at least one staff member for the group.'),
            $prefix.'members.min' => __('Pick at least one staff member for the group.'),
            $prefix.'photo.image' => __('A group photo must be a picture — JPG, PNG or WebP.'),
            $prefix.'photo.mimes' => __('A group photo must be a picture — JPG, PNG or WebP.'),
        ];
    }
}
