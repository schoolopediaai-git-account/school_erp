<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A school's library - one, or two ("Primary" and "Senior"), named by the
 * school (LIBRARY_PLAN.md §2). Each carries its own lending rules, so the
 * primary library can lend one book for a week while the senior one lends
 * two for a fortnight.
 *
 * `code` is the prefix of the library's book numbers (P-0001). A removed
 * library frees its name and code through `alive` (SoftDeletesKeepingKeys).
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('libraries')) {
            Schema::create('libraries', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('name', 100);
                // The book number prefix: "P" makes P-0001.
                $table->string('code', 10);
                // Lending rules (LIBRARY_TASKS.md, decided defaults).
                $table->unsignedSmallInteger('loan_days')->default(15);
                $table->unsignedTinyInteger('max_books_student')->default(2);
                $table->unsignedTinyInteger('max_books_staff')->default(5);
                // Days out after which a book is "late" in red, and the librarian is told.
                $table->unsignedSmallInteger('due_alert_days')->default(30);
                // Every student of the library's classes is a member without a row.
                $table->boolean('auto_membership')->default(true);
                $table->boolean('staff_allowed')->default(true);
                // A late book stops a new issue rather than only warning.
                $table->boolean('block_when_overdue')->default(false);
                $table->unsignedTinyInteger('max_renewals')->default(2);
                // Fines are written to the fee ledger (wave 3); these are the rule only.
                $table->boolean('fine_enabled')->default(false);
                $table->decimal('fine_per_day', 12, 2)->default(0);
                $table->decimal('fine_max', 12, 2)->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->unsignedTinyInteger('alive')->nullable()->default(1);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['school_id', 'code', 'alive'], 'uq_libraries_code_alive');
                $table->unique(['school_id', 'name', 'alive'], 'uq_libraries_name_alive');
            });
        }

        $this->check('chk_libraries_rules', 'loan_days > 0 AND max_books_student > 0 AND max_books_staff > 0 AND due_alert_days > 0');
        $this->check('chk_libraries_fine', 'fine_per_day >= 0 AND (fine_max IS NULL OR fine_max >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('libraries');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'libraries')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE libraries ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};
