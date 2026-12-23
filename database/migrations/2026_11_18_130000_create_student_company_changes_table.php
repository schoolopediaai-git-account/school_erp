<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The log of a student's accounts company changing (multi-company plan §5.4):
 * who changed it, when, from which company to which, and how the receipts
 * were treated - `forward` (from `effective_on`, receipts dated on or after
 * it move) or `move` (every receipt of the session moves).
 *
 * Append-only: a row is written by StudentCompanyChangeService and never
 * edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('student_company_changes')) {
            $this->create();
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'student_company_changes')
            ->where('CONSTRAINT_NAME', 'chk_student_company_changes_rule')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE student_company_changes ADD CONSTRAINT chk_student_company_changes_rule CHECK (rule IN ('forward', 'move'))");
        }
    }

    private function create(): void
    {
        Schema::create('student_company_changes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_company_id')->constrained('account_companies');
            $table->foreignId('to_company_id')->constrained('account_companies');
            $table->date('effective_on');
            // forward | move (CHECK below)
            $table->string('rule', 10);
            // What caused it: form, import, quick_edit, api, other.
            $table->string('source', 20)->default('form');
            // How many fee / LWTC receipts were moved between the books.
            $table->unsignedInteger('receipts_moved')->default(0);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->dateTime('created_at', 3)->nullable();
            $table->dateTime('updated_at', 3)->nullable();

            $table->index(['school_id', 'student_id'], 'idx_student_company_changes_student');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_company_changes');
    }
};
