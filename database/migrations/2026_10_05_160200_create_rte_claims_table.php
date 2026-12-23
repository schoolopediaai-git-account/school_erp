<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One RTE claim per academic session (design §5.10 part 3).
 *
 * Phase 1 only ever writes `draft`: the claim lines are read live from the
 * fee ledger's rte_transfer entries. The next phase moves it through
 * submitted -> sanctioned -> received -> closed and adds the receipt and
 * allocation tables; the CHECK already names those states so it does not
 * have to be rebuilt then.
 *
 * Resumable: the table and the constraint are each added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rte_claims')) {
            Schema::create('rte_claims', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
                $table->string('status', 12)->default('draft');
                $table->date('submitted_on')->nullable();
                $table->string('portal_ref', 60)->nullable();
                $table->decimal('sanctioned_amount', 12, 2)->nullable();
                $table->timestamps();

                $table->unique(['school_id', 'academic_session_id'], 'uq_rte_claims_session');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'rte_claims')
            ->where('CONSTRAINT_NAME', 'chk_rte_claims_status')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE rte_claims ADD CONSTRAINT chk_rte_claims_status CHECK (status IN ('draft', 'submitted', 'sanctioned', 'received', 'closed'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rte_claims');
    }
};
