<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 3.3): a class subject
 * belongs to one E-library class. "Mathematics" of Class V and of Class VI
 * are two subjects.
 *
 *  - sc_class_id: the E-library class (sc_classes), NULL for a general subject.
 *  - The name is unique per class, and once among the general subjects. A
 *    unique key never compares NULLs, so the key is on class_scope - a stored
 *    COALESCE(sc_class_id, 0) - and not on sc_class_id itself.
 *
 * The old key (name unique across the whole list) goes, because the data
 * move (2026_11_16_500200) splits a subject ticked for three classes into
 * three subjects of the same name.
 *
 * Resumable: every step checks what is already there.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if (! $schema->hasColumn('sc_subjects', 'sc_class_id')) {
            $schema->table('sc_subjects', function (Blueprint $table) {
                $table->foreignId('sc_class_id')->nullable()->after('id')
                    ->constrained('sc_classes', 'id', 'fk_sc_subjects_class');
            });
        }

        if (! $schema->hasColumn('sc_subjects', 'class_scope')) {
            $schema->table('sc_subjects', function (Blueprint $table) {
                $table->unsignedBigInteger('class_scope')->storedAs('COALESCE(sc_class_id, 0)')->after('sc_class_id');
            });
        }

        if ($this->hasIndex('uq_sc_subjects_name_alive')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->dropUnique('uq_sc_subjects_name_alive'));
        }

        if (! $this->hasIndex('uq_sc_subjects_class_name_alive')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->unique(['class_scope', 'name', 'alive'], 'uq_sc_subjects_class_name_alive'));
        }

        if (! $this->hasIndex('ix_sc_subjects_class_order')) {
            // One class's subjects, in the school's order.
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->index(['sc_class_id', 'is_active', 'sort_order'], 'ix_sc_subjects_class_order'));
        }
    }

    /**
     * Back to one list without classes. Fails on purpose if the data move has
     * since made two subjects of one name - those have to be told apart by
     * hand before going back.
     */
    public function down(): void
    {
        $schema = Schema::connection('smartclass');

        // The foreign key first: it may be using ix_sc_subjects_class_order
        // (the database drops its own index once a fitting one is made).
        if ($this->hasForeignKey('fk_sc_subjects_class')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->dropForeign('fk_sc_subjects_class'));
        }

        if ($this->hasIndex('ix_sc_subjects_class_order')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->dropIndex('ix_sc_subjects_class_order'));
        }

        if ($this->hasIndex('uq_sc_subjects_class_name_alive')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->dropUnique('uq_sc_subjects_class_name_alive'));
        }

        if (! $this->hasIndex('uq_sc_subjects_name_alive')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->unique(['name', 'alive'], 'uq_sc_subjects_name_alive'));
        }

        if ($schema->hasColumn('sc_subjects', 'class_scope')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->dropColumn('class_scope'));
        }

        if ($schema->hasColumn('sc_subjects', 'sc_class_id')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->dropColumn('sc_class_id'));
        }
    }

    private function hasForeignKey(string $name): bool
    {
        return DB::connection('smartclass')->table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'sc_subjects')
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
            ->exists();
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
