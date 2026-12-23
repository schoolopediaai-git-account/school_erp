<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who may borrow from a library (LIBRARY_PLAN.md §6): a student or a member
 * of staff. The member ID is the admission number or the employee code -
 * there is no number of its own.
 *
 * With the library's auto_membership on, a student of its classes is a
 * member without a row here; the row is made the first time it is needed
 * (an issue, a block) by LibraryMembershipService::memberFor().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_members')) {
            Schema::create('library_members', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('library_id')->constrained('libraries')->cascadeOnDelete();
                // student, staff - LibraryMember::TYPE_*.
                $table->string('member_type', 10);
                $table->foreignId('student_id')->nullable()->constrained('students')->cascadeOnDelete();
                $table->foreignId('staff_id')->nullable()->constrained('staff')->cascadeOnDelete();
                // active, blocked - LibraryMember::STATUS_*.
                $table->string('status', 10)->default('active');
                $table->string('block_reason', 255)->nullable();
                $table->dateTime('blocked_at')->nullable();
                $table->foreignId('blocked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->date('joined_on')->nullable();
                $table->timestamps();

                // A unique key never compares NULLs, so each holds for its own kind.
                $table->unique(['library_id', 'student_id'], 'uq_library_members_student');
                $table->unique(['library_id', 'staff_id'], 'uq_library_members_staff');
                $table->index(['school_id', 'library_id', 'status'], 'idx_library_members_library');
            });
        }

        $this->check('chk_library_members_type', "member_type IN ('student','staff')");
        $this->check('chk_library_members_status', "status IN ('active','blocked')");
        $this->check('chk_library_members_person', "(member_type = 'student' AND student_id IS NOT NULL AND staff_id IS NULL) OR (member_type = 'staff' AND staff_id IS NOT NULL AND student_id IS NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('library_members');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'library_members')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE library_members ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};
