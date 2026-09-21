<?php

namespace App\Support\Lookups;

use App\Exceptions\DomainRefusal;

/**
 * One choice from a list whose values the code branches on: the school's
 * value, and the built-in behaviour it has (lookups.maps_to).
 *
 * A caller that names the school's value (a screen) gets that value's
 * behaviour. A caller that names only a behaviour (a seeder, the API, older
 * code - `'status' => 'ACTIVE'`) gets the value of that code, or the first one
 * that behaves like it - unless the record already holds a value that behaves
 * that way, which it keeps. A caller that names neither keeps what the record
 * has, and a new record gets the default.
 */
class LookupChoice
{
    /**
     * @return array{0: string, 1: string}|null [value code, behaviour]
     *
     * @throws DomainRefusal when the value is not on the list
     */
    public static function resolve(
        string $type,
        ?string $code,
        ?string $behaviour,
        ?string $currentCode,
        ?string $currentBehaviour,
        ?string $default,
        string $field,
    ): ?array {
        $catalogue = app(LookupCatalogue::class);
        $refusal = __('That choice is not on the list. Pick another, or add it under Settings → Lists.');
        $code = trim((string) $code);

        if ($code !== '') {
            $mapped = $catalogue->mapsTo($type, $code);

            if ($mapped === null) {
                throw DomainRefusal::forField($field, $refusal);
            }

            return [$code, $mapped];
        }

        $behaviour = trim((string) $behaviour) ?: ($currentBehaviour ?? $default);

        if ($behaviour === null || $behaviour === '') {
            return null;
        }

        if ($currentCode && $catalogue->mapsTo($type, $currentCode) === $behaviour) {
            return [$currentCode, $behaviour];
        }

        $code = $catalogue->firstMappedTo($type, $behaviour);

        if ($code === null) {
            throw DomainRefusal::forField($field, $refusal);
        }

        return [$code, $behaviour];
    }

    /**
     * The same, written straight onto a model's attributes: the value's code
     * into `$codeAttribute` (a HasLookups attribute) and its behaviour into
     * `$behaviourColumn`. Leaves both alone when there is nothing to say.
     *
     * @param  array<string, mixed>  $data  what the caller sent
     * @param  array<string, mixed>  $attributes  what will be saved
     */
    public static function fill(
        array &$attributes,
        array $data,
        string $type,
        string $codeAttribute,
        string $behaviourColumn,
        ?object $record,
        ?string $default,
    ): void {
        $choice = self::resolve(
            $type,
            isset($data[$codeAttribute]) ? (string) $data[$codeAttribute] : null,
            isset($data[$behaviourColumn]) ? (string) $data[$behaviourColumn] : null,
            $record?->{$codeAttribute},
            $record?->{$behaviourColumn},
            $record ? null : $default,
            $codeAttribute,
        );

        if ($choice) {
            [$attributes[$codeAttribute], $attributes[$behaviourColumn]] = $choice;
        }
    }
}
