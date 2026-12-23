<?php

namespace App\Http\Requests\Chat;

use App\Services\Chat\ChatSettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Staff chat's settings (Settings -> Chat settings). The screen uses the
 * same rules through rulesFor(), so both surfaces refuse the same input.
 */
class ChatSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.settings') ?? false;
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

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::attributesFor();
    }

    /** @return array<string, mixed> */
    public static function rulesFor(string $prefix = ''): array
    {
        $types = array_keys(app(ChatSettingsService::class)->fileTypeOptions());

        return [
            "{$prefix}max_file_mb" => ['required', 'integer', 'min:1', 'max:'.ChatSettingsService::MAX_FILE_MB],
            "{$prefix}allowed_file_types" => ['present', 'array'],
            "{$prefix}allowed_file_types.*" => ['string', Rule::in($types)],
            "{$prefix}max_group_members" => ['required', 'integer', 'min:'.ChatSettingsService::MIN_GROUP_MEMBERS, 'max:'.ChatSettingsService::MAX_GROUP_MEMBERS],
            "{$prefix}edit_minutes" => ['required', 'integer', 'min:0', 'max:'.ChatSettingsService::MAX_WINDOW_MINUTES],
            "{$prefix}delete_minutes" => ['required', 'integer', 'min:0', 'max:'.ChatSettingsService::MAX_WINDOW_MINUTES],
        ];
    }

    /** @return array<string, string> */
    public static function messagesFor(string $prefix = ''): array
    {
        return [
            "{$prefix}max_file_mb.max" => __('A file can be at most :max MB.', ['max' => ChatSettingsService::MAX_FILE_MB]),
            "{$prefix}max_group_members.min" => __('A group needs room for at least :min people.', ['min' => ChatSettingsService::MIN_GROUP_MEMBERS]),
            "{$prefix}max_group_members.max" => __('A group can have at most :max people.', ['max' => ChatSettingsService::MAX_GROUP_MEMBERS]),
            "{$prefix}allowed_file_types.*.in" => __('That file type is not on the list.'),
        ];
    }

    /** @return array<string, string> */
    public static function attributesFor(string $prefix = ''): array
    {
        return [
            "{$prefix}max_file_mb" => __('file size'),
            "{$prefix}allowed_file_types" => __('file types'),
            "{$prefix}max_group_members" => __('group size'),
            "{$prefix}edit_minutes" => __('edit time'),
            "{$prefix}delete_minutes" => __('delete time'),
        ];
    }
}
