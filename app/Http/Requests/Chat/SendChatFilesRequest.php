<?php

namespace App\Http\Requests\Chat;

use App\Services\Chat\ChatFiles;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Sending files in a chat (docs/design/staff-chat-plan.md 9, 12): up to 10
 * files, with one uuid per file made by the page or app for this send.
 *
 * Only the shape is checked here. Whether the person may send files, and
 * each file's type and size against Chat settings, is ChatFiles' rule - so
 * the web page and /api/v1/chat refuse the same files with the same words.
 */
class SendChatFilesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('chat.send_files') ?? false;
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

    /** @return array<string, mixed> */
    public static function rulesFor(): array
    {
        return [
            'files' => ['required', 'array', 'min:1', 'max:'.ChatFiles::MAX_PER_SEND],
            'files.*' => ['required', 'file'],
            'client_uuids' => ['required', 'array', 'max:'.ChatFiles::MAX_PER_SEND],
            'client_uuids.*' => ['required', 'uuid'],
            'reply_to_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public static function messagesFor(): array
    {
        return [
            'files.required' => __('Choose a file first.'),
            'files.max' => __('Up to :max files can be sent at once.', ['max' => ChatFiles::MAX_PER_SEND]),
            'files.*.file' => __('A file did not upload. It may be bigger than this server takes. Try again or send a smaller file.'),
            'files.*.required' => __('A file did not upload. It may be bigger than this server takes. Try again or send a smaller file.'),
            'files.*.uploaded' => __('A file did not upload. It may be bigger than this server takes. Try again or send a smaller file.'),
            'client_uuids.*' => __('The files could not be sent. Please reload the page.'),
            'client_uuids.required' => __('The files could not be sent. Please reload the page.'),
        ];
    }
}
