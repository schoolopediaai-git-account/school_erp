<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 3.3): a subject is a
 * class subject exactly when it belongs to an E-library class. is_class_subject
 * stays as a column - every list and index that reads it keeps working - but
 * it is now worked out by the database from sc_class_id (stored generated),
 * so the two can never disagree. Code sets sc_class_id and never writes
 * is_class_subject; the database refuses a write to it.
 *
 * Runs after the data move (2026_11_16_500200), which still needed the old
 * hand-set value to find the class subjects.
 *
 * Resumable: skipped once the column is generated.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        if ($this->isGenerated()) {
            return;
        }

        $schema = Schema::connection('smartclass');

        if ($this->hasIndex('ix_sc_subjects_kind_order')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->dropIndex('ix_sc_subjects_kind_order'));
        }

        if ($schema->hasColumn('sc_subjects', 'is_class_subject')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->dropColumn('is_class_subject'));
        }

        $schema->table('sc_subjects', function (Blueprint $table) {
            $table->boolean('is_class_subject')->storedAs('sc_class_id IS NOT NULL')->after('name');
            // Each list shows one kind, in the school's order.
            $table->index(['is_class_subject', 'is_active', 'sort_order'], 'ix_sc_subjects_kind_order');
        });
    }

    /** Back to a hand-set column, keeping each subject's kind. */
    public function down(): void
    {
        if (! $this->isGenerated()) {
            return;
        }

        $schema = Schema::connection('smartclass');

        $schema->table('sc_subjects', fn (Blueprint $table) => $table->boolean('is_class_subject_set')->default(true)->after('name'));
        DB::connection('smartclass')->table('sc_subjects')->update(['is_class_subject_set' => DB::raw('is_class_subject')]);
        $schema->table('sc_subjects', function (Blueprint $table) {
            $table->dropIndex('ix_sc_subjects_kind_order');
            $table->dropColumn('is_class_subject');
        });
        $schema->table('sc_subjects', function (Blueprint $table) {
            $table->renameColumn('is_class_subject_set', 'is_class_subject');
        });
        $schema->table('sc_subjects', fn (Blueprint $table) => $table->index(['is_class_subject', 'is_active', 'sort_order'], 'ix_sc_subjects_kind_order'));
    }

    private function isGenerated(): bool
    {
        $extra = DB::connection('smartclass')->table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'sc_subjects')
            ->where('COLUMN_NAME', 'is_class_subject')
            ->value('EXTRA');

        return is_string($extra) && stripos($extra, 'GENERATED') !== false;
    }

    private function hasIndex(string $name): bool
    {
        return DB::connection('smartclass')->table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'sc_subjects')
            ->where('INDEX_NAME', $name)
            ->exists();
    }
};
