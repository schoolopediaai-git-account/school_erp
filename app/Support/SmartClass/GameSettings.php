<?php

namespace App\Support\SmartClass;

use App\Models\GameSetting;
use App\Services\Chat\ChatSettingsService;

/**
 * Games settings (docs/design/smart-class-games-plan.md 7a, 7 Q10): the
 * biggest game zip that may be uploaded - the admin sets it in MB, at least
 * MIN_GAME_MB, at most what this server takes in one upload. One row in the
 * main database (GameSetting), apart from the E-library's settings.
 *
 * The one place this is read - the settings page, the zip check (GameZip,
 * GameFiles), the Manage Games page and the browser check (ADR-002).
 */
class GameSettings
{
    /** The smallest "biggest game file" a school may set, in MB. */
    public const MIN_GAME_MB = 1;

    /** The most it may be set to when the server sets no limit of its own, in MB. */
    public const MAX_GAME_MB = 100;

    public function current(): GameSetting
    {
        return GameSetting::current();
    }

    /** The biggest game zip as set, in MB (default 2). */
    public function maxGameMb(): int
    {
        return $this->current()->max_game_mb;
    }

    /**
     * The biggest game zip that can really be uploaded, in bytes: the
     * setting, capped by the server's own upload limit.
     */
    public function maxGameBytes(): int
    {
        $wanted = $this->maxGameMb() * 1024 * 1024;
        $server = $this->serverUploadLimitBytes();

        return $server === null ? $wanted : min($wanted, $server);
    }

    /**
     * The most this server takes in one upload, in bytes: the smaller of
     * PHP's upload_max_filesize and post_max_size. Null when PHP sets none.
     */
    public function serverUploadLimitBytes(): ?int
    {
        $limits = array_filter([
            ChatSettingsService::iniBytes((string) ini_get('upload_max_filesize')),
            ChatSettingsService::iniBytes((string) ini_get('post_max_size')),
        ], fn (int $bytes) => $bytes > 0);

        return $limits === [] ? null : min($limits);
    }

    /** The biggest MB value the settings page accepts: the server's limit in whole MB (never below MIN_GAME_MB). */
    public function highestAllowedMb(): int
    {
        $server = $this->serverUploadLimitBytes();

        if ($server === null) {
            return self::MAX_GAME_MB;
        }

        return max(self::MIN_GAME_MB, min(self::MAX_GAME_MB, intdiv($server, 1024 * 1024)));
    }

    /**
     * Save the settings, as checked by GameSettingsRequest.
     *
     * @param  array{max_game_mb: int|string}  $data
     */
    public function save(array $data, ?int $userId): GameSetting
    {
        $setting = $this->current();

        $setting->fill([
            'max_game_mb' => (int) $data['max_game_mb'],
            'updated_by' => $userId,
        ])->save();

        return $setting;
    }
}
