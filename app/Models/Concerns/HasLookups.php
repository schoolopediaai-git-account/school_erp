<?php

namespace App\Models\Concerns;

use App\Support\Lookups\LookupCatalogue;

/**
 * Lets a model hold lookup ids in its columns while every caller keeps speaking
 * codes (ADR-017).
 *
 * `$student->religion_code` reads and writes `religion_id`. The form, the
 * seeder, the factory, the future API and the import all stay on `HIN` - the
 * translation happens in exactly one place, here.
 *
 * The map is `virtual attribute => [lookup type, real column]`.
 */
trait HasLookups
{
    /** @return array<string, array{0: string, 1: string}> */
    abstract public static function lookupAttributes(): array;

    public function getAttribute($key)
    {
        $map = static::lookupAttributes();

        if (isset($map[$key])) {
            return app(LookupCatalogue::class)->code($this->getAttributes()[$map[$key][1]] ?? null);
        }

        return parent::getAttribute($key);
    }

    public function setAttribute($key, $value)
    {
        $map = static::lookupAttributes();

        if (isset($map[$key])) {
            [$type, $column] = $map[$key];

            return parent::setAttribute($column, app(LookupCatalogue::class)->id($type, $value));
        }

        return parent::setAttribute($key, $value);
    }

    /** What a person reads: "Hindu", not "HIN". */
    public function lookupLabel(string $attribute): ?string
    {
        $map = static::lookupAttributes();

        return isset($map[$attribute])
            ? app(LookupCatalogue::class)->label($this->getAttributes()[$map[$attribute][1]] ?? null)
            : null;
    }
}
