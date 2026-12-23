<?php

namespace App\Support\SmartClass;

use App\Models\ElibrarySetting;
use App\Services\Chat\ChatSettingsService;

/**
 * E-library settings (docs/design/smart-class-elibrary-plan.md 7, 9.4): the
 * biggest PDF that may be uploaded and whether readers may download or
 * print; for book zips (elibrary-flipbook-plan.md 4) the biggest page and
 * the most pages in a book. One row per school in the main database (ElibrarySetting).
 *
 * The one place these are read - the settings page, the upload check
 * (ElibraryFiles), the PDF viewer and the API (ADR-002).
 */
class ElibrarySettings
{
    /** The most a school may set, in MB. */
    public const MAX_UPLOAD_MB = 100;

    /** The range a book page's size may be set to, in KB (elibrary-flipbook-plan.md 4). */
    public const MIN_BOOK_PAGE_KB = 100;

    public const MAX_BOOK_PAGE_KB = 5120;

    /** The most "most pages in a book" may be set to. */
    public const MAX_BOOK_PAGES = 1000;

    public function current(): ElibrarySetting
    {
        return ElibrarySetting::current();
    }

    /** The biggest PDF as set, in MB (default 20). */
    public function maxUploadMb(): int
    {
        return $this->current()->max_upload_mb;
    }

    /** Whether readers get the download and print buttons (default no). */
    public function allowDownload(): bool
    {
        return $this->current()->allow_download;
    }

    /** The biggest page of a book zip, in bytes (elibrary-flipbook-plan.md 4; default 1 MB). */
    public function maxBookPageBytes(): int
    {
        return $this->current()->max_book_page_kb * 1024;
    }

    /** The most pages one book may have (default 500, owner Q3). */
    public function maxBookPages(): int
    {
        return $this->current()->max_book_pages;
    }

    /**
     * The biggest PDF that can really be uploaded, in bytes: the setting,
     * capped by the server's own upload limit.
     */
    public function maxUploadBytes(): int
    {
        $wanted = $this->maxUploadMb() * 1024 * 1024;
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

    /** The biggest MB value the settings page accepts: the server's limit, whole MB, never above MAX_UPLOAD_MB. */
    public function highestAllowedMb(): int
    {
        $server = $this->serverUploadLimitBytes();

        if ($server === null) {
            return self::MAX_UPLOAD_MB;
        }

        return max(1, min(self::MAX_UPLOAD_MB, intdiv($server, 1024 * 1024)));
    }

    /**
     * Save the settings, as checked by ElibrarySettingsRequest.
     *
     * The book limits are kept as they are when not given.
     *
     * @param  array{max_upload_mb: int|string, allow_download: bool|int|string, max_book_page_kb?: int|string, max_book_pages?: int|string}  $data
     */
    public function save(array $data, ?int $userId): ElibrarySetting
    {
        $setting = $this->current();

        $setting->fill([
            'max_upload_mb' => (int) $data['max_upload_mb'],
            'allow_download' => (bool) $data['allow_download'],
            'max_book_page_kb' => (int) ($data['max_book_page_kb'] ?? $setting->max_book_page_kb),
            'max_book_pages' => (int) ($data['max_book_pages'] ?? $setting->max_book_pages),
            'updated_by' => $userId,
        ])->save();

        return $setting;
    }
}
