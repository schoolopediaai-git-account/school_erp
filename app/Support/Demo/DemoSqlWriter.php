<?php

namespace App\Support\Demo;

use Database\Seeders\Demo\DemoStoreSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Writes the rows a demo seeder made (DemoRecorder) as SQL another database
 * of the same app can import - the live site, through phpMyAdmin - plus the
 * SQL that takes them out again (docs/guides/demo-store-data.md).
 *
 * Ids differ from one database to another, so the upload never names one:
 *
 *   - every new row is inserted without its id, in an order that satisfies
 *     the foreign keys, and its new id is caught with
 *     `SET @<table>_<old id> := LAST_INSERT_ID();` - every later reference
 *     to it uses that variable;
 *   - a row that was there before (the school, the default accounts company,
 *     a system ledger, a unit, a lookup, a user) is found by a stable key -
 *     system_key, code, name of a financial year, the role of a user - into
 *     a variable at the top; a reference that has no stable key stops the
 *     writer rather than guess;
 *   - document numbers continue the target's own series: each number is
 *     taken from document_sequences inside the import, exactly as
 *     DocumentNumberService does, and every text that quoted the old number
 *     (a voucher's narration, "For ASK/...") quotes the new one;
 *   - every statement runs only when @go is 1: the DEMO store is not there
 *     yet and every key above was found. Otherwise the import changes
 *     nothing and says why. All of it is one transaction.
 *
 * The removal SQL finds the DEMO rows by their markers (the store's name,
 * the DEMO item and shop names, the keeper's email) and the links between
 * rows - never by id, never a broad delete.
 */
class DemoSqlWriter
{
    /** Written by the seeder but not carried over (see the guide). */
    private const NOT_CARRIED = ['activity_logs', 'document_sequences', 'notifications'];

    /** The framework's own tables (cache, queue, sessions): nothing of the demo lives there. */
    private const FRAMEWORK = ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions'];

    /** Rows that were there before and may be changed by the seeder: table => key columns for the WHERE. */
    private const UPDATABLE = ['inventory_settings' => ['school_id']];

    /** Columns that point at a row without a foreign key: table.column => target table. */
    private const SOFT_REFERENCES = ['vouchers.source_id' => 'stock_entries'];

    /** @var array<string, array<string, string>> table => column => referenced table */
    private array $fks = [];

    /** @var array<string, array<string, array{nullable: bool, generated: bool}>> */
    private array $columns = [];

    /** @var array<string, list<object>> table => new rows, by id */
    private array $rows = [];

    /** @var array<string, string> "table:id" => variable of a new row */
    private array $vars = [];

    /** @var array<string, string> "table:id" => variable of a row that was there before */
    private array $refs = [];

    /** @var list<string> statements that find the rows that were there before */
    private array $prelude = [];

    /** @var list<array{var: string, what: string, required: bool}> */
    private array $checks = [];

    /** @var array<string, string> old document number => variable holding the new one */
    private array $numbers = [];

    /** @var array<string, int> the user ids by part (DemoStoreSeeder::$actorIds) */
    private array $actors = [];

    /** @var array<string, int> */
    private array $summary = [];

    /**
     * @param  array<string, int>  $actorIds
     * @return array<string, int> rows written out, by table
     */
    public function write(DemoRecorder $recorder, array $actorIds, string $uploadPath, string $removePath): array
    {
        $this->actors = $actorIds;
        $this->readSchema();

        foreach ($recorder->tablesWritten() as $table) {
            if (in_array($table, [...self::NOT_CARRIED, ...self::FRAMEWORK], true) || ! isset($recorder->maxBefore[$table])) {
                continue;
            }
            $rows = DB::table($table)->where('id', '>', $recorder->maxBefore[$table])->orderBy('id')->get()->all();
            if ($rows !== []) {
                $this->rows[$table] = $rows;
            }
        }

        $updates = $this->preExistingUpdates($recorder);

        $this->baseRefs();
        foreach ($this->rows as $table => $rows) {
            foreach ($rows as $row) {
                $this->vars["{$table}:{$row->id}"] = $table === 'users' ? $this->userVar((int) $row->id) : "@{$table}_{$row->id}";
            }
        }

        $numbering = $this->numbering($recorder);
        $body = $this->insertRows();
        $after = $this->updateStatements($updates);

        file_put_contents($uploadPath, $this->upload($numbering, $body, $after));
        file_put_contents($removePath, $this->removal());

        return $this->summary;
    }

    // ------------------------------------------------------------ schema

    private function readSchema(): void
    {
        $db = DB::connection()->getDatabaseName();

        foreach (DB::select('select table_name as t, column_name as c, referenced_table_name as r from information_schema.key_column_usage where table_schema = ? and referenced_table_name is not null', [$db]) as $fk) {
            $this->fks[$fk->t][$fk->c] = $fk->r;
        }

        foreach (DB::select('select table_name as t, column_name as c, is_nullable as n, extra as e from information_schema.columns where table_schema = ? order by ordinal_position', [$db]) as $col) {
            $this->columns[$col->t][$col->c] = [
                'nullable' => $col->n === 'YES',
                'generated' => stripos((string) $col->e, 'GENERATED') !== false,
            ];
        }
    }

    /** The table a column points at, if any. */
    private function target(string $table, string $column, object $row): ?string
    {
        if ($table === 'vouchers' && $column === 'source_id') {
            return ($row->source_type ?? null) === 'stock_entry' ? self::SOFT_REFERENCES['vouchers.source_id'] : null;
        }

        return $this->fks[$table][$column] ?? null;
    }

    // ------------------------------------------------------------ rows that were there before

    /** The keys every upload needs, found once at the top. */
    private function baseRefs(): void
    {
        $this->prelude[] = 'SET @school := (SELECT MIN(id) FROM schools);';
        $this->checks[] = ['var' => '@school', 'what' => 'the school', 'required' => true];

        $this->prelude[] = 'SET @company := (SELECT id FROM account_companies WHERE school_id = @school AND is_default = 1 AND deleted_at IS NULL ORDER BY id LIMIT 1);';
        $this->checks[] = ['var' => '@company', 'what' => 'the default accounts company', 'required' => true];

        // The store keeper: the first active Store keeper login; none - the DEMO login is made below.
        $this->prelude[] = "SET @u_keeper := (SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code = 'store_keeper' AND u.blocked_at IS NULL ORDER BY u.id LIMIT 1);";

        // Who passes: the first active Principal, else Administrator, else Super admin, who holds inventory.approve
        // (a role edited on Permissions must have it ticked; a person's own untick takes it away).
        $this->prelude[] = "SET @u_approver := (SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id\n"
            ."  WHERE r.code IN ('principal', 'admin', 'super_admin') AND u.blocked_at IS NULL\n"
            ."    AND NOT EXISTS (SELECT 1 FROM user_abilities x WHERE x.user_id = u.id AND x.ability = 'inventory.approve' AND x.granted = 0)\n"
            ."    AND (r.code = 'super_admin' OR r.abilities_configured_at IS NULL\n"
            ."      OR EXISTS (SELECT 1 FROM role_abilities y WHERE y.role_id = r.id AND y.ability = 'inventory.approve')\n"
            ."      OR EXISTS (SELECT 1 FROM user_abilities z WHERE z.user_id = u.id AND z.ability = 'inventory.approve' AND z.granted = 1))\n"
            ."  ORDER BY FIELD(r.code, 'principal', 'admin', 'super_admin'), u.id LIMIT 1);";
        $this->checks[] = ['var' => '@u_approver', 'what' => 'a Principal, Administrator or Super admin who may pass store entries', 'required' => true];

        // The two teachers who ask: the first two active Teacher logins with a staff record.
        $teacher = "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code = 'teacher' AND u.blocked_at IS NULL\n"
            .'    AND EXISTS (SELECT 1 FROM staff s WHERE s.user_id = u.id AND s.deleted_at IS NULL) ORDER BY u.id';
        $this->prelude[] = "SET @u_teacher1 := ({$teacher} LIMIT 1);";
        $this->prelude[] = "SET @u_teacher2 := ({$teacher} LIMIT 1 OFFSET 1);";
        $this->prelude[] = 'SET @staff_teacher1 := (SELECT id FROM staff WHERE user_id = @u_teacher1 AND deleted_at IS NULL ORDER BY id LIMIT 1);';
        $this->prelude[] = 'SET @staff_teacher2 := (SELECT id FROM staff WHERE user_id = @u_teacher2 AND deleted_at IS NULL ORDER BY id LIMIT 1);';
        $this->checks[] = ['var' => '@u_teacher1', 'what' => 'a first active Teacher login with a staff record', 'required' => true];
        $this->checks[] = ['var' => '@u_teacher2', 'what' => 'a second active Teacher login with a staff record', 'required' => true];

        foreach (['teacher1', 'teacher2'] as $part) {
            $staff = DB::table('staff')->where('user_id', $this->actors[$part])->whereNull('deleted_at')->orderBy('id')->first(['id', 'department_id']);
            if ($staff !== null) {
                $this->refs["staff:{$staff->id}"] = "@staff_{$part}";
            }
        }
    }

    private function userVar(int $id): string
    {
        $part = array_search($id, $this->actors, true);
        if ($part === false) {
            throw new RuntimeException("users #{$id} is not one of the users the seeder picked.");
        }

        return '@u_'.$part;
    }

    /** The variable holding a row that was there before, found by a stable key. */
    private function ref(string $table, int $id): string
    {
        $key = "{$table}:{$id}";
        if (isset($this->refs[$key])) {
            return $this->refs[$key];
        }

        $var = "@ref_{$table}_{$id}";
        $required = true;
        $what = null;

        switch ($table) {
            case 'schools':
                return $this->refs[$key] = '@school';

            case 'users':
                return $this->refs[$key] = $this->userVar($id);

            case 'account_companies':
                $default = DB::table('account_companies')->where('is_default', true)->whereNull('deleted_at')->orderBy('id')->value('id');
                if ((int) $default !== $id) {
                    throw new RuntimeException("account_companies #{$id} is not the default company.");
                }

                return $this->refs[$key] = '@company';

            case 'roles':
                $code = DB::table('roles')->where('id', $id)->value('code') ?? throw new RuntimeException("roles #{$id} is missing.");
                $expr = 'SELECT id FROM roles WHERE code = '.$this->quote($code).' AND deleted_at IS NULL ORDER BY id LIMIT 1';
                $what = "the role {$code}";
                break;

            case 'units':
                $code = DB::table('units')->where('id', $id)->value('code') ?? throw new RuntimeException("units #{$id} is missing.");
                $expr = 'SELECT id FROM units WHERE school_id = @school AND code = '.$this->quote($code).' AND deleted_at IS NULL ORDER BY id LIMIT 1';
                $what = "the store unit {$code} (open Store setup once)";
                break;

            case 'lookups':
                $row = DB::table('lookups')->where('id', $id)->first(['type', 'code']) ?? throw new RuntimeException("lookups #{$id} is missing.");
                $expr = 'SELECT id FROM lookups WHERE type = '.$this->quote($row->type).' AND code = '.$this->quote($row->code)
                    .' AND school_id IN (0, @school) AND deleted_at IS NULL ORDER BY school_id DESC, id LIMIT 1';
                // A department given to on the first teacher's behalf: that teacher's own department on the target.
                if ($row->type === 'department') {
                    $teacherDept = DB::table('staff')->where('user_id', $this->actors['teacher1'])->whereNull('deleted_at')->orderBy('id')->value('department_id');
                    if ((int) $teacherDept === $id) {
                        // ...else the same code, else the first department the school has.
                        $expr = "SELECT COALESCE((SELECT department_id FROM staff WHERE id = @staff_teacher1), ({$expr}),"
                            ." (SELECT id FROM lookups WHERE type = 'department' AND school_id IN (0, @school) AND deleted_at IS NULL AND is_active = 1 ORDER BY sort_order, id LIMIT 1))";
                        $what = "a department (the first teacher's own, else {$row->code}, else any)";
                    }
                }
                $what ??= "the {$row->type} {$row->code}";
                break;

            case 'account_groups':
                $row = DB::table('account_groups')->where('id', $id)->first(['system_key', 'company_id']);
                if ($row?->system_key === null) {
                    throw new RuntimeException("account_groups #{$id} has no system_key to find it by.");
                }
                $this->ref('account_companies', (int) $row->company_id);
                $expr = 'SELECT id FROM account_groups WHERE company_id = @company AND system_key = '.$this->quote($row->system_key).' AND deleted_at IS NULL ORDER BY id LIMIT 1';
                $what = "the accounts group {$row->system_key}";
                break;

            case 'ledgers':
                $row = DB::table('ledgers')->where('id', $id)->first(['system_key', 'company_id']);
                if ($row?->system_key === null) {
                    throw new RuntimeException("ledgers #{$id} has no system_key to find it by.");
                }
                $this->ref('account_companies', (int) $row->company_id);
                $expr = 'SELECT id FROM ledgers WHERE company_id = @company AND system_key = '.$this->quote($row->system_key).' ORDER BY id LIMIT 1';
                $what = "the ledger {$row->system_key}";
                break;

            case 'financial_years':
                $row = DB::table('financial_years')->where('id', $id)->first(['name', 'company_id']) ?? throw new RuntimeException("financial_years #{$id} is missing.");
                $this->ref('account_companies', (int) $row->company_id);
                $expr = 'SELECT id FROM financial_years WHERE company_id = @company AND name = '.$this->quote($row->name).' ORDER BY id LIMIT 1';
                $what = "the financial year {$row->name}";
                break;

            case 'academic_sessions':
                $name = DB::table('academic_sessions')->where('id', $id)->value('name') ?? throw new RuntimeException("academic_sessions #{$id} is missing.");
                $expr = 'SELECT id FROM academic_sessions WHERE school_id = @school AND name = '.$this->quote($name).' AND deleted_at IS NULL ORDER BY id LIMIT 1';
                $what = "the session {$name}";
                break;

            default:
                throw new RuntimeException("{$table} #{$id} was there before and has no stable key to find it by on another database.");
        }

        $this->prelude[] = "SET {$var} := ({$expr});";
        $this->checks[] = ['var' => $var, 'what' => $what, 'required' => $required];

        return $this->refs[$key] = $var;
    }

    // ------------------------------------------------------------ numbers

    /**
     * Take every document number again from the target's series, in the
     * order they were taken here.
     *
     * @return list<string>
     */
    private function numbering(DemoRecorder $recorder): array
    {
        $taken = [];
        foreach (['stock_entries', 'purchase_orders', 'stock_requests', 'vouchers'] as $table) {
            foreach ($this->rows[$table] ?? [] as $row) {
                if (preg_match('#^(.*/)(\d+)$#', (string) $row->number, $m) !== 1) {
                    throw new RuntimeException("{$table} #{$row->id} has a number not in the PREFIX/YEAR/NNNN style: {$row->number}");
                }

                [$series, $localKey, $keySql] = match ($table) {
                    'stock_entries' => ['INV-'.strtoupper((string) $row->type), $this->startYear($m[1]), (string) $this->startYear($m[1])],
                    'purchase_orders' => ['INV-ORDER', $this->startYear($m[1]), (string) $this->startYear($m[1])],
                    'stock_requests' => ['INV-ASK', $this->startYear($m[1]), (string) $this->startYear($m[1])],
                    'vouchers' => ['ACC-'.$row->type, (int) $row->financial_year_id, $this->ref('financial_years', (int) $row->financial_year_id)],
                };

                $taken["{$series}|{$localKey}"][] = ['table' => $table, 'row' => $row, 'prefix' => $m[1], 'n' => (int) $m[2], 'series' => $series, 'key' => $keySql, 'width' => strlen($m[2])];
            }
        }

        // Every number the seeder took must be one written out, and the other way round.
        $moved = [];
        foreach (DB::table('document_sequences')->get(['id', 'series', 'session_key', 'last_value']) as $seq) {
            $before = $recorder->sequencesBefore[(int) $seq->id]['last_value'] ?? 0;
            if ((int) $seq->last_value !== $before) {
                $moved["{$seq->series}|{$seq->session_key}"] = [$before, (int) $seq->last_value];
            }
        }

        $sql = [];
        foreach ($taken as $seriesKey => $docs) {
            usort($docs, fn ($a, $b) => $a['n'] <=> $b['n']);
            [$before, $after] = $moved[$seriesKey] ?? [null, null];
            $ns = array_column($docs, 'n');
            if ($before === null || $ns !== range($before + 1, $after)) {
                throw new RuntimeException("Series {$seriesKey}: the numbers written out (".implode(',', $ns).") are not exactly the ones the seeder took ({$before}..{$after}).");
            }
            unset($moved[$seriesKey]);

            foreach ($docs as $doc) {
                $where = "school_id = @school AND series = {$this->quote($doc['series'])} AND session_key = {$doc['key']}";
                $var = "@num_{$doc['table']}_{$doc['row']->id}";
                $sql[] = "INSERT INTO document_sequences (school_id, series, session_key, last_value, created_at, updated_at)\n"
                    ."  SELECT @school, {$this->quote($doc['series'])}, {$doc['key']}, 0, NOW(), NOW() FROM DUAL WHERE @go = 1\n"
                    .'  ON DUPLICATE KEY UPDATE last_value = last_value;';
                $sql[] = "UPDATE document_sequences SET last_value = last_value + 1, updated_at = NOW() WHERE @go = 1 AND {$where};";
                $sql[] = "SET @n := (SELECT last_value FROM document_sequences WHERE {$where});";
                $sql[] = "SET {$var} := CONCAT({$this->quote($doc['prefix'])}, IF(@n < ".(10 ** $doc['width']).", LPAD(@n, {$doc['width']}, '0'), @n));";
                $this->numbers[(string) $doc['row']->number] = $var;
            }
        }

        if ($moved !== []) {
            throw new RuntimeException('The seeder took numbers from series that are not written out: '.implode(', ', array_keys($moved)));
        }

        return $sql;
    }

    private function startYear(string $prefix): int
    {
        // "IN/2026-27/" -> 2026
        $parts = explode('/', rtrim($prefix, '/'));

        return (int) substr((string) end($parts), 0, 4);
    }

    // ------------------------------------------------------------ rows

    /** @return list<string> */
    private function insertRows(): array
    {
        $order = $this->tableOrder();
        $sql = [];
        $done = [];
        $deferred = [];

        foreach ($order as $table) {
            $sql[] = '';
            $sql[] = "-- {$table}";
            foreach ($this->rows[$table] as $row) {
                $cols = [];
                $vals = [];
                foreach ((array) $row as $column => $value) {
                    if ($column === 'id' || ($this->columns[$table][$column]['generated'] ?? false)) {
                        continue;
                    }

                    $cols[] = "`{$column}`";
                    $expr = $this->value($table, $column, $value, $row);

                    // A row written further down: NULL now, set at the end.
                    if ($value !== null && ($target = $this->target($table, $column, $row)) !== null && isset($this->vars["{$target}:{$value}"]) && ! isset($done["{$target}:{$value}"])) {
                        if (! ($this->columns[$table][$column]['nullable'] ?? false)) {
                            throw new RuntimeException("{$table}.{$column} points at {$target} #{$value}, written later, and cannot be empty meanwhile.");
                        }
                        $deferred[] = "UPDATE `{$table}` SET `{$column}` = {$expr} WHERE @go = 1 AND id = {$this->vars["{$table}:{$row->id}"]};";
                        $expr = 'NULL';
                    }

                    $vals[] = $expr;
                }

                $var = $this->vars["{$table}:{$row->id}"];
                $insert = "INSERT INTO `{$table}` (".implode(', ', $cols).")\n  SELECT ".implode(', ', $vals).' FROM DUAL WHERE @go = 1';

                if ($table === 'users') {
                    // The DEMO store keeper login - only when the target has no Store keeper of its own.
                    $sql[] = "{$insert} AND {$var} IS NULL AND NOT EXISTS (SELECT 1 FROM users WHERE email = {$this->quote((string) $row->email)});";
                    $sql[] = "SET {$var} := IFNULL({$var}, (SELECT id FROM users WHERE email = {$this->quote((string) $row->email)}));";
                } else {
                    $sql[] = "{$insert};";
                    $sql[] = "SET {$var} := LAST_INSERT_ID();";
                }

                $done["{$table}:{$row->id}"] = true;
                $this->summary[$table] = ($this->summary[$table] ?? 0) + 1;
            }
        }

        if ($deferred !== []) {
            $sql[] = '';
            $sql[] = '-- links to rows written further down';
            array_push($sql, ...$deferred);
        }

        return $sql;
    }

    /**
     * Tables in an order that satisfies their foreign keys among the new
     * rows; a loop is broken where the link may be empty for a moment.
     *
     * @return list<string>
     */
    private function tableOrder(): array
    {
        $deps = [];
        foreach (array_keys($this->rows) as $table) {
            $deps[$table] = [];
            foreach ($this->fks[$table] ?? [] as $column => $target) {
                if ($target !== $table && isset($this->rows[$target])) {
                    $deps[$table][$target][] = $column;
                }
            }
            if ($table === 'vouchers' && isset($this->rows['stock_entries'])) {
                $deps[$table]['stock_entries'][] = 'source_id';
            }
        }

        $order = [];
        while ($deps !== []) {
            $ready = array_keys(array_filter($deps, fn ($d) => array_diff(array_keys($d), $order) === []));
            if ($ready === []) {
                // A loop: take a table whose links to the rest may all be empty for now.
                $ready = array_keys(array_filter($deps, function ($d, $table) use ($order) {
                    foreach ($d as $target => $columns) {
                        if (in_array($target, $order, true)) {
                            continue;
                        }
                        foreach ($columns as $column) {
                            if (! ($this->columns[$table][$column]['nullable'] ?? false)) {
                                return false;
                            }
                        }
                    }

                    return true;
                }, ARRAY_FILTER_USE_BOTH));
                if ($ready === []) {
                    throw new RuntimeException('The tables point at each other in a loop that cannot be broken: '.implode(', ', array_keys($deps)));
                }
                $ready = [$ready[0]];
            }
            foreach ($ready as $table) {
                $order[] = $table;
                unset($deps[$table]);
            }
        }

        return $order;
    }

    /** One column's value as SQL. */
    private function value(string $table, string $column, mixed $value, object $row): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if ($column === 'number' && isset($this->numbers[(string) $value]) && in_array($table, ['stock_entries', 'purchase_orders', 'stock_requests', 'vouchers'], true)) {
            return $this->numbers[(string) $value];
        }

        if ($table === 'vouchers' && $column === 'source_key' && preg_match('/^stock_entry:(\d+)$/', (string) $value, $m) === 1) {
            return "CONCAT('stock_entry:', ".$this->pointer('stock_entries', (int) $m[1]).')';
        }

        $target = $this->target($table, $column, $row);
        if ($target !== null) {
            return $this->pointer($target, (int) $value);
        }

        if (str_ends_with($column, '_id') && ! in_array("{$table}.{$column}", ['vouchers.source_id'], true)) {
            throw new RuntimeException("{$table}.{$column} = {$value} looks like a link but has no foreign key - add it to SOFT_REFERENCES or the writer.");
        }

        return $this->text((string) $value);
    }

    /** A link to a row: its variable when new, else a stable-key lookup. */
    private function pointer(string $table, int $id): string
    {
        return $this->vars["{$table}:{$id}"] ?? $this->ref($table, $id);
    }

    /** A text value, with any old document number in it swapped for the new one. */
    private function text(string $value): string
    {
        if ($this->numbers === [] || $value === '') {
            return $this->quote($value);
        }

        $pattern = '#(?<![A-Za-z0-9])('.implode('|', array_map(fn ($n) => preg_quote($n, '#'), array_keys($this->numbers))).')(?!\d)#';
        $parts = preg_split($pattern, $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        if ($parts === false || count($parts) === 1 && ! isset($this->numbers[$parts[0]])) {
            return $this->quote($value);
        }

        $sql = array_map(fn ($p) => $this->numbers[$p] ?? $this->quote($p), $parts);

        return count($sql) === 1 ? $sql[0] : 'CONCAT('.implode(', ', $sql).')';
    }

    private function quote(string $value): string
    {
        return DB::connection()->getPdo()->quote($value);
    }

    // ------------------------------------------------------------ rows that were there before, changed

    /**
     * @return array<string, array<int, list<string>>> table => id => columns changed
     */
    private function preExistingUpdates(DemoRecorder $recorder): array
    {
        $changed = [];
        foreach ($recorder->writes as $write) {
            if (preg_match('/^\s*(update|delete)\s+(?:from\s+)?`?(\w+)`?\s+(.*)$/is', $write['sql'], $m) !== 1) {
                continue;
            }
            [$verb, $table, $rest] = [strtolower($m[1]), $m[2], $m[3]];

            if (in_array($table, [...self::NOT_CARRIED, ...self::FRAMEWORK], true)) {
                continue;
            }

            if (preg_match('/where\s+`id`\s*=\s*\?\s*$/i', $rest) !== 1 && preg_match('/where\s+`\w+`\.`id`\s*=\s*\?\s*$/i', $rest) !== 1) {
                throw new RuntimeException("Cannot tell which row this changes: {$write['sql']}");
            }

            $id = (int) end($write['bindings']);
            if ($id > ($recorder->maxBefore[$table] ?? 0)) {
                if ($verb === 'delete') {
                    throw new RuntimeException("A new {$table} row was deleted again (#{$id}) - the writer only writes rows that stay.");
                }

                continue; // a new row: its final state is written out
            }

            if ($verb === 'delete' || ! isset(self::UPDATABLE[$table])) {
                throw new RuntimeException("The seeder changed {$table} #{$id}, which was there before, and the writer does not know how to carry that over.");
            }

            preg_match_all('/`(\w+)`\s*=\s*\?/', (string) preg_replace('/\s+where\s+.*$/is', '', $rest), $cols);
            foreach ($cols[1] as $column) {
                $changed[$table][$id][$column] = true;
            }
        }

        return array_map(fn ($ids) => array_map(fn ($c) => array_keys($c), $ids), $changed);
    }

    /**
     * @param  array<string, array<int, list<string>>>  $updates
     * @return list<string>
     */
    private function updateStatements(array $updates): array
    {
        $sql = [];
        foreach ($updates as $table => $ids) {
            foreach ($ids as $id => $columns) {
                $row = DB::table($table)->where('id', $id)->first() ?? throw new RuntimeException("{$table} #{$id} is gone.");
                $keys = self::UPDATABLE[$table];

                if ($table === 'inventory_settings') {
                    // Both switches the demo needs, whatever they were here: on the live site either may be off.
                    $extra = array_diff($columns, ['staff_requests', 'multiple_stores', 'updated_by', 'updated_at']);
                    if ($extra !== []) {
                        throw new RuntimeException('The seeder changed store settings the writer does not carry over: '.implode(', ', $extra));
                    }

                    continue;
                }

                $sets = [];
                foreach ($columns as $column) {
                    $sets[] = "`{$column}` = ".$this->value($table, $column, $row->{$column}, $row);
                }
                $where = implode(' AND ', array_map(fn ($k) => "`{$k}` = ".$this->value($table, $k, $row->{$k}, $row), $keys));
                $sql[] = "UPDATE `{$table}` SET ".implode(', ', $sets)." WHERE @go = 1 AND {$where};";
            }
        }

        // Store settings, always: the demo needs "Ask for items" and "Several stores" on, and on the
        // live site either may be off. The row is made the first time the store is opened.
        // Removing the demo leaves them on.
        $sql[] = '-- store settings: "Ask for items" and "Several stores" on (removing the demo leaves them on)';
        $sql[] = 'INSERT INTO inventory_settings (school_id, created_at, updated_at) SELECT @school, NOW(), NOW() FROM DUAL'
            .' WHERE @go = 1 AND NOT EXISTS (SELECT 1 FROM inventory_settings WHERE school_id = @school);';
        $sql[] = 'UPDATE inventory_settings SET staff_requests = 1, multiple_stores = 1, updated_at = NOW() WHERE @go = 1 AND school_id = @school;';

        return $sql;
    }

    // ------------------------------------------------------------ the files

    /**
     * @param  list<string>  $numbering
     * @param  list<string>  $body
     * @param  list<string>  $after
     */
    private function upload(array $numbering, array $body, array $after): string
    {
        $checks = array_filter($this->checks, fn ($c) => $c['required']);
        $ready = implode(' AND ', array_map(fn ($c) => "{$c['var']} IS NOT NULL", $checks));
        $missing = implode(",\n", array_map(fn ($c) => "  IF({$c['var']} IS NULL, ".$this->quote('MISSING: '.$c['what']).', NULL)', $checks));
        $counts = implode(', ', array_map(fn ($t, $n) => "{$t} {$n}", array_keys($this->summary), $this->summary));

        $lines = [
            '-- ---------------------------------------------------------------------------',
            '-- DEMO store data for the live site (2026-12-13).',
            '--',
            '-- Made by `php artisan demo:store --sql` from Database\\Seeders\\Demo\\DemoStoreSeeder,',
            '-- which ran the real store services. Do not edit by hand - run the command again.',
            '-- How to upload and remove it: docs/guides/demo-store-data.md',
            '--',
            '-- Take a backup first. Import through phpMyAdmin (Import tab, this file).',
            '-- Safe to import twice: if "'.DemoStoreSeeder::STORE_NAME.'" exists, nothing changes.',
            '-- No ids are written: every row gets its id on the live database, and every',
            '-- link uses the id caught right after the row went in. Document and voucher',
            '-- numbers continue the live series.',
            '--',
            "-- Rows: {$counts}.",
            '-- ---------------------------------------------------------------------------',
            '',
            'SET NAMES utf8mb4;',
            'START TRANSACTION;',
            '',
            '-- What is already there, found by stable keys (never by id).',
            ...$this->prelude,
            '',
            "SET @fresh := (SELECT COUNT(*) = 0 FROM stores WHERE name = '".DemoStoreSeeder::STORE_NAME."');",
            'SET @units := (SELECT COUNT(*) > 0 FROM units WHERE school_id = @school AND deleted_at IS NULL);',
            "SET @ready := ({$ready} AND @units);",
            'SET @go := IF(@fresh AND @ready, 1, 0);',
            '',
            "SELECT CASE WHEN NOT @fresh THEN 'The DEMO store data is already here - nothing was added.'",
            "  WHEN NOT @ready THEN 'Something the demo needs is missing (see the next result) - nothing was added.'",
            "  ELSE 'Adding the DEMO store data.' END AS status;",
            "SELECT CONCAT_WS(' | ',",
            $missing.',',
            "  IF(@units, NULL, 'MISSING: the store units - open Store setup once, then import again')",
            ') AS missing;',
            '',
            '-- Document and voucher numbers, taken from the live series in the order they were taken here.',
            ...$numbering,
            ...$body,
            '',
            ...$after,
            '',
            'COMMIT;',
            '',
            "SELECT IF(@go = 1, 'Done: the DEMO store data is in.', 'Nothing was changed.') AS result,",
            '  (SELECT u.name FROM users u WHERE u.id = @u_keeper) AS store_keeper,',
            '  (SELECT u.name FROM users u WHERE u.id = @u_approver) AS passes_entries,',
            '  (SELECT u.name FROM users u WHERE u.id = @u_teacher1) AS teacher_1,',
            '  (SELECT u.name FROM users u WHERE u.id = @u_teacher2) AS teacher_2;',
            '',
        ];

        return implode("\n", $lines);
    }

    private function removal(): string
    {
        $store = $this->quote(DemoStoreSeeder::STORE_NAME);
        $keeper = $this->quote(DemoStoreSeeder::KEEPER_EMAIL);
        $categories = "('DEMO Stationery', 'DEMO Uniform', 'DEMO Lab')";
        $shops = "('DEMO Sharma Stationers', 'DEMO City Uniforms')";

        return <<<SQL
-- ---------------------------------------------------------------------------
-- Takes the DEMO store data out again (2026-12-13).
--
-- Removes exactly what demo-store-data-2026-12-13.sql (or the seeder) added,
-- found by its markers - the store "DEMO Main Store", the DEMO items and
-- categories, the shops "DEMO Sharma Stationers" and "DEMO City Uniforms",
-- the login demo.storekeeper@demo.invalid - and the links between rows: the
-- store's entries, their vouchers and voucher lines, the shops' bills, the
-- orders, requests and counts. Never by id, never a broad delete.
--
-- Take a backup first. Import through phpMyAdmin. One transaction: if anything
-- real has been added on top of the DEMO rows (an entry for a DEMO item in a
-- real store, a payment to a DEMO shop) a foreign key stops it and NOTHING is
-- removed - cancel that first, then import this again.
--
-- Number series move back only when the DEMO numbers are still the last ones
-- taken; otherwise they stay as gaps (see docs/guides/demo-store-data.md).
-- Store settings switched on for the demo (Ask for items, several stores) stay
-- on - switch them off on Store setup -> Settings if you want.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;
START TRANSACTION;

SET @school := (SELECT MIN(id) FROM schools);
SET @store := (SELECT id FROM stores WHERE name = {$store} ORDER BY id LIMIT 1);
SET @keeper := (SELECT id FROM users WHERE email = {$keeper} LIMIT 1);

SELECT IF(@store IS NULL, 'There is no DEMO store data here - nothing to remove.', 'Removing the DEMO store data.') AS status;

-- The DEMO entries, items, requests, vouchers - written down once, used below.
CREATE TEMPORARY TABLE demo_entries (id BIGINT UNSIGNED PRIMARY KEY);
INSERT INTO demo_entries SELECT id FROM stock_entries WHERE @store IS NOT NULL AND (store_id = @store OR to_store_id = @store);

CREATE TEMPORARY TABLE demo_items (id BIGINT UNSIGNED PRIMARY KEY);
INSERT INTO demo_items SELECT i.id FROM items i JOIN item_categories c ON c.id = i.category_id
  WHERE @store IS NOT NULL AND i.name LIKE 'DEMO %' AND c.name IN {$categories};

CREATE TEMPORARY TABLE demo_variants (id BIGINT UNSIGNED PRIMARY KEY);
INSERT INTO demo_variants SELECT id FROM item_variants WHERE item_id IN (SELECT id FROM demo_items);

CREATE TEMPORARY TABLE demo_requests (id BIGINT UNSIGNED PRIMARY KEY);
INSERT INTO demo_requests SELECT DISTINCT stock_request_id FROM stock_request_lines WHERE item_id IN (SELECT id FROM demo_items);

CREATE TEMPORARY TABLE demo_vouchers (id BIGINT UNSIGNED PRIMARY KEY);
INSERT INTO demo_vouchers SELECT id FROM vouchers WHERE source_type = 'stock_entry' AND source_id IN (SELECT id FROM demo_entries);
-- a correction voucher of one of them, if anybody made one
INSERT IGNORE INTO demo_vouchers SELECT id FROM vouchers WHERE reversal_of_id IN
  (SELECT v.id FROM vouchers v WHERE v.source_type = 'stock_entry' AND v.source_id IN (SELECT id FROM demo_entries));

CREATE TEMPORARY TABLE demo_shops (id BIGINT UNSIGNED PRIMARY KEY);
INSERT INTO demo_shops SELECT l.id FROM ledgers l JOIN account_groups g ON g.id = l.account_group_id
  WHERE @store IS NOT NULL AND l.name IN {$shops} AND g.system_key = 'vendors';

-- Number series: move each back over the DEMO numbers when they are still the last ones taken.
UPDATE document_sequences ds JOIN (
    SELECT CONCAT('INV-', UPPER(type)) AS series,
           CAST(LEFT(SUBSTRING_INDEX(SUBSTRING_INDEX(number, '/', -2), '/', 1), 4) AS UNSIGNED) AS session_key,
           MIN(CAST(SUBSTRING_INDEX(number, '/', -1) AS UNSIGNED)) AS lo, MAX(CAST(SUBSTRING_INDEX(number, '/', -1) AS UNSIGNED)) AS hi, COUNT(*) AS n
    FROM stock_entries WHERE id IN (SELECT id FROM demo_entries) GROUP BY series, session_key
  UNION ALL
    SELECT 'INV-ORDER', CAST(LEFT(SUBSTRING_INDEX(SUBSTRING_INDEX(number, '/', -2), '/', 1), 4) AS UNSIGNED) AS session_key,
           MIN(CAST(SUBSTRING_INDEX(number, '/', -1) AS UNSIGNED)), MAX(CAST(SUBSTRING_INDEX(number, '/', -1) AS UNSIGNED)), COUNT(*)
    FROM purchase_orders WHERE @store IS NOT NULL AND store_id = @store GROUP BY session_key
  UNION ALL
    SELECT 'INV-ASK', CAST(LEFT(SUBSTRING_INDEX(SUBSTRING_INDEX(number, '/', -2), '/', 1), 4) AS UNSIGNED) AS session_key,
           MIN(CAST(SUBSTRING_INDEX(number, '/', -1) AS UNSIGNED)), MAX(CAST(SUBSTRING_INDEX(number, '/', -1) AS UNSIGNED)), COUNT(*)
    FROM stock_requests WHERE id IN (SELECT id FROM demo_requests) GROUP BY session_key
  UNION ALL
    SELECT CONCAT('ACC-', type), financial_year_id,
           MIN(CAST(SUBSTRING_INDEX(number, '/', -1) AS UNSIGNED)), MAX(CAST(SUBSTRING_INDEX(number, '/', -1) AS UNSIGNED)), COUNT(*)
    FROM vouchers WHERE id IN (SELECT id FROM demo_vouchers) GROUP BY type, financial_year_id
) d ON ds.series = d.series AND ds.session_key = d.session_key AND ds.school_id = @school
SET ds.last_value = d.lo - 1, ds.updated_at = NOW()
WHERE ds.last_value = d.hi AND d.hi - d.lo + 1 = d.n;

-- The activity log rows about the DEMO rows (made by the seeder; the upload SQL adds none).
DELETE FROM activity_logs WHERE
     (subject_type = 'StockEntry' AND subject_id IN (SELECT id FROM demo_entries))
  OR (subject_type = 'Item' AND subject_id IN (SELECT id FROM demo_items))
  OR (subject_type = 'ItemVariant' AND subject_id IN (SELECT id FROM demo_variants))
  OR (subject_type = 'ItemCategory' AND subject_id IN (SELECT id FROM item_categories WHERE name IN {$categories}))
  OR (subject_type = 'Store' AND subject_id = @store)
  OR (subject_type = 'Ledger' AND subject_id IN (SELECT id FROM demo_shops))
  OR (subject_type = 'PurchaseOrder' AND subject_id IN (SELECT id FROM purchase_orders WHERE store_id = @store))
  OR (subject_type = 'PurchaseOrderLine' AND subject_id IN (SELECT l.id FROM purchase_order_lines l JOIN purchase_orders o ON o.id = l.purchase_order_id WHERE o.store_id = @store))
  OR (subject_type = 'StockCount' AND subject_id IN (SELECT id FROM stock_counts WHERE store_id = @store))
  OR (subject_type = 'User' AND subject_id = @keeper);

-- Accounts: the vendors' bills, the voucher lines, the vouchers.
DELETE FROM open_items WHERE voucher_id IN (SELECT id FROM demo_vouchers);
DELETE FROM voucher_lines WHERE voucher_id IN (SELECT id FROM demo_vouchers);
DELETE FROM vouchers WHERE id IN (SELECT id FROM demo_vouchers) AND reversal_of_id IS NOT NULL;
DELETE FROM vouchers WHERE id IN (SELECT id FROM demo_vouchers);

-- Ask for items.
DELETE FROM stock_request_entries WHERE stock_request_id IN (SELECT id FROM demo_requests) OR stock_entry_id IN (SELECT id FROM demo_entries);
DELETE FROM stock_request_lines WHERE stock_request_id IN (SELECT id FROM demo_requests);
DELETE FROM stock_requests WHERE id IN (SELECT id FROM demo_requests);

-- Stock counts (their lines go with them).
DELETE FROM stock_count_lines WHERE stock_count_id IN (SELECT id FROM stock_counts WHERE store_id = @store);
DELETE FROM stock_counts WHERE store_id = @store;

-- Stock: movements, then the lines that brought things back, the loans, the other lines, the entries.
DELETE FROM stock_movements WHERE stock_entry_id IN (SELECT id FROM demo_entries);
DELETE FROM stock_entry_lines WHERE stock_entry_id IN (SELECT id FROM demo_entries) AND (stock_loan_id IS NOT NULL OR return_of_line_id IS NOT NULL);
DELETE FROM stock_loans WHERE stock_entry_id IN (SELECT id FROM demo_entries);
DELETE FROM stock_entry_lines WHERE stock_entry_id IN (SELECT id FROM demo_entries);
UPDATE stock_entries SET reversed_by_id = NULL WHERE id IN (SELECT id FROM demo_entries) AND reversed_by_id IS NOT NULL;
DELETE FROM stock_entries WHERE id IN (SELECT id FROM demo_entries) AND (reversal_of_id IS NOT NULL OR linked_entry_id IS NOT NULL);
DELETE FROM stock_entries WHERE id IN (SELECT id FROM demo_entries);
DELETE FROM stock_balances WHERE store_id = @store;

-- Orders to a shop (their lines go with them).
DELETE FROM purchase_order_lines WHERE purchase_order_id IN (SELECT id FROM purchase_orders WHERE store_id = @store);
DELETE FROM purchase_orders WHERE store_id = @store;

-- Items, sizes, categories, the store.
DELETE FROM stock_balances WHERE item_variant_id IN (SELECT id FROM demo_variants) AND qty = 0;
DELETE FROM item_variants WHERE id IN (SELECT id FROM demo_variants);
DELETE FROM items WHERE id IN (SELECT id FROM demo_items);
DELETE FROM item_categories WHERE name IN {$categories} AND @store IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM items i WHERE i.category_id = item_categories.id);
DELETE FROM stores WHERE id = @store;

-- The two DEMO shops (vendor ledgers), once nothing uses them.
DELETE FROM vendor_profiles WHERE ledger_id IN (SELECT id FROM demo_shops);
DELETE FROM ledgers WHERE id IN (SELECT id FROM demo_shops);

-- The DEMO store keeper login, if the demo made one.
DELETE FROM personal_access_tokens WHERE tokenable_type = 'App\\\\Models\\\\User' AND tokenable_id = @keeper;
DELETE FROM sessions WHERE user_id = @keeper;
DELETE FROM notifications WHERE notifiable_type = 'App\\\\Models\\\\User' AND notifiable_id = @keeper;
DELETE FROM users WHERE id = @keeper;

DROP TEMPORARY TABLE demo_entries, demo_items, demo_variants, demo_requests, demo_vouchers, demo_shops;

COMMIT;

SELECT IF(@store IS NULL, 'Nothing was changed.', 'Done: the DEMO store data is out.') AS result;

SQL;
    }
}
