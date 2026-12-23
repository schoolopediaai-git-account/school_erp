<?php

namespace App\Support\Navigation;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Settings -> Menu order (owner, 2026-12-04): the school's own order for the
 * pages inside each main menu group, and for the pages inside a dropdown.
 * A page moves only within its own group - never to another group - so the
 * order is stored one page at a time: its key and its place.
 *
 * A page's key is its route and the address it opens (`accounts.reports?report=cash`),
 * not its label: Content can reword a label, and the key must not move when
 * it does. A page inside a dropdown is keyed under the dropdown
 * (`accounts.daybook>accounts.reports?report=cash`). If the same key turns up
 * twice (Bank accounts is under System and Accounts) the second is `#2`.
 *
 * A page with no saved place (one added after the order was saved) comes
 * after the arranged ones, in the shipped order. The order is the school's -
 * everyone's sidebar shows it - and whoever holds ABILITY sets it: the
 * principal by default, any role or person it is ticked for (owner,
 * 2026-12-11; it was the principal's role alone).
 */
class MenuOrder
{
    public const ABILITY = 'settings.menu-order';

    /** @var array<string, int>|null saved places, per request */
    private static ?array $positions = null;

    /**
     * Menu::sections() with a `key` on every page and on every page of a dropdown.
     *
     * @param  array<string, list<array<string, mixed>>>  $sections
     * @return array<string, list<array<string, mixed>>>
     */
    public static function keyed(array $sections): array
    {
        $seen = [];
        $unique = function (string $key) use (&$seen): string {
            $seen[$key] = ($seen[$key] ?? 0) + 1;

            return $seen[$key] === 1 ? $key : $key.'#'.$seen[$key];
        };

        foreach ($sections as $heading => $items) {
            foreach ($items as $i => $item) {
                $key = $unique(self::keyOf($item));
                $sections[$heading][$i]['key'] = $key;

                foreach ($item['children'] ?? [] as $j => $kid) {
                    $sections[$heading][$i]['children'][$j]['key'] = $unique($key.'>'.self::keyOf($kid));
                }
            }
        }

        return $sections;
    }

    /**
     * The sections in the school's order: each group's pages, and each
     * dropdown's pages, sorted by their saved places.
     *
     * @param  array<string, list<array<string, mixed>>>  $sections
     * @return array<string, list<array<string, mixed>>>
     */
    public static function apply(array $sections): array
    {
        $sections = self::keyed($sections);
        $positions = self::positions();

        if ($positions === []) {
            return $sections;
        }

        foreach ($sections as $heading => $items) {
            foreach ($items as $i => $item) {
                if (! empty($item['children'])) {
                    $items[$i]['children'] = self::sort($item['children'], $positions);
                }
            }

            $sections[$heading] = self::sort($items, $positions);
        }

        return $sections;
    }

    /**
     * Saves one list's order: every key gets its place, 1 onwards. The keys
     * must all be pages of one group, or all pages of one dropdown - a page
     * never moves to another group.
     *
     * @param  list<string>  $keys
     */
    public static function save(array $keys, ?int $userId): void
    {
        $now = now();

        DB::transaction(function () use ($keys, $userId, $now) {
            foreach (array_values($keys) as $place => $key) {
                DB::table('menu_orders')->updateOrInsert(
                    ['item_key' => $key],
                    ['position' => $place + 1, 'updated_by' => $userId, 'updated_at' => $now, 'created_at' => $now],
                );
            }
        });

        self::$positions = null;
    }

    /**
     * Forgets the saved places of these pages, so they go back to the shipped order.
     *
     * @param  list<string>  $keys
     */
    public static function forget(array $keys): void
    {
        DB::table('menu_orders')->whereIn('item_key', $keys)->delete();
        self::$positions = null;
    }

    /** @return array<string, int> */
    public static function positions(): array
    {
        if (self::$positions !== null) {
            return self::$positions;
        }

        try {
            return self::$positions = DB::table('menu_orders')->pluck('position', 'item_key')
                ->map(fn ($position) => (int) $position)->all();
        } catch (QueryException) {
            // Not migrated yet (an update half-way): the shipped order.
            return self::$positions = [];
        }
    }

    /** Clears the per-request copy (tests, and after a save). */
    public static function flush(): void
    {
        self::$positions = null;
    }

    /** @param array<string, mixed> $item */
    private static function keyOf(array $item): string
    {
        $key = (string) ($item['route'] ?? '');
        $params = $item['params'] ?? [];

        if ($params !== []) {
            ksort($params);
            $key .= '?'.http_build_query($params);
        }

        return $key !== '' ? $key : 'label:'.($item['label'] ?? '');
    }

    /**
     * Arranged pages first, by place; the rest after them, as shipped.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, int>  $positions
     * @return list<array<string, mixed>>
     */
    private static function sort(array $items, array $positions): array
    {
        $ranked = [];

        foreach (array_values($items) as $i => $item) {
            $ranked[] = [$positions[$item['key']] ?? PHP_INT_MAX, $i, $item];
        }

        usort($ranked, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_column($ranked, 2);
    }
}
