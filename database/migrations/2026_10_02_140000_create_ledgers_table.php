<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every account the school posts to (M10-02): Cash, SBI Current A/c,
 * Tuition fee, Electricity, Sharma Stationers.
 *
 * `system_key` is how code finds a ledger it depends on ('cash',
 * 'fee_head:12', 'late_fine') without ever matching on a name the school may
 * rename. Unique per school. No balance column: a balance is the sum of the
 * ledger's voucher lines (ADR-009).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ledgers')) {
            Schema::create('ledgers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('account_group_id')->constrained();
                $table->string('name', 120);
                $table->string('code', 30)->nullable();
                // cash · bank · party · general
                $table->string('kind', 10)->default('general');
                $table->string('system_key', 60)->nullable();
                $table->string('bank_name', 120)->nullable();
                $table->string('account_no', 40)->nullable();
                $table->string('ifsc', 11)->nullable();
                $table->string('branch', 120)->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedTinyInteger('alive')->nullable()->default(1);
                $table->softDeletes();
                $table->timestamps();

                $table->unique(['school_id', 'system_key'], 'uq_ledger_key');
                $table->unique(['school_id', 'name', 'alive'], 'uq_ledger_name_alive');
                $table->index(['school_id', 'kind', 'is_active'], 'idx_ledgers_kind');
            });
        }

        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'ledgers')
            ->where('CONSTRAINT_NAME', 'chk_ledger_kind')
            ->exists();

        if (! $hasCheck) {
            DB::statement("ALTER TABLE ledgers ADD CONSTRAINT chk_ledger_kind CHECK (kind IN ('cash', 'bank', 'party', 'general'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ledgers');
    }
};
