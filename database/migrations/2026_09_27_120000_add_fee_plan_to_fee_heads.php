<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A fee head carries the plan it falls due on (owner, 2026-09-25).
 *
 * Beside its amount, each head names the instalment plan whose dates it is
 * billed on - Tuition on Quarterly, the admission fee on One time. "Assign to
 * students" only shows the two; it no longer asks for them.
 *
 * Nullable: a head with no plan chosen is "not ready to assign" until somebody
 * picks one. A plan removed later leaves the head without one (null on
 * delete) rather than taking the head with it. Changing it touches nothing
 * already assigned - those sit on immutable published versions (ADR-011).
 *
 * Resumable: DDL is not transactional, so each step checks before it acts.
 */
return new class extends Migration
{
    private const FK = 'fee_heads_fee_plan_id_foreign';

    public function up(): void
    {
        if (! Schema::hasColumn('fee_heads', 'fee_plan_id')) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->unsignedBigInteger('fee_plan_id')->nullable()->after('amount');
            });
        }

        if (! $this->hasForeignKey()) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->foreign('fee_plan_id', self::FK)->references('id')->on('fee_plans')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if ($this->hasForeignKey()) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->dropForeign(self::FK);
            });
        }

        if (Schema::hasColumn('fee_heads', 'fee_plan_id')) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->dropColumn('fee_plan_id');
            });
        }
    }

    private function hasForeignKey(): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'fee_heads')
            ->where('CONSTRAINT_NAME', self::FK)
            ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
            ->exists();
    }
};
