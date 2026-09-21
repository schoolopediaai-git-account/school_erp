<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff leave (M17-02, M17-03): the kinds of leave a school gives, how much
 * of each a person has this session, and every request with what became of
 * it.
 *
 * Three tables and one deliberate absence: there is no "days used" column.
 * What somebody has taken is the sum of their approved requests, worked out
 * when asked. A stored total drifts the first time a request is cancelled or
 * a date is corrected, and a leave balance that disagrees with the register
 * is worse than no balance at all.
 *
 * Days are decimal because half a day is a real answer, and they count only
 * the days the school was open - a Sunday or a declared holiday inside a
 * leave is not leave (docs/rules/attendance.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('code', 12);
            $table->string('name', 60);
            // Null: as much as is approved (leave without pay, on duty).
            $table->decimal('days_per_year', 5, 1)->nullable();
            $table->boolean('is_paid')->default(true);
            $table->boolean('half_day_allowed')->default(true);
            $table->boolean('carries_forward')->default(false);
            // A medical certificate after this many days in one go.
            $table->unsignedTinyInteger('document_after_days')->nullable();
            $table->string('note', 160)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['school_id', 'code'], 'uq_leave_types_school_code');
        });

        // What one person is given this session: the year's allotment plus
        // anything carried in from last year.
        Schema::create('leave_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignId('leave_type_id')->constrained()->cascadeOnDelete();
            $table->decimal('allotted', 5, 1)->default(0);
            $table->decimal('carried_in', 5, 1)->default(0);
            $table->timestamps();

            $table->unique(['academic_session_id', 'staff_id', 'leave_type_id'], 'uq_leave_balance');
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignId('leave_type_id')->constrained()->cascadeOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            // FIRST or SECOND half, on a single-day leave.
            $table->string('half_day', 8)->nullable();
            // Working days only, so a Sunday inside a break is not counted.
            $table->decimal('days', 4, 1);
            $table->text('reason')->nullable();
            $table->string('status', 12)->default('PENDING');
            $table->text('decision_note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['school_id', 'status', 'from_date'], 'idx_leave_requests_queue');
            $table->index(['academic_session_id', 'staff_id', 'status'], 'idx_leave_requests_person');
            $table->index(['school_id', 'from_date', 'to_date'], 'idx_leave_requests_dates');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('leave_balances');
        Schema::dropIfExists('leave_types');
    }
};
