<?php

namespace App\Support\Content;

use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every word the application says, kept in one JSON file (M22-08).
 *
 * `storage/app/content/en.json` is a plain key => value list: the key is the
 * sentence as the code writes it (`__('Fee setup')`), the value is what the
 * screen shows. One key, every screen: "Save" is in the file once, and
 * changing it there changes every Save button. The file is in storage, so an
 * update package (which never carries storage) cannot overwrite it.
 *
 * `resources/content/pages.json` ships with the code, written by
 * `content:scan`: page => the keys said on it. It is how Settings → Content
 * lists a page's words, and how a deploy brings new keys into en.json.
 *
 * No database on the way: a request reads a compiled PHP copy of the keys the
 * school has changed (opcache keeps it in memory), checked against the JSON
 * file's time, so an edit made by hand over FTP shows on the next page.
 */
class UiTextStore
{
    /** @var array<string, string>|null source => the school's wording, changed keys only */
    private ?array $overrides = null;

    /** Also remembers a page's strings, for the in-place editor. */
    private bool $collecting = false;

    /** @var array<string, bool> source => has :placeholders */
    private array $seen = [];

    private string $dir;

    /** @var array<string, true>|null every key the scanner found in the code */
    private ?array $catalogue = null;

    public function __construct()
    {
        // Tests write their own file and start from nothing every time; the
        // school's file is never touched by the suite.
        if (app()->runningUnitTests()) {
            $this->dir = storage_path('framework/testing/content');
            foreach (['en.json', 'compiled.php', 'pages.json'] as $file) {
                @unlink($this->dir.'/'.$file);
            }
        } else {
            $this->dir = storage_path('app/content');
        }
    }

    // ------------------------------------------------------------- the files

    public function file(): string
    {
        return $this->dir.'/en.json';
    }

    public function pagesFile(): string
    {
        return app()->runningUnitTests() ? $this->dir.'/pages.json' : resource_path('content/pages.json');
    }

    private function compiledFile(): string
    {
        return $this->dir.'/compiled.php';
    }

    // ----------------------------------------------------------- reading

    /** The school's wording for this string, or null to use the code's. */
    public function override(string $source): ?string
    {
        return $this->overrides()[$source] ?? null;
    }

    /** @return array<string, string> source => wording, only the changed ones */
    public function overrides(): array
    {
        if ($this->overrides !== null) {
            return $this->overrides;
        }

        try {
            $this->overrides = $this->compiled();
        } catch (Throwable) {
            // An unreadable or half-written file: the application speaks its
            // own words and carries on.
            $this->overrides = [];
        }

        return $this->overrides;
    }

    /**
     * Every key in the file and what it says now.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        $this->ensureFile();

        return $this->readJson($this->file());
    }

    /**
     * Page => the keys said on it, as the scanner filed them.
     *
     * @return array<string, list<string>>
     */
    public function pages(): array
    {
        $path = $this->pagesFile();

        if (! is_file($path)) {
            return [];
        }

        $pages = json_decode((string) file_get_contents($path), true);

        return is_array($pages) ? $pages : [];
    }

    /**
     * Key => the pages it is said on.
     *
     * @return array<string, list<string>>
     */
    public function pagesByKey(): array
    {
        $out = [];

        foreach ($this->pages() as $page => $keys) {
            foreach ($keys as $key) {
                $out[$key][] = $page;
            }
        }

        return $out;
    }

    public static function hasPlaceholders(string $source): bool
    {
        return (bool) preg_match('/:[a-zA-Z_]+/', $source);
    }

    /**
     * May the school change this text? (owner, 2026-12-15)
     *
     * Only fixed words written in the code, found by `content:scan`. Never a
     * text the ERP fills in (a :date, a :count, a :name - somebody would type
     * over the date), and never data from the database that happens to pass
     * through __() (a store's name, a fee head). Not from the pencil, not from
     * the list, not from an import, not from a hand edit of the JSON file.
     *
     * Before the first scan there is no list, and only the first rule holds.
     */
    public function editable(string $source): bool
    {
        // No letter at all ("2026-27", "₹", "10:30") is a value, not words.
        if ($source === '' || self::hasPlaceholders($source) || ! preg_match('/\p{L}/u', $source)) {
            return false;
        }

        $this->catalogue ??= array_fill_keys(array_merge(...array_values($this->pages() ?: [[]])), true);

        return $this->catalogue === [] || isset($this->catalogue[$source]);
    }

    // ----------------------------------------------------------- writing

    /**
     * Set what a key says. The code's own words typed back mean "no change".
     *
     * @return string what the screen says now
     */
    public function set(string $source, string $value): string
    {
        $value = trim($value);

        if (! $this->editable($source)) {
            return $this->override($source) ?? $source;
        }

        $this->write(function (array $texts) use ($source, $value) {
            $was = $texts[$source] ?? $source;
            $texts[$source] = $value;

            if ($was !== $value) {
                $this->logChange($source, $was, $value);
            }

            return $texts;
        });

        return $value;
    }

    /** Back to the words the application ships with. */
    public function restore(string $source): void
    {
        $this->set($source, $source);
    }

    /**
     * Many keys at once (an imported file). A key that is not editable() is
     * left out.
     *
     * @param  array<string, string>  $map
     * @return int how many keys now say something different
     */
    public function setMany(array $map): int
    {
        $changed = 0;

        $this->write(function (array $texts) use ($map, &$changed) {
            foreach ($map as $source => $value) {
                $value = trim($value);

                if (! $this->editable($source)) {
                    continue;
                }

                if (($texts[$source] ?? $source) !== $value) {
                    $changed++;
                }

                $texts[$source] = $value;
            }

            return $texts;
        });

        if ($changed > 0) {
            app(ActivityLogger::class)->log(
                ActivityLog::UPDATED,
                $changed.' screen texts changed from an imported JSON file',
                subjectLabel: 'Screen text',
            );
        }

        return $changed;
    }

    /**
     * Bring the file in line with the code: add every editable key the code
     * says now, keep every value, and take out what may never be changed (a
     * key with :placeholders, data that is not in the code). With $prune,
     * also drop keys the code no longer says that were never changed.
     *
     * @return array{added: int, pruned: int}
     */
    public function sync(bool $prune = false): array
    {
        $result = ['added' => 0, 'pruned' => 0];
        $known = array_fill_keys(array_merge(...array_values($this->pages() ?: [[]])), true);

        $this->catalogue = null;

        $this->write(function (array $texts) use ($known, $prune, &$result) {
            foreach ($texts as $key => $_) {
                if (! $this->editable($key)) {
                    unset($texts[$key]);
                    $result['pruned']++;
                }
            }

            foreach ($known as $key => $_) {
                if ($this->editable($key) && ! array_key_exists($key, $texts)) {
                    $texts[$key] = $key;
                    $result['added']++;
                }
            }

            if ($prune && $known !== []) {
                foreach ($texts as $key => $value) {
                    if (! isset($known[$key]) && $value === $key) {
                        unset($texts[$key]);
                        $result['pruned']++;
                    }
                }
            }

            return $texts;
        });

        return $result;
    }

    /** After a save, so the rest of this request already says the new thing. */
    public function forget(): void
    {
        $this->overrides = null;
        clearstatcache();
    }

    // ------------------------------------------------- what this page says

    /**
     * Start noting every string the page asks for.
     *
     * Only switched on for a super admin who has turned text editing on, so
     * an ordinary request notes nothing and costs nothing.
     */
    public function collect(bool $on = true): void
    {
        $this->collecting = $on;
    }

    public function isCollecting(): bool
    {
        return $this->collecting;
    }

    public function saw(string $source): void
    {
        if (! $this->collecting || $source === '' || isset($this->seen[$source])) {
            return;
        }

        $this->seen[$source] = self::hasPlaceholders($source);
    }

    /**
     * What this page said, as the in-place editor needs it: the words on
     * screen, and the key they came from.
     *
     * Only editable() keys: a text the ERP fills in ("by 08/12/2026") or data
     * from the database never gets a pencil (owner, 2026-12-15).
     *
     * @return list<array{text: string, source: string}>
     */
    public function onThisPage(): array
    {
        $rows = [];

        foreach ($this->seen as $source => $placeholders) {
            if (! $placeholders && $this->editable($source)) {
                $rows[] = ['text' => $this->override($source) ?? $source, 'source' => $source];
            }
        }

        return $rows;
    }

    // ------------------------------------------------------------ inside

    /**
     * The changed keys, from the compiled copy while it matches the JSON
     * file and the page list; rebuilt when either has moved.
     *
     * @return array<string, string>
     */
    private function compiled(): array
    {
        $file = $this->file();
        $pages = $this->pagesFile();
        $pagesTime = is_file($pages) ? (int) filemtime($pages) : 0;

        if (is_file($file) && is_file($this->compiledFile())) {
            $copy = include $this->compiledFile();

            if (is_array($copy)
                && ($copy['time'] ?? null) === (int) filemtime($file)
                && ($copy['size'] ?? null) === (int) filesize($file)
                && ($copy['pages'] ?? null) === $pagesTime) {
                return $copy['texts'];
            }
        }

        $this->ensureFile();

        // A deploy brought a new page list (or this is the first read on this
        // server): every new key goes into the file.
        $copy = is_file($this->compiledFile()) ? include $this->compiledFile() : null;

        if (! is_array($copy) || ($copy['pages'] ?? null) !== $pagesTime) {
            $this->sync();
        }

        return $this->compile();
    }

    /** @return array<string, string> */
    private function compile(): array
    {
        $texts = array_filter(
            $this->readJson($this->file()),
            // A hand edit of the file cannot change a text that is not editable.
            fn ($value, $key) => is_string($value) && $value !== $key && $this->editable($key),
            ARRAY_FILTER_USE_BOTH,
        );

        clearstatcache();
        $pages = $this->pagesFile();

        $copy = [
            'time' => (int) filemtime($this->file()),
            'size' => (int) filesize($this->file()),
            'pages' => is_file($pages) ? (int) filemtime($pages) : 0,
            'texts' => $texts,
        ];

        $tmp = $this->compiledFile().'.'.Str::random(6);
        file_put_contents($tmp, '<?php return '.var_export($copy, true).';'.PHP_EOL);
        @rename($tmp, $this->compiledFile());
        @unlink($tmp);

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($this->compiledFile(), true);
        }

        return $texts;
    }

    /**
     * The first time: every key the code says, plus whatever the school had
     * already reworded in the old `ui_texts` table (before the JSON file).
     */
    private function ensureFile(): void
    {
        if (is_file($this->file())) {
            return;
        }

        $this->write(function (array $texts) {
            foreach ($this->pages() as $keys) {
                foreach ($keys as $key) {
                    if ($this->editable($key)) {
                        $texts[$key] ??= $key;
                    }
                }
            }

            foreach ($this->fromOldTable() as $source => $value) {
                if ($this->editable($source)) {
                    $texts[$source] = $value;
                }
            }

            return $texts;
        });
    }

    /** @return array<string, string> */
    private function fromOldTable(): array
    {
        if (app()->runningUnitTests()) {
            return [];
        }

        try {
            if (! Schema::hasTable('ui_texts')) {
                return [];
            }

            return DB::table('ui_texts')->whereNotNull('value')->pluck('value', 'source')->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Read, change and write the file under a lock, so two people saving at
     * once never lose each other's words.
     *
     * @param  callable(array<string, string>): array<string, string>  $change
     */
    private function write(callable $change): void
    {
        if (! is_dir($this->dir)) {
            mkdir($this->dir, 0775, true);
        }

        $lock = fopen($this->dir.'/en.json.lock', 'c');
        flock($lock, LOCK_EX);

        try {
            clearstatcache();
            $texts = is_file($this->file()) ? $this->readJson($this->file()) : [];
            $texts = $change($texts);

            ksort($texts, SORT_NATURAL | SORT_FLAG_CASE);

            $json = json_encode(
                $texts === [] ? new \stdClass : $texts,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );

            $tmp = $this->file().'.'.Str::random(6);
            file_put_contents($tmp, $json.PHP_EOL);
            rename($tmp, $this->file());

            $this->forget();
            $this->compile();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string, string> */
    private function readJson(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);

        if (! is_array($data)) {
            return [];
        }

        return array_filter($data, fn ($value, $key) => is_string($key) && is_string($value), ARRAY_FILTER_USE_BOTH);
    }

    private function logChange(string $source, string $was, string $now): void
    {
        app(ActivityLogger::class)->log(
            ActivityLog::UPDATED,
            'Screen text changed: '.Str::limit($source, 60),
            changes: ['text' => ['from' => $was, 'to' => $now]],
            subjectLabel: 'Screen text',
        );
    }
}
