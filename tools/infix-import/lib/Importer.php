<?php

namespace Tools\InfixImport;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What every step of the Infix import works through (tools/infix-import/README.md).
 *
 * The target database is the default connection; the Infix dump sits in a
 * second database on the same server ($src), read with plain cross-database
 * SQL: $im->s('sm_students') is `sophia_src`.`sm_students`.
 *
 * Id rule: students, families (= sm_parents), users, staff and academic
 * sessions keep their Infix ids, so steps join on them without a map. Only
 * what Infix keeps per year and this ERP keeps once (classes, sections,
 * subjects, fee heads ...) goes through a map table in the source database,
 * named zz_map_<thing> (old_id, new_id, ...), made by the step that owns it.
 */
final class Importer
{
    /** @var array<string, int|null> */
    private array $lookupCache = [];

    public function __construct(
        public readonly string $src,
        public readonly string $db,
        public readonly int $schoolId,
        private readonly Closure $out,
    ) {}

    /** A source table, fully named. */
    public function s(string $table): string
    {
        return '`'.$this->src.'`.`'.$table.'`';
    }

    public function log(string $message): void
    {
        ($this->out)($message);
    }

    /** Runs one statement and returns the rows it touched. */
    public function run(string $sql, array $bindings = []): int
    {
        return DB::affectingStatement($sql, $bindings);
    }

    /** @return list<object> */
    public function rows(string $sql, array $bindings = []): array
    {
        return DB::select($sql, $bindings);
    }

    public function value(string $sql, array $bindings = []): mixed
    {
        $row = DB::selectOne($sql, $bindings);

        return $row === null ? null : array_values((array) $row)[0];
    }

    /**
     * Empties target tables before a step fills them again, so a step can be
     * run twice. Foreign keys are off for the whole run (run.php).
     *
     * @param  list<string>  $tables
     */
    public function wipe(array $tables): void
    {
        foreach ($tables as $table) {
            DB::statement('DELETE FROM `'.$table.'`');
            DB::statement('ALTER TABLE `'.$table.'` AUTO_INCREMENT = 1');
        }
    }

    /**
     * Inserts many rows in chunks. Every row must have the same keys.
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    public function insert(string $table, iterable $rows, int $chunk = 1000): int
    {
        $count = 0;
        $batch = [];

        foreach ($rows as $row) {
            $batch[] = $row;

            if (count($batch) >= $chunk) {
                DB::table($table)->insert($batch);
                $count += count($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::table($table)->insert($batch);
            $count += count($batch);
        }

        return $count;
    }

    /**
     * (Re)creates a map table in the source database.
     *
     * @param  string  $columns  extra column definitions after old_id, new_id
     */
    public function makeMap(string $name, string $columns = ''): string
    {
        $table = $this->s('zz_map_'.$name);
        DB::statement("DROP TABLE IF EXISTS {$table}");
        DB::statement("CREATE TABLE {$table} (old_id BIGINT NOT NULL PRIMARY KEY, new_id BIGINT NULL".($columns !== '' ? ', '.$columns : '').', KEY (new_id))');

        return $table;
    }

    /** A map table made by an earlier step; fails loudly when it is missing. */
    public function map(string $name): string
    {
        $exists = $this->value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', [$this->src, 'zz_map_'.$name]);

        if ((int) $exists === 0) {
            throw new RuntimeException("Map zz_map_{$name} is missing - run the step that makes it first.");
        }

        return $this->s('zz_map_'.$name);
    }

    /**
     * A lookup's id by its code (school's own first, then the shared one).
     * Dropdowns come from the lookups table, never hard-coded lists.
     */
    public function lookup(string $type, string $code): ?int
    {
        $key = $type.'|code|'.$code;

        if (! array_key_exists($key, $this->lookupCache)) {
            $this->lookupCache[$key] = $this->value(
                'SELECT id FROM lookups WHERE type = ? AND code = ? AND school_id IN (0, ?) AND deleted_at IS NULL ORDER BY school_id DESC LIMIT 1',
                [$type, $code, $this->schoolId],
            );
        }

        return $this->lookupCache[$key] === null ? null : (int) $this->lookupCache[$key];
    }

    /** A lookup's id by its shown name, case and spaces ignored. */
    public function lookupByName(string $type, ?string $name): ?int
    {
        $name = trim((string) $name);

        if ($name === '') {
            return null;
        }

        $key = $type.'|name|'.mb_strtolower($name);

        if (! array_key_exists($key, $this->lookupCache)) {
            $this->lookupCache[$key] = $this->value(
                'SELECT id FROM lookups WHERE type = ? AND LOWER(TRIM(name)) = ? AND school_id IN (0, ?) AND deleted_at IS NULL ORDER BY school_id DESC LIMIT 1',
                [$type, mb_strtolower($name), $this->schoolId],
            );
        }

        return $this->lookupCache[$key] === null ? null : (int) $this->lookupCache[$key];
    }

    /** A lookup by name, added as this school's own when it is not there yet. */
    public function ensureLookup(string $type, string $name, ?string $code = null): int
    {
        $found = $this->lookupByName($type, $name);

        if ($found !== null) {
            return $found;
        }

        $code ??= strtoupper(substr(preg_replace('/[^A-Za-z0-9]+/', '_', trim($name)), 0, 20));
        $code = trim($code, '_') ?: 'X';
        $base = $code;
        $n = 2;

        while ($this->value('SELECT COUNT(*) FROM lookups WHERE school_id = ? AND type = ? AND code = ?', [$this->schoolId, $type, $code]) > 0) {
            $code = substr($base, 0, 17).'_'.$n++;
        }

        $sort = (int) $this->value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM lookups WHERE type = ?', [$type]);

        $id = DB::table('lookups')->insertGetId([
            'school_id' => $this->schoolId,
            'type' => $type,
            'code' => $code,
            'name' => trim($name),
            'sort_order' => $sort,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->lookupCache[$type.'|name|'.mb_strtolower(trim($name))] = $id;
        $this->lookupCache[$type.'|code|'.$code] = $id;

        return $id;
    }

    /** "  ram  kumar " -> "Ram Kumar"-safe trim; null for empty. */
    public static function clean(?string $text): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text));

        return $text === '' ? null : $text;
    }

    /** The last 10 digits of a phone number, or null. */
    public static function mobile(?string $text): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $text);

        return strlen($digits) >= 10 ? substr($digits, -10) : null;
    }

    /** A real date (Y-m-d) or null; Infix keeps 0000-00-00 and junk. */
    public static function date(?string $text): ?string
    {
        $text = trim((string) $text);

        if ($text === '' || str_starts_with($text, '0000')) {
            return null;
        }

        $time = strtotime($text);

        if ($time === false) {
            return null;
        }

        $year = (int) date('Y', $time);

        return $year < 1900 || $year > 2100 ? null : date('Y-m-d', $time);
    }
}
