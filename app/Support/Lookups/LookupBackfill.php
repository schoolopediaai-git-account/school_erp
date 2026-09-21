<?php

namespace App\Support\Lookups;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Moves a plain text column onto a lookup id, for the migrations that turn a
 * hard-coded choice into a list the school manages.
 *
 * Each distinct stored value is matched to a row of the list - by the old
 * value mapped to a code, then by code, then by name, ignoring case. A value
 * the list does not have becomes the school's own row, so nothing typed into
 * a free-text box is lost on the way.
 *
 * Plain query builder only: a migration must not depend on today's models.
 */
class LookupBackfill
{
    /**
     * @param  array<string, string>  $map  old stored value => lookup code
     */
    public static function column(
        string $table,
        string $from,
        string $type,
        string $to,
        array $map = [],
        ?string $schoolColumn = 'school_id',
    ): void {
        $fallbackSchool = (int) (DB::table('schools')->min('id') ?? 0);

        $rows = DB::table($table)
            ->whereNotNull($from)
            ->where($from, '!=', '')
            ->select($schoolColumn ? [$from, $schoolColumn.' as school'] : [$from])
            ->distinct()
            ->get();

        foreach ($rows as $row) {
            $value = (string) $row->{$from};
            $school = $schoolColumn ? (int) $row->school : $fallbackSchool;
            $id = self::idFor($type, $value, $school, $map);

            DB::table($table)
                ->where($from, $value)
                ->when($schoolColumn, fn ($q) => $q->where($schoolColumn, $row->school))
                ->update([$to => $id]);
        }
    }

    /** @param array<string, string> $map */
    public static function idFor(string $type, string $value, int $school, array $map = []): int
    {
        $candidates = DB::table('lookups')
            ->where('type', $type)
            ->whereIn('school_id', array_unique([0, $school]))
            ->get(['id', 'code', 'name']);

        $wanted = $map[$value] ?? null;
        $lower = mb_strtolower(trim($value));

        $found = ($wanted ? $candidates->firstWhere('code', $wanted) : null)
            ?? $candidates->first(fn ($c) => mb_strtolower($c->code) === $lower)
            ?? $candidates->first(fn ($c) => mb_strtolower($c->name) === $lower);

        if ($found) {
            return (int) $found->id;
        }

        // Somebody typed it; keep it as the school's own value.
        $code = self::code($value, $candidates->pluck('code')->all());

        return (int) DB::table('lookups')->insertGetId([
            'school_id' => $school,
            'type' => $type,
            'code' => $code,
            'name' => Str::limit(trim($value), 120, ''),
            'sort_order' => ((int) $candidates->count() + 1) * 10,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @param list<string> $taken */
    public static function code(string $name, array $taken): string
    {
        $base = Str::of(Str::ascii($name))->upper()->replaceMatches('/[^A-Z0-9]+/', '_')->trim('_')->toString();
        $base = preg_match('/^[A-Z]/', $base) ? $base : 'V_'.$base;
        $base = rtrim(substr($base ?: 'VALUE', 0, 20), '_');

        $code = $base;
        for ($n = 2; in_array($code, $taken, true); $n++) {
            $code = rtrim(substr($base, 0, 20 - strlen((string) $n) - 1), '_').'_'.$n;
        }

        return $code;
    }

    /**
     * Built-in rows for a list: [code, name, maps_to?, board?].
     *
     * @param  list<array{0: string, 1: string, 2?: string|null, 3?: string|null}>  $rows
     */
    public static function seed(string $type, array $rows): void
    {
        $order = (int) DB::table('lookups')->where(['school_id' => 0, 'type' => $type])->max('sort_order');
        $now = now();

        foreach ($rows as $row) {
            DB::table('lookups')->insertOrIgnore([
                'school_id' => 0,
                'board_code' => $row[3] ?? null,
                'type' => $type,
                'code' => $row[0],
                'name' => $row[1],
                'maps_to' => $row[2] ?? null,
                'sort_order' => $order += 10,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
