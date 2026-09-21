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

    /**
     * Lookup attributes whose value's built-in behaviour (lookups.maps_to) is
     * copied into a column the code branches on: `status_code => status`.
     *
     * @return array<string, string>
     */
    public static function lookupBehaviourColumns(): array
    {
        return [];
    }

    /**
     * The behaviour a new record starts with when the caller names neither
     * the value nor the behaviour - the column's own default.
     *
     * @return array<string, string>
     */
    public static function lookupBehaviourDefaults(): array
    {
        return [];
    }

    /**
     * Keeps each pair in step on save. A new value copies its behaviour; a
     * caller that only set the behaviour ('status' => 'ACTIVE' - a seeder, a
     * factory, older code) gets the value that behaves that way, unless the
     * record already holds one.
     */
    public static function bootHasLookups(): void
    {
        static::saving(function ($model) {
            $catalogue = app(LookupCatalogue::class);
            $map = static::lookupAttributes();

            foreach (static::lookupBehaviourColumns() as $attribute => $column) {
                [$type, $idColumn] = $map[$attribute];
                $code = $model->getAttribute($attribute);

                if ($model->isDirty($idColumn) && $code !== null) {
                    $model->setAttribute($column, $catalogue->mapsTo($type, $code) ?? $model->getAttributes()[$column] ?? null);

                    continue;
                }

                $behaviour = $model->getAttributes()[$column] ?? null;

                if (! $model->exists && $code === null && ($behaviour === null || $behaviour === '')) {
                    $behaviour = static::lookupBehaviourDefaults()[$attribute] ?? null;

                    if ($behaviour !== null) {
                        $model->setAttribute($column, $behaviour);
                    }
                }

                if ($behaviour !== null && $behaviour !== '' && ($code === null || $catalogue->mapsTo($type, $code) !== $behaviour)) {
                    $found = $catalogue->firstMappedTo($type, (string) $behaviour);

                    if ($found !== null) {
                        $model->setAttribute($attribute, $found);
                    }
                }
            }
        });
    }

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
