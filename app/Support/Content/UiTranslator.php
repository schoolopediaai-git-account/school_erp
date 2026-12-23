<?php

namespace App\Support\Content;

use Illuminate\Translation\Translator;

/**
 * The translator, with the school's own wording in front of it (M22-08).
 *
 * Every user-facing string in this application is written `__('Fee setup')` -
 * the sentence is its own key, and with no language file behind it Laravel
 * hands back the sentence. That is the seam: if the school's JSON file
 * (storage/app/content/en.json) says something else for that key, this hands
 * back their wording instead, and no Blade file,
 * component or service had to be touched to make it so.
 *
 * `:placeholders` are replaced after the swap, so "Billed :count students" can
 * be reworded to ":count students billed" and still fill in.
 */
class UiTranslator extends Translator
{
    private ?UiTextStore $store = null;

    /** Inside plain(): our own sentences come back exactly as written. */
    private bool $plain = false;

    /**
     * Run $work with every one of our sentences returned as written in the
     * code - no rewording, no language file. For matching what a person
     * typed against both the school's wording and the original English (the
     * student import reads a sheet exported before a label was reworded).
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function plain(callable $work): mixed
    {
        $was = $this->plain;
        $this->plain = true;

        try {
            return $work();
        } finally {
            $this->plain = $was;
        }
    }

    public function get($key, array $replace = [], $locale = null, $fallback = true)
    {
        // "validation.required" and "pagination::previous" are language file
        // keys - the framework's and its packages' words, not this
        // application's own. A sentence we wrote has a space in it, or no dot.
        $ours = is_string($key)
            && ! str_contains($key, '::')
            && (str_contains($key, ' ') || ! str_contains($key, '.'));

        if (! $ours) {
            return parent::get($key, $replace, $locale, $fallback);
        }

        if ($this->plain) {
            return $this->makeReplacements($key, $replace);
        }

        $store = $this->store();

        $store->saw($key);

        $override = $store->override($key);

        if ($override === null) {
            return parent::get($key, $replace, $locale, $fallback);
        }

        return $this->makeReplacements($override, $replace);
    }

    private function store(): UiTextStore
    {
        return $this->store ??= app(UiTextStore::class);
    }
}
