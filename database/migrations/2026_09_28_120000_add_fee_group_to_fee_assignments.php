<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which fee group put a head on a student (owner, 2026-09-25).
 *
 * A group is given as one head-wise assignment per head (FeeGroupService);
 * `fee_group_id` is what ties them back together, so the group can be read
 * as "has it" and taken off as a whole. Null for a head given on its own or
 * a class price list.
 *
 * A group removed later leaves the assignments - and their bills - exactly
 * as they are, only no longer grouped (null on delete). In practice a group
 * that was ever assigned is retired, never removed.
 *
 * Resumable: DDL is not transactional, so each step checks before it acts.
 */
return new class extends Migration
{
    private const FK = 'fee_assignments_fee_group_id_foreign';

    public function up(): void
    {
        if (! Schema::hasColumn('fee_assignments', 'fee_group_id')) {
            Schema::table('fee_assignments', function (Blueprint $table) {
                $table->unsignedBigInteger('fee_group_id')->nullable()->after('fee_structure_version_id');
            });
        }

        if (! $this->hasForeignKey()) {
            Schema::table('fee_assignments', function (Blueprint $table) {
                $table->foreign('fee_group_id', self::FK)->references('id')->on('fee_groups')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if ($this->hasForeignKey()) {
            Schema::table('fee_assignments', function (Blueprint $table) {
                $table->dropForeign(self::FK);
            });
        }

        if (Schema::hasColumn('fee_assignments', 'fee_group_id')) {
            Schema::table('fee_assignments', function (Blueprint $table) {
                $table->dropColumn('fee_group_id');
            });
        }
    }

    private function hasForeignKey(): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'fee_assignments')
            ->where('CONSTRAINT_NAME', self::FK)
            ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
            ->exists();
    }
};
