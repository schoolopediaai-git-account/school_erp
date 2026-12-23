<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 3.3): chapters hang
 * on the subject only - the subject already belongs to one E-library class -
 * so the ERP class_id on a chapter goes. General subjects may have chapters
 * now too.
 *
 * Runs after the data move (2026_11_16_500200), which read class_id to send
 * each chapter to its class's subject.
 *
 * The new (subject_id, sort_order) index is made before the old ones go: the
 * subject foreign key may be using the old one.
 *
 * Resumable: every step checks what is already there.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if (! $this->hasIndex('ix_sc_chapters_subject_order')) {
            // One subject's chapters, in order.
            $schema->table('sc_chapters', fn (Blueprint $table) => $table->index(['subject_id', 'sort_order'], 'ix_sc_chapters_subject_order'));
        }

        foreach (['ix_sc_chapters_subject_class', 'ix_sc_chapters_class'] as $index) {
            if ($this->hasIndex($index)) {
                $schema->table('sc_chapters', fn (Blueprint $table) => $table->dropIndex($index));
            }
        }

        if ($schema->hasColumn('sc_chapters', 'class_id')) {
            $schema->table('sc_chapters', fn (Blueprint $table) => $table->dropColumn('class_id'));
        }
    }

    /**
     * The column comes back as 0 on every chapter: which ERP class a chapter
     * was for is not kept anywhere once it moved to an E-library class.
     */
    public function down(): void
    {
        $schema = Schema::connection('smartclass');

        if (! $schema->hasColumn('sc_chapters', 'class_id')) {
            $schema->table('sc_chapters', fn (Blueprint $table) => $table->unsignedBigInteger('class_id')->default(0)->after('subject_id'));
        }

        if (! $this->hasIndex('ix_sc_chapters_subject_class')) {
            $schema->table('sc_chapters', fn (Blueprint $table) => $table->index(['subject_id', 'class_id', 'sort_order'], 'ix_sc_chapters_subject_class'));
        }

        if (! $this->hasIndex('ix_sc_chapters_class')) {
            $schema->table('sc_chapters', fn (Blueprint $table) => $table->index('class_id', 'ix_sc_chapters_class'));
        }

        if ($this->hasIndex('ix_sc_chapters_subject_order')) {
            $schema->table('sc_chapters', fn (Blueprint $table) => $table->dropIndex('ix_sc_chapters_subject_order'));
        }
    }

    private function hasIndex(string $name): bool
    {
        return DB::connection('smartclass')->table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'sc_chapters')
            ->where('INDEX_NAME', $name)
            ->exists();
    }
};
