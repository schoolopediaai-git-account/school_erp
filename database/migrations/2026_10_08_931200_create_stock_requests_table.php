<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a teacher or a department asked the store for (inventory-module.md
 * §5.8, M19-31). Written only by StockRequestService.
 *
 * `asked_by` is the login that asked; `staff_id` that person's staff record
 * when they have one; `department_id` the `department` lookup it is for
 * (nullable - a teacher may ask for themselves). The store keeper's Stock out
 * goes to both.
 *
 * status: waiting (nothing given yet), part_given (some given, the rest still
 * waiting), given (everything), refused (the store said no - to all of it,
 * or to the rest after a part was given), cancelled (the asker took it back
 * before anything was given).
 *
 * Resumable: the table is created only if missing, the CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_requests')) {
            Schema::create('stock_requests', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('number', 30);
                $table->foreignId('asked_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('staff_id')->nullable()->constrained('staff')->restrictOnDelete();
                $table->foreignId('department_id')->nullable()->constrained('lookups')->restrictOnDelete();
                $table->date('needed_by')->nullable();
                $table->string('status', 12)->default('waiting');
                $table->string('note', 500)->nullable();
                $table->string('refused_reason', 300)->nullable();
                $table->foreignId('refused_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('refused_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamp('given_at')->nullable();
                $table->timestamps();

                $table->unique(['school_id', 'number'], 'uq_stock_requests_number');
                $table->index(['school_id', 'status', 'needed_by'], 'idx_stock_requests_status');
                $table->index(['school_id', 'asked_by'], 'idx_stock_requests_asker');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'stock_requests')
            ->where('CONSTRAINT_NAME', 'chk_stock_requests_status')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE stock_requests ADD CONSTRAINT chk_stock_requests_status CHECK (status IN ('waiting','part_given','given','refused','cancelled'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_requests');
    }
};
