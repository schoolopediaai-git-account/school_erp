<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which classes each library serves (LIBRARY_PLAN.md §2). The unique key on
 * (school, class) is the rule "a class belongs to one library only", held
 * by the database as well as by LibrarySetupService.
 *
 * Removing a library deletes its rows here (LibrarySetupService), so its
 * classes are free for another library at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('library_classes')) {
            return;
        }

        Schema::create('library_classes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_id')->constrained('libraries')->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained('school_classes')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'school_class_id'], 'uq_library_classes_class');
            $table->index('library_id', 'idx_library_classes_library');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_classes');
    }
};
