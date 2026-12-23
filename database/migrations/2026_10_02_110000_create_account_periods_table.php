<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Month locks (M10-13). A month with no row, or a row whose locked_at is
 * null, is open. Locking writes the row; unlocking clears locked_at and keeps
 * the row, so the last unlock stays visible.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('account_periods')) {
            return;
        }

        Schema::create('account_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained()->cascadeOnDelete();
            // The first day of the month this row is about.
            $table->date('month_start');
            $table->dateTime('locked_at', 3)->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('unlocked_at', 3)->nullable();
            $table->foreignId('unlocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'month_start'], 'uq_account_period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_periods');
    }
};
