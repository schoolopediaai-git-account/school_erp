<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reports -> Deleted fees (owner, 2026-12-02): one row a fee, waive off or
 * concession deleted, as it was, with who deleted it, when and why. Written
 * once and never changed.
 *
 * An admin or principal role already edited on Settings -> Permissions is
 * given the report here.
 */
return new class extends Migration
{
    private const PAGE = 'reports.fees.deleted';

    public function up(): void
    {
        if (! Schema::hasTable('fee_entry_deletions')) {
            Schema::create('fee_entry_deletions', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained('academic_sessions')->cascadeOnDelete();
                $table->foreignId('student_id')->constrained()->cascadeOnDelete();
                // Null for a waive off or concession: it has no receipt.
                $table->unsignedBigInteger('fee_receipt_id')->nullable()->index('idx_fee_entry_deletions_receipt');
                $table->string('receipt_no', 60)->nullable();
                // The day the entry was dated.
                $table->date('entry_date');
                // RECEIPT, or a kind of relief (FeeConcessionReportService::KINDS).
                $table->string('kind', 20);
                $table->string('label', 200);
                $table->foreignId('mode_id')->nullable()->constrained('lookups')->nullOnDelete();
                $table->decimal('amount', 12, 2);
                $table->decimal('fine_amount', 12, 2)->default(0);
                $table->string('reason', 200);
                $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('deleted_on')->nullable();

                $table->index(['academic_session_id', 'deleted_on'], 'idx_fee_entry_deletions_session');
            });
        }

        $roles = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')
            ->whereIn('code', ['admin', 'principal'])->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::PAGE, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::PAGE)->delete();
        DB::table('user_abilities')->where('ability', self::PAGE)->delete();
        Schema::dropIfExists('fee_entry_deletions');
    }
};
