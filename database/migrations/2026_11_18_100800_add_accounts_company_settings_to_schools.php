<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The school's own multi-company choices (plan §4.1, §5.4, §5.6):
 *   accounts_company_by  board (default) | fee_chart | manual - how a student's company is found
 *   board_change_rule    forward (default) | move - what a board change does to this session's receipts
 *   cashier_scope        all (default) | own - whose fees a cashier may take
 */
return new class extends Migration
{
    private const COLUMNS = [
        'accounts_company_by' => ['board', "accounts_company_by IN ('board', 'fee_chart', 'manual')"],
        'board_change_rule' => ['forward', "board_change_rule IN ('forward', 'move')"],
        'cashier_scope' => ['all', "cashier_scope IN ('all', 'own')"],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $column => [$default, $check]) {
            if (! Schema::hasColumn('schools', $column)) {
                Schema::table('schools', function (Blueprint $t) use ($column, $default) {
                    $t->string($column, 10)->default($default);
                });
            }

            $name = "chk_schools_{$column}";
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'schools')
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if (! $exists) {
                DB::statement("ALTER TABLE schools ADD CONSTRAINT {$name} CHECK ({$check})");
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $column) {
            if (Schema::hasColumn('schools', $column)) {
                DB::statement("ALTER TABLE schools DROP CONSTRAINT IF EXISTS chk_schools_{$column}");
                Schema::table('schools', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
