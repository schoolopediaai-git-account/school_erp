<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Each copy scanned in a stock check - once; a second scan of it adds nothing. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('library_stock_check_scans')) {
            return;
        }

        Schema::create('library_stock_check_scans', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_stock_check_id')->constrained('library_stock_checks')->cascadeOnDelete();
            $table->foreignId('library_copy_id')->constrained('library_copies')->restrictOnDelete();
            $table->foreignId('scanned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('scanned_at', 3);

            $table->unique(['library_stock_check_id', 'library_copy_id'], 'uq_library_stock_check_scans');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_stock_check_scans');
    }
};
