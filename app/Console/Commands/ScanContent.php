<?php

namespace App\Console\Commands;

use App\Support\Content\UiTextStore;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use SplFileInfo;
use Symfony\Component\Finder\Finder;

/**
 * Collect every word the application says, page by page (M22-08).
 *
 * Writes `resources/content/pages.json` (page => the keys said on it) and adds
 * every new key to the school's JSON file (storage/app/content/en.json) with
 * the code's own words as its value.
 *
 * The strings are already all written `__('…')` - 4,500 of them, from the
 * sign-in page to the last column heading - so this reads them out of the
 * source rather than asking anybody to type them again. It is safe to run
 * after every change: a key already in the file keeps whatever the school
 * changed it to.
 *
 * `--prune` removes keys the code no longer says **and** nobody has changed.
 * A rewording is never deleted by a scan; a string that came back would come
 * back with the school's words still on it.
 */
class ScanContent extends Command
{
    protected $signature = 'content:scan {--prune : Also forget strings the code no longer says}';

    protected $description = 'Read every __() string in the application into the editable content list';

    /** Where to look, and what to call what is found there. */
    private const PLACES = [
        'resources/views' => 'blade',
        'app/Livewire' => 'php',
        'app/Support' => 'php',
        'app/Services' => 'php',
        'app/Http' => 'php',
        'app/Models' => 'php',
        'app/Console' => 'php',
        'app/Exceptions' => 'php',
        'app/Notifications' => 'php',
        'app/Jobs' => 'php',
        'app/Rules' => 'php',
        'app/Listeners' => 'php',
        'app/Events' => 'php',
    ];

    public function handle(): int
    {
        $found = [];

        foreach (self::PLACES as $path => $_) {
            $full = base_path($path);

            if (! is_dir($full)) {
                continue;
            }

            foreach (Finder::create()->files()->in($full)->name('*.php') as $file) {
                $screen = $this->screenOf($file);

                foreach ($this->stringsIn($file->getContents()) as $string) {
                    $found[$string] ??= ['screens' => []];
                    $found[$string]['screens'][$screen] = true;
                }
            }
        }

        if ($found === []) {
            $this->components->error('No strings found. Is this the application root?');

            return self::FAILURE;
        }

        // page => its keys, sorted, so a diff of the file reads as a change list.
        $pages = [];

        foreach ($found as $source => $about) {
            foreach (array_keys($about['screens']) as $screen) {
                $pages[$screen][] = $source;
            }
        }

        ksort($pages, SORT_NATURAL | SORT_FLAG_CASE);

        foreach ($pages as &$keys) {
            sort($keys, SORT_NATURAL | SORT_FLAG_CASE);
        }
        unset($keys);

        $store = app(UiTextStore::class);
        $path = $store->pagesFile();

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, json_encode($pages, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL);

        $result = $store->sync((bool) $this->option('prune'));
        $all = $store->all();
        $changed = count(array_filter($all, fn ($value, $key) => $value !== $key, ARRAY_FILTER_USE_BOTH));

        $this->components->twoColumnDetail('Strings the application says', (string) count($found));
        $this->components->twoColumnDetail('Pages', (string) count($pages));
        $this->components->twoColumnDetail('New keys added to the JSON file', (string) $result['added']);
        $this->components->twoColumnDetail('Changed by the school', (string) $changed);

        if ($this->option('prune')) {
            $this->components->twoColumnDetail('Forgotten (no longer said, never changed)', (string) $result['pruned']);
        }

        return self::SUCCESS;
    }

    /**
     * Every `__('…')`, `@lang('…')` and `trans_choice('…')` in a file.
     *
     * Single and double quoted, with the usual escapes undone. A string built
     * from a variable cannot be collected and is not meant to be - those are
     * data, not the application's own words.
     *
     * @return list<string>
     */
    private function stringsIn(string $code): array
    {
        $out = [];

        // __('…') / @lang('…') / trans_choice('…') with a quoted first argument.
        preg_match_all(
            '/(?:__|@lang|trans_choice|trans)\(\s*(\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")/s',
            $code,
            $matches,
            PREG_SET_ORDER,
        );

        foreach ($matches as $match) {
            $raw = $match[2] ?? '';
            $string = $raw !== ''
                ? str_replace(["\\'", '\\\\'], ["'", '\\'], $raw)
                : str_replace(['\\"', '\\\\'], ['"', '\\'], $match[3] ?? '');

            $string = trim($string);

            // A key with a dot and no space belongs to a language file.
            if ($string === '' || (! str_contains($string, ' ') && str_contains($string, '.'))) {
                continue;
            }

            $out[] = $string;
        }

        return array_values(array_unique([...$out, ...$this->wordsConstants($code)]));
    }

    /**
     * The sentences inside every constant marked `#[Words]`.
     *
     * Those labels are shown through `__($label)`, which this scanner cannot
     * follow, so the mark is how they reach the list. Codes are skipped: a
     * string must have a capital letter or a space, and a dotted key with no
     * space (`fees.collect`) or a snake_case name is never a sentence.
     *
     * @return list<string>
     */
    private function wordsConstants(string $code): array
    {
        if (! str_contains($code, '#[Words]')) {
            return [];
        }

        $out = [];

        preg_match_all('/#\[Words\]\s*(?:(?:public|private|protected|final)\s+)*const\s+(?:\w+\s+)?\w+\s*=\s*/', $code, $marks, PREG_OFFSET_CAPTURE);

        foreach ($marks[0] as [$mark, $offset]) {
            $at = $offset + strlen($mark);
            // A list, or one string on its own (`const HEADING = 'Why not imported';`).
            $body = ($code[$at] ?? '') === '['
                ? $this->bracketBody($code, $at)
                : (string) strstr(substr($code, $at), ';', true);
            // A comment inside the list is the developer talking, not the screen.
            $body = (string) preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', $body);

            preg_match_all('/\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"/s', $body, $strings, PREG_SET_ORDER);

            foreach ($strings as $match) {
                $string = ($match[1] ?? '') !== ''
                    ? str_replace(["\\'", '\\\\'], ["'", '\\'], $match[1])
                    : str_replace(['\\"', '\\\\'], ['"', '\\'], $match[2] ?? '');
                $string = trim($string);

                $sentence = $string !== ''
                    && preg_match('/[A-Za-z]/', $string)
                    && (str_contains($string, ' ') || preg_match('/[A-Z]/', $string))
                    && (str_contains($string, ' ') || ! preg_match('/[._\/:]/', $string));

                if ($sentence) {
                    $out[] = $string;
                }
            }
        }

        return $out;
    }

    /** What sits between the "[" at $open and the "]" that closes it. */
    private function bracketBody(string $code, int $open): string
    {
        $depth = 0;
        $length = strlen($code);

        for ($i = $open; $i < $length; $i++) {
            $char = $code[$i];

            if ($char === "'" || $char === '"') {
                for ($i++; $i < $length && $code[$i] !== $char; $i++) {
                    if ($code[$i] === '\\') {
                        $i++;
                    }
                }

                continue;
            }

            if ($char === '[') {
                $depth++;
            } elseif ($char === ']' && --$depth === 0) {
                return substr($code, $open + 1, $i - $open - 1);
            }
        }

        return '';
    }

    /** "Fees · Fee setup" - how the list is read. */
    private function screenOf(SplFileInfo $file): string
    {
        $path = str_replace('\\', '/', $file->getPathname());
        $path = Str::after($path, str_replace('\\', '/', base_path()).'/');

        // Strings that moved out of a view but are still said on its screen.
        // The sign-in words live in one class so the app shows them too; the
        // school still finds them under the sign-in page.
        $exact = [
            'app/Support/Auth/SignInScreen.php' => 'Sign in · Login',
        ];

        if (isset($exact[$path])) {
            return $exact[$path];
        }

        $known = [
            'resources/views/livewire/' => '',
            'resources/views/components/' => 'Shared · ',
            'resources/views/auth/' => 'Sign in · ',
            'resources/views/pdf/' => 'Printing · ',
            'app/Livewire/' => '',
        ];

        foreach ($known as $prefix => $label) {
            if (str_starts_with($path, $prefix)) {
                $rest = Str::before(Str::after($path, $prefix), '.blade.php');
                $rest = Str::before($rest, '.php');

                return $label.collect(explode('/', $rest))
                    ->map(fn (string $part) => Str::headline(str_replace('-', ' ', $part)))
                    ->implode(' · ');
            }
        }

        return collect(explode('/', Str::before(Str::after($path, 'app/'), '.php')))
            ->map(fn (string $part) => Str::headline($part))
            ->implode(' · ');
    }
}
