<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rows of a staff import that were not imported, each with its reason
 * and the cells exactly as they were on the sheet - what the "Not imported"
 * workbook is built from, so the office can correct and upload them again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_import_rejects')) {
            return;
        }

        Schema::create('staff_import_rejects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_import_id')->constrained()->cascadeOnDelete();
            // The row's number among the data rows (heading not counted).
            $table->unsignedInteger('row_number');
            $table->string('reason', 500);
            $table->json('cells');
            $table->timestamps();

            $table->index(['staff_import_id', 'row_number'], 'idx_staff_import_rejects_row');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_import_rejects');
    }
};
