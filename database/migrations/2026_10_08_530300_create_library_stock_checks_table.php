<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A stock check (L-22, LIBRARY_PLAN.md §11.8): the librarian scans every
 * book on the shelves, over as many days as it takes; what was not scanned
 * is the "not found" list. One check open per library at a time
 * (`open_library_id`, a stored generated column with a unique key).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('library_stock_checks')) {
            return;
        }

        Schema::create('library_stock_checks', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_id')->constrained('libraries')->restrictOnDelete();
            $table->dateTime('started_at', 3);
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('finished_at', 3)->nullable();
            $table->foreignId('finished_by')->nullable()->constrained('users')->nullOnDelete();
            // How many not-found copies were marked lost when it finished.
            $table->unsignedInteger('marked_lost')->default(0);
            $table->unsignedBigInteger('open_library_id')
                ->nullable()
                ->storedAs('IF(finished_at IS NULL, library_id, NULL)');
            $table->timestamps();

            $table->unique('open_library_id', 'uq_library_stock_checks_open');
            $table->index(['school_id', 'library_id', 'started_at'], 'idx_library_stock_checks_library');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_stock_checks');
    }
};
