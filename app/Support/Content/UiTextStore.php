<?php

namespace App\Support\Content;

use App\Models\UiText;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The school's own wording, read once per request (M22-08).
 *
 * Only the strings somebody has actually changed are loaded - a school that
 * has reworded eleven things pays for eleven rows, not four and a half
 * thousand. The rest of the application's words come from the code, as they
 * always did.
 *
 * Deliberately not cached anywhere outside the request. A cache here buys one
 * query and costs an invalidation bug: somebody rewords a heading, the page
 * does not change, and they press Save again. One indexed read of a handful
 * of rows is cheaper than that conversation.
 */
class UiTextStore
{
    /** @var array<string, string>|null hash => the school's wording */
    private ?array $overrides = null;

    /** Also remembers a page's strings, for the in-place editor. */
    private bool $collecting = false;

    /** @var array<string, array{source: string, id: ?int, placeholders: bool}> */
    private array $seen = [];

    /** The school's wording for this string, or null to use the code's. */
    public function override(string $source): ?string
    {
        return $this->overrides()[UiText::hash($source)] ?? null;
    }

    /** @return array<string, string> */
    public function overrides(): array
    {
        if ($this->overrides !== null) {
            return $this->overrides;
        }

        try {
            $this->overrides = DB::table('ui_texts')
                ->whereNotNull('value')
                ->pluck('value', 'key_hash')
                ->all();
        } catch (Throwable) {
            // No table yet (a fresh database mid-migration), or no database at
            // all (a console command that does not need one). The application
            // speaks its own words and carries on.
            $this->overrides = [];
        }

        return $this->overrides;
    }

    /** After a save, so the rest of this request already says the new thing. */
    public function forget(): void
    {
        $this->overrides = null;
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

        $this->seen[$source] = [
            'source' => $source,
            // A string with :placeholders is not on the page as it is written,
            // so the editor cannot find it there; the list edits those.
            'placeholders' => (bool) preg_match('/:[a-zA-Z_]+/', $source),
        ];
    }

    /**
     * What this page said, as the in-place editor needs it: the words on
     * screen, and the string they came from.
     *
     * @return list<array{text: string, source: string}>
     */
    public function onThisPage(): array
    {
        $rows = [];

        foreach ($this->seen as $source => $entry) {
            if ($entry['placeholders']) {
                continue;
            }

            $rows[] = ['text' => $this->override($source) ?? $source, 'source' => $source];
        }

        return $rows;
    }
}
