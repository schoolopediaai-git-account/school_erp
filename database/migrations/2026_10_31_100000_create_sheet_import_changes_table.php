<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each imported row did to the register: the person it added or
 * changed, and every column that changed, before and after - what the
 * "Changes made by imports" page reads (students and staff alike).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sheet_import_changes')) {
            return;
        }

        Schema::create('sheet_import_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            // 'students' or 'staff' - which import table import_id points at.
            $table->string('register', 20);
            $table->unsignedBigInteger('import_id');
            // The row's number among the data rows (heading not counted).
            $table->unsignedInteger('row_number');
            // The student or member of staff, by id; who is kept as written
            // then, so the line still reads after the person is removed.
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('who', 190)->nullable();
            // 'created' or 'updated'.
            $table->string('outcome', 10);
            // list of {column, old, new}, in the export's column order.
            $table->json('changes');
            $table->timestamps();

            $table->index(['school_id', 'register', 'import_id'], 'idx_sheet_import_changes_import');
            $table->index(['register', 'record_id'], 'idx_sheet_import_changes_record');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sheet_import_changes');
    }
};
