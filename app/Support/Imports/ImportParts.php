<?php

namespace App\Support\Imports;

/**
 * A sheet's rows cut into parts for an import that writes them one short
 * request at a time (owner, 2026-11-14: a sheet over 200 rows goes in parts
 * of 200, as the fee payments import does). See
 * App\Livewire\Concerns\ImportsInParts for the page's side.
 */
final class ImportParts
{
    /** About how many rows one request imports. */
    public const SIZE = 200;

    /**
     * Rows in parts of about $size, the rows of one $key always in one part
     * (one person's day, so a repeat is still caught as a repeat). A key
     * whose rows are more than $size makes one bigger part. Sheet order.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  callable(array<string, mixed>): string  $key
     * @return list<list<array<string, mixed>>>
     */
    public static function of(array $rows, callable $key, int $size = self::SIZE): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $groups[$key($row)][] = $row;
        }

        $parts = [];
        $part = [];

        foreach ($groups as $group) {
            if ($part !== [] && count($part) + count($group) > $size) {
                $parts[] = $part;
                $part = [];
            }

            array_push($part, ...$group);
        }

        if ($part !== []) {
            $parts[] = $part;
        }

        return $parts;
    }
}
