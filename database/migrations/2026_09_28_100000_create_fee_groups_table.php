<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fee groups (owner, 2026-09-25): "CLASS (I-V) FEE".
 *
 * A group bundles several fee heads, each at its own amount inside the group
 * (fee_group_heads), and students are given a whole group at once
 * (FeeGroupService). The name is unique among the school's active groups:
 * `active_name` is the name while the group is in use and NULL once it is
 * retired, and a unique index never compares NULLs - so a retired "CLASS
 * (I-V) FEE" frees its name for a new one.
 *
 * Resumable: DDL is not transactional, so each step checks before it acts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fee_groups')) {
            Schema::create('fee_groups', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('name', 80);
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('fee_groups', 'active_name')) {
            DB::statement('ALTER TABLE fee_groups ADD COLUMN active_name VARCHAR(80) AS (IF(is_active, name, NULL)) STORED AFTER name');
        }

        if (! $this->hasIndex('uq_fee_groups_active_name')) {
            Schema::table('fee_groups', function (Blueprint $table) {
                $table->unique(['school_id', 'active_name'], 'uq_fee_groups_active_name');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_groups');
    }

    private function hasIndex(string $name): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'fee_groups')
            ->where('INDEX_NAME', $name)
            ->exists();
    }
};
