<?php

namespace App\Console\Commands;

use App\Models\UiText;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use SplFileInfo;
use Symfony\Component\Finder\Finder;

/**
 * Collect every word the application says into `ui_texts` (M22-08).
 *
 * The strings are already all written `__('…')` - 4,500 of them, from the
 * sign-in page to the last column heading - so this reads them out of the
 * source rather than asking anybody to type them again. It is safe to run
 * after every change: a string already in the table keeps whatever the school
 * reworded it to, and only where it was seen is refreshed.
 *
 * `--prune` removes rows for strings the code no longer says **and** nobody
 * has reworded. A rewording is never deleted by a scan; a string that came
 * back would come back with the school's words still on it.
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
                    $found[$string] ??= ['screens' => [], 'kind' => $this->kindOf($string)];
                    $found[$string]['screens'][$screen] = true;
                }
            }
        }

        if ($found === []) {
            $this->components->error('No strings found. Is this the application root?');

            return self::FAILURE;
        }

        $seen = [];
        $added = 0;
        $updated = 0;

        $existing = UiText::all()->keyBy('key_hash');

        foreach ($found as $source => $about) {
            $hash = UiText::hash($source);
            $seen[] = $hash;
            $screens = array_values(array_slice(array_keys($about['screens']), 0, 12));

            $row = $existing->get($hash);

            $attributes = [
                'source' => $source,
                'seen_on' => $screens,
                'kind' => $about['kind'],
                'has_placeholders' => (bool) preg_match('/:[a-zA-Z_]+/', $source),
            ];

            if ($row === null) {
                UiText::withoutEvents(fn () => UiText::create($attributes + ['key_hash' => $hash]));
                $added++;

                continue;
            }

            if ($row->seen_on !== $screens || $row->kind !== $attributes['kind']) {
                // Quietly: where a string is used is the scanner's note, not a
                // change anybody made, and the activity log is for people.
                UiText::withoutEvents(fn () => $row->update($attributes));
                $updated++;
            }
        }

        $this->components->twoColumnDetail('Strings the application says', (string) count($found));
        $this->components->twoColumnDetail('New', (string) $added);
        $this->components->twoColumnDetail('Re-filed', (string) $updated);
        $this->components->twoColumnDetail('Reworded by the school', (string) UiText::changed()->count());

        if ($this->option('prune')) {
            $gone = UiText::whereNotIn('key_hash', $seen)->whereNull('value')->count();

            UiText::withoutEvents(fn () => UiText::whereNotIn('key_hash', $seen)->whereNull('value')->delete());

            $this->components->twoColumnDetail('Forgotten (no longer said, never reworded)', (string) $gone);

            $kept = UiText::whereNotIn('key_hash', $seen)->count();

            if ($kept > 0) {
                $this->components->warn($kept.' reworded string(s) the code no longer says were kept.');
            }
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

        return array_values(array_unique($out));
    }

    /** "Fees · Fee setup" - how the list is read. */
    private function screenOf(SplFileInfo $file): string
    {
        $path = str_replace('\\', '/', $file->getPathname());
        $path = Str::after($path, str_replace('\\', '/', base_path()).'/');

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

        return Str::headline(Str::before(Str::after($path, 'app/'), '.php'));
    }

    /** A rough shape, so the list can be read: a button, a label, a sentence. */
    private function kindOf(string $string): string
    {
        return match (true) {
            str_ends_with($string, '?') => 'question',
            mb_strlen($string) > 90 => 'paragraph',
            str_ends_with($string, '.') => 'sentence',
            mb_strlen($string) <= 24 => 'label',
            default => 'text',
        };
    }
}
