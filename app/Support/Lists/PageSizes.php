<?php

namespace App\Support\Lists;

/**
 * "Rows a page": the one place every list with that dropdown reads its sizes
 * and the size it opens with (owner, 2026-12-02). The dropdown itself is
 * <x-rows-per-page>.
 */
final class PageSizes
{
    public const OPTIONS = [10, 25, 50, 100];

    public const DEFAULT = 10;

    /** A size the dropdown does not offer (from an address) is the default. */
    public static function valid(int $size, array $options = self::OPTIONS): int
    {
        return in_array($size, $options, true) ? $size : self::DEFAULT;
    }

    /**
     * @param  list<int>  $options
     * @return array<int, string>
     */
    public static function labels(array $options = self::OPTIONS): array
    {
        return array_combine($options, array_map('strval', $options));
    }
}
