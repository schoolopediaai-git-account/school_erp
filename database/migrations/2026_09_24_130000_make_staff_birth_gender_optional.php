<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Date of birth and gender may be blank on a member of staff.
 *
 * The staff form still asks for both (StaffRequest). What changes is the
 * import from Excel: a school bringing its staff across has rows with gaps,
 * and the owner's rule is that a blank cell never keeps a person off the
 * directory. The columns were the last thing saying otherwise.
 *
 * Every reader already copes with a missing value (the drawer, the ID card,
 * the API resources and the export read them null-safe).
 *
 * MODIFY keeps the foreign key on gender_id; changing only the NULL flag is
 * allowed on a constrained column. Safe to run again: a column that is
 * already nullable is left alone.
 */
return new class extends Migration
{
    /** column => its type, as MODIFY needs it spelled out */
    private const COLUMNS = [
        'dob' => 'DATE',
        'gender_id' => 'BIGINT UNSIGNED',
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $column => $type) {
            if (Schema::hasColumn('staff', $column) && ! $this->nullable($column)) {
                DB::statement("ALTER TABLE staff MODIFY {$column} {$type} NULL");
            }
        }
    }

    /**
     * Back to NOT NULL only when nobody is missing the value - rolling back
     * must not throw away what the import brought in.
     */
    public function down(): void
    {
        foreach (self::COLUMNS as $column => $type) {
            if (! Schema::hasColumn('staff', $column) || ! $this->nullable($column)) {
                continue;
            }

            $blank = DB::table('staff')->whereNull($column)->count();

            if ($blank > 0) {
                throw new RuntimeException("{$blank} staff have no {$column}; fill it in before making it required again.");
            }

            DB::statement("ALTER TABLE staff MODIFY {$column} {$type} NOT NULL");
        }
    }

    private function nullable(string $column): bool
    {
        return DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'staff')
            ->where('COLUMN_NAME', $column)
            ->value('IS_NULLABLE') === 'YES';
    }
};
