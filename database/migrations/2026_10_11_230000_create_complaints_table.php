<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Complaints at the front desk (front-desk-module.md §6, M23-32). Written
 * only by ComplaintService.
 *
 * Who complained is one of four kinds (complainant_type): a PARENT, a member
 * of STAFF, a STUDENT - each picked from the school's own records, so it has
 * its own foreign key - or OTHER, a name typed in. The name and mobile are
 * copied in either way: the record still reads as a sentence after the
 * person's own record is changed or removed. Three nullable keys rather than
 * one "complainant_id" so the database refuses an id that points nowhere.
 *
 * status is a state machine, not a vocabulary: OPEN, IN_PROGRESS, RESOLVED
 * (needs `resolution` - what was done), CLOSED (shut without a fix; the
 * reason is the closing update's note). `closed_at` is when it became
 * RESOLVED or CLOSED; reopening clears it.
 *
 * Not per session: a complaint made in March is still open in April.
 *
 * Resumable: the table is created only if missing, the CHECKs only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('complaints')) {
            Schema::create('complaints', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();

                $table->string('complainant_type', 10);
                $table->foreignId('guardian_id')->nullable()->constrained('guardians')->nullOnDelete();
                $table->foreignId('complainant_staff_id')->nullable()->constrained('staff')->nullOnDelete();
                $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete();
                $table->string('complainant_name', 120);
                $table->string('mobile', 10)->nullable();

                $table->foreignId('type_id')->constrained('lookups')->restrictOnDelete();
                $table->foreignId('source_id')->nullable()->constrained('lookups')->restrictOnDelete();
                $table->text('description');
                $table->date('complained_on');

                $table->foreignId('assigned_staff_id')->nullable()->constrained('staff')->nullOnDelete();
                $table->string('status', 12)->default('OPEN');
                $table->text('resolution')->nullable();
                $table->dateTime('closed_at')->nullable();

                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                // The tabs: this status, oldest first.
                $table->index(['school_id', 'status', 'complained_on'], 'idx_complaints_status');
                // "Given to me" - what an assigned teacher's page reads.
                $table->index(['school_id', 'assigned_staff_id', 'status'], 'idx_complaints_assigned');
                $table->index(['school_id', 'mobile'], 'idx_complaints_mobile');
            });
        }

        $this->check('chk_complaints_status', "status IN ('OPEN','IN_PROGRESS','RESOLVED','CLOSED')");
        $this->check('chk_complaints_complainant', "complainant_type IN ('PARENT','STAFF','STUDENT','OTHER')");
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'complaints')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE complaints ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('complaints');
    }
};
