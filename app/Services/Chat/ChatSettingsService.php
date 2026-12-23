<?php

namespace App\Services\Chat;

use App\Models\ChatSetting;
use App\Support\Lookups\LookupCatalogue;

/**
 * Staff chat's settings (docs/design/staff-chat-plan.md 2 item 13, 9): how
 * big a file may be, which file types may be sent, how many people a group
 * may hold, and how long after sending a message may be edited or deleted
 * for everyone. One row per school in the main database (ChatSetting).
 *
 * The one place these are read, by the settings screen now and by sending
 * files and groups later (ADR-002).
 */
class ChatSettingsService
{
    /** The `chat_file_type` list: the file types a school may allow. Each code is the extension. */
    public const FILE_TYPE_LIST = 'chat_file_type';

    /**
     * Program and script files: refused whatever the settings or the list
     * say - a school adding "exe" to the list still cannot allow it.
     */
    public const BLOCKED_EXTENSIONS = [
        'exe', 'msi', 'bat', 'cmd', 'com', 'scr', 'dll', 'jar', 'sh', 'ps1', 'vbs', 'vbe', 'wsf',
        'php', 'phtml', 'phar', 'js', 'mjs', 'html', 'htm', 'svg', 'hta', 'apk',
    ];

    /** The limits a school may set. */
    public const MAX_FILE_MB = 50;

    public const MIN_GROUP_MEMBERS = 3;

    public const MAX_GROUP_MEMBERS = 500;

    /** A day: the most the edit and delete windows may be. */
    public const MAX_WINDOW_MINUTES = 1440;

    public function __construct(private readonly LookupCatalogue $lookups) {}

    public function current(): ChatSetting
    {
        return ChatSetting::current();
    }

    /**
     * The file types a school may tick: the list's active values, less any
     * program file somebody added to it.
     *
     * @return array<string, string> code => label
     */
    public function fileTypeOptions(): array
    {
        return array_filter(
            $this->lookups->options(self::FILE_TYPE_LIST),
            fn (string $code) => ! self::isBlocked($code),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The file types that may be sent now: those ticked, still on the list.
     * Nothing ticked yet (NULL) means every type on the list.
     *
     * @return list<string>
     */
    public function allowedFileTypes(?ChatSetting $setting = null): array
    {
        $setting ??= $this->current();
        $offered = array_keys($this->fileTypeOptions());

        if ($setting->allowed_file_types === null) {
            return $offered;
        }

        return array_values(array_intersect($offered, $setting->allowed_file_types));
    }

    public static function isBlocked(string $extension): bool
    {
        return in_array(mb_strtolower(trim($extension)), self::BLOCKED_EXTENSIONS, true);
    }

    /**
     * Save the settings, as checked by ChatSettingsRequest.
     *
     * @param  array{max_file_mb: int, allowed_file_types: list<string>, max_group_members: int, edit_minutes: int, delete_minutes: int}  $data
     */
    public function save(array $data, ?int $userId): ChatSetting
    {
        $setting = $this->current();
        $offered = array_keys($this->fileTypeOptions());

        $setting->fill([
            'max_file_mb' => (int) $data['max_file_mb'],
            // Kept in the list's order, and only what the list offers.
            'allowed_file_types' => array_values(array_intersect($offered, $data['allowed_file_types'])),
            'max_group_members' => (int) $data['max_group_members'],
            'edit_minutes' => (int) $data['edit_minutes'],
            'delete_minutes' => (int) $data['delete_minutes'],
            'updated_by' => $userId,
        ])->save();

        return $setting;
    }

    /**
     * The most this server takes in one upload, in bytes: the smaller of
     * PHP's upload_max_filesize and post_max_size. A file above it never
     * reaches the application, whatever the setting says. Null when PHP
     * sets no limit.
     */
    public function serverUploadLimitBytes(): ?int
    {
        $limits = array_filter([
            self::iniBytes((string) ini_get('upload_max_filesize')),
            self::iniBytes((string) ini_get('post_max_size')),
        ], fn (int $bytes) => $bytes > 0);

        return $limits === [] ? null : min($limits);
    }

    /** The most one chat file may really be, in bytes: the setting, capped by the server. */
    public function effectiveMaxFileBytes(?ChatSetting $setting = null): int
    {
        $setting ??= $this->current();
        $wanted = $setting->max_file_mb * 1024 * 1024;
        $server = $this->serverUploadLimitBytes();

        return $server === null ? $wanted : min($wanted, $server);
    }

    /** "8M", "512K", "1G", "1048576" to bytes; 0 for none or unlimited. */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);

        if ($value === '' || ! preg_match('/^(\d+)\s*([kmg]?)$/i', $value, $m)) {
            return 0;
        }

        return (int) $m[1] * match (strtolower($m[2])) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
    }
}
