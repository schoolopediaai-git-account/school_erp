<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The librarians of each library (LIBRARY_PLAN.md §3). A librarian sees only
 * the libraries listed here against their staff record (LibraryScope); one
 * person may run both.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('library_staff')) {
            return;
        }

        Schema::create('library_staff', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_id')->constrained('libraries')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['library_id', 'staff_id'], 'uq_library_staff');
            $table->index(['school_id', 'staff_id'], 'idx_library_staff_staff');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_staff');
    }
};
