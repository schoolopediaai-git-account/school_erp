<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Auto backup on Settings -> School details (owner, 2026-12-22): every day at
 * the time super admin sets, the ERP saves all its databases as a .zip on
 * this server (storage/app/private/backups, never reachable from the web) and
 * deletes the ones older than the days to keep. Super admin downloads them
 * from the same card.
 *
 * Made in steps (DatabaseBackupService, a few seconds each), because the live
 * host stops a request after 30 seconds: the daily task (DailyTasks
 * "database:backup") and "Backup now" both carry a cursor from step to step.
 * Each database goes into its own .sql in a hidden .part folder; the last
 * step zips them, and only then does the file appear in the list.
 *
 * The settings are a small JSON file next to the backups, not a table, so a
 * live server needs no SQL for this (owner's plan, 2026-12-22).
 */
class AutoBackupService
{
    public const DIR = 'backups';

    public const DEFAULTS = ['enabled' => false, 'time' => '23:00', 'keep_days' => 7];

    public const MAX_KEEP_DAYS = 365;

    /** backup-2026-12-22-230005.zip */
    public const FILE_PATTERN = '/^backup-(\d{4})-(\d{2})-(\d{2})-(\d{2})(\d{2})(\d{2})\.zip$/D';

    /** A .part folder untouched this long belongs to a backup that stopped. */
    private const ABANDONED_MINUTES = 30;

    /** A .part folder touched this recently means a backup is being made. */
    private const RUNNING_MINUTES = 3;

    public function __construct(private readonly DatabaseBackupService $backup) {}

    /** @return array{enabled: bool, time: string, keep_days: int} */
    public function settings(): array
    {
        $saved = json_decode((string) ($this->disk()->get(self::DIR.'/settings.json') ?? ''), true);
        $saved = is_array($saved) ? $saved : [];

        $time = is_string($saved['time'] ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $saved['time']) ? $saved['time'] : self::DEFAULTS['time'];
        $keep = (int) ($saved['keep_days'] ?? self::DEFAULTS['keep_days']);

        return [
            'enabled' => (bool) ($saved['enabled'] ?? self::DEFAULTS['enabled']),
            'time' => $time,
            'keep_days' => $keep >= 1 && $keep <= self::MAX_KEEP_DAYS ? $keep : self::DEFAULTS['keep_days'],
        ];
    }

    public function saveSettings(bool $enabled, string $time, int $keepDays): void
    {
        $this->disk()->put(self::DIR.'/settings.json', json_encode([
            'enabled' => $enabled,
            'time' => $time,
            'keep_days' => $keepDays,
        ], JSON_PRETTY_PRINT));
    }

    /**
     * The saved backups, newest first.
     *
     * @return list<array{name: string, size: int, taken: CarbonImmutable}>
     */
    public function backups(): array
    {
        $found = [];

        foreach ($this->disk()->files(self::DIR) as $path) {
            $name = basename($path);

            if (preg_match(self::FILE_PATTERN, $name, $m)) {
                $found[] = [
                    'name' => $name,
                    'size' => (int) $this->disk()->size($path),
                    'taken' => CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6]),
                ];
            }
        }

        usort($found, fn (array $a, array $b) => strcmp($b['name'], $a['name']));

        return $found;
    }

    /** Only a name from backups() - never a path the browser made up. */
    public function exists(string $name): bool
    {
        return preg_match(self::FILE_PATTERN, $name) === 1 && $this->disk()->exists(self::DIR.'/'.$name);
    }

    public function path(string $name): string
    {
        if (! $this->exists($name)) {
            throw new RuntimeException('No such backup.');
        }

        return self::DIR.'/'.$name;
    }

    public function delete(string $name): void
    {
        $this->disk()->delete($this->path($name));
    }

    /** Whether a backup is being made right now (by the daily task or Backup now). */
    public function running(): bool
    {
        $since = now()->subMinutes(self::RUNNING_MINUTES)->getTimestamp();

        foreach ($this->disk()->directories(self::DIR) as $dir) {
            if (str_starts_with(basename($dir), '.part-') && $this->lastTouched($dir) >= $since) {
                return true;
            }
        }

        return false;
    }

    /**
     * A new backup's cursor: its name and the databases to take.
     *
     * @return array<string, mixed>
     */
    public function start(): array
    {
        $stamp = now()->format('Y-m-d-His');
        $this->disk()->makeDirectory(self::DIR.'/.part-'.$stamp);

        return [
            'stamp' => $stamp,
            'databases' => array_map(fn (array $db) => ['connection' => $db['connection'], 'name' => $db['name']], $this->backup->databases()),
            'index' => 0,
            'from' => null,
            'begun' => false,
            'done' => false,
            'file' => null,
        ];
    }

    /**
     * Works on the backup for about $seconds, then returns where it got to.
     * The step after the last database zips the files and deletes old backups.
     *
     * @param  array<string, mixed>  $cursor
     * @return array<string, mixed>
     */
    public function step(array $cursor, int $seconds = 8): array
    {
        $part = self::DIR.'/.part-'.$cursor['stamp'];

        if (! $this->disk()->exists($part)) {
            throw new RuntimeException('The backup’s working folder is gone; start a new backup.');
        }

        $stopAt = microtime(true) + $seconds;

        while ($cursor['index'] < count($cursor['databases'])) {
            $db = $cursor['databases'][$cursor['index']];
            $piece = $this->backup->step($db['connection'], $cursor['begun'] ? $cursor['from'] : null);

            $file = $this->disk()->path($part.'/'.$this->sqlName($db['name']));
            if (file_put_contents($file, $piece['sql'], FILE_APPEND | LOCK_EX) === false) {
                throw new RuntimeException('Could not write the backup file. Is the server’s disk full?');
            }

            if ($piece['next'] === null) {
                $cursor['index']++;
                $cursor['from'] = null;
                $cursor['begun'] = false;
            } else {
                $cursor['from'] = $piece['next'];
                $cursor['begun'] = true;
            }

            if (microtime(true) >= $stopAt) {
                return $cursor;
            }
        }

        $cursor['file'] = $this->zip($cursor['stamp'], array_column($cursor['databases'], 'name'));
        $cursor['done'] = true;
        $this->prune();

        return $cursor;
    }

    /** "Database 2 of 3" for the Daily tasks table and the card. */
    public function progress(array $cursor): string
    {
        $count = count($cursor['databases']);

        return $cursor['index'] >= $count
            ? __('Making the .zip file')
            : __('Saving database :at of :count', ['at' => $cursor['index'] + 1, 'count' => $count]);
    }

    /** A backup that stopped part way: its working folder goes. */
    public function abandon(array $cursor): void
    {
        if (isset($cursor['stamp']) && preg_match('/^[\d-]+$/D', (string) $cursor['stamp'])) {
            $this->disk()->deleteDirectory(self::DIR.'/.part-'.$cursor['stamp']);
        }
    }

    /**
     * Deletes backups older than the days to keep - never the newest one -
     * and the working folders of backups that stopped. Returns how many
     * backups were deleted.
     */
    public function prune(): int
    {
        $cutoff = now()->subDays($this->settings()['keep_days']);
        $deleted = 0;

        foreach (array_slice($this->backups(), 1) as $backup) {
            if ($backup['taken']->lt($cutoff)) {
                $this->disk()->delete(self::DIR.'/'.$backup['name']);
                $deleted++;
            }
        }

        $abandoned = now()->subMinutes(self::ABANDONED_MINUTES)->getTimestamp();

        foreach ($this->disk()->directories(self::DIR) as $dir) {
            if (str_starts_with(basename($dir), '.part-') && $this->lastTouched($dir) < $abandoned) {
                $this->disk()->deleteDirectory($dir);
            }
        }

        foreach ($this->disk()->files(self::DIR) as $path) {
            if (str_starts_with(basename($path), '.part-') && $this->disk()->lastModified($path) < $abandoned) {
                $this->disk()->delete($path);
            }
        }

        return $deleted;
    }

    /** @param  list<string>  $names */
    private function zip(string $stamp, array $names): string
    {
        $part = self::DIR.'/.part-'.$stamp;
        $name = 'backup-'.$stamp.'.zip';
        // Made under a hidden name and renamed when complete, so a zip cut
        // off half way is never listed or downloaded.
        $working = $this->disk()->path(self::DIR.'/.part-'.$stamp.'.zip');

        $zip = new ZipArchive;
        if ($zip->open($working, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not make the .zip file.');
        }

        foreach ($names as $db) {
            $sql = $this->sqlName($db);
            $file = $this->disk()->path($part.'/'.$sql);

            if (is_file($file)) {
                $zip->addFile($file, $sql);
            }
        }

        if (! $zip->close()) {
            throw new RuntimeException('Could not make the .zip file. Is the server’s disk full?');
        }

        if (! rename($working, $this->disk()->path(self::DIR.'/'.$name))) {
            throw new RuntimeException('Could not save the .zip file.');
        }

        $this->disk()->deleteDirectory($part);

        return $name;
    }

    private function sqlName(string $database): string
    {
        return preg_replace('/[^A-Za-z0-9_.-]/', '_', $database).'.sql';
    }

    /** The newest change inside a working folder (or the folder itself). */
    private function lastTouched(string $dir): int
    {
        $latest = (int) @filemtime($this->disk()->path($dir));

        foreach ($this->disk()->files($dir) as $file) {
            $latest = max($latest, (int) $this->disk()->lastModified($file));
        }

        return $latest;
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
