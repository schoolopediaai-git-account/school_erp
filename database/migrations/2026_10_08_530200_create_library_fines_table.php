<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A fine charged on a lending (L-20, LIBRARY_PLAN.md §9): late, or the
 * book lost or damaged. One row per lending and kind.
 *
 * The money is not kept here (ADR-009). A student's fine is a bill line on
 * the "Library fine" fee head (`fee_demand_id`), and what was paid, waived
 * and is still owed is read from the fee ledger. `amount` is what was
 * charged, written once and never changed - for staff, who have no fee
 * account, it is the whole record, and `waived_at` / `collected_at` say how
 * it was settled (set once, never cleared: LibraryFine refuses any other
 * change and every delete).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_fines')) {
            Schema::create('library_fines', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('library_id')->constrained('libraries')->restrictOnDelete();
                $table->foreignId('library_issue_id')->constrained('library_issues')->restrictOnDelete();
                $table->foreignId('library_member_id')->constrained('library_members')->restrictOnDelete();
                // late · lost · damaged (LibraryFine::KIND_*).
                $table->string('kind', 10);
                $table->unsignedSmallInteger('days_late')->nullable();
                $table->decimal('amount', 12, 2);
                // The student's bill line; null for staff, or when it could not go to fees.
                $table->foreignId('fee_demand_id')->nullable()->constrained('fee_demands')->restrictOnDelete();
                $table->dateTime('waived_at', 3)->nullable();
                $table->foreignId('waived_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('waive_reason', 255)->nullable();
                // Paid in cash at the library - only a fine with no bill line.
                $table->dateTime('collected_at', 3)->nullable();
                $table->foreignId('collected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('created_at', 3);

                $table->unique(['library_issue_id', 'kind'], 'uq_library_fines_issue_kind');
                $table->index(['school_id', 'library_id', 'created_at'], 'idx_library_fines_library');
                $table->index(['library_member_id', 'created_at'], 'idx_library_fines_member');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'library_fines')
            ->where('CONSTRAINT_NAME', 'chk_library_fines_kind')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE library_fines ADD CONSTRAINT chk_library_fines_kind CHECK (kind IN ('late','lost','damaged') AND amount > 0)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('library_fines');
    }
};
