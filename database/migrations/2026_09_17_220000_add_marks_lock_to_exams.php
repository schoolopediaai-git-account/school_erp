<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Closing an exam's marks entry (M11-07): once every subject list is handed
 * in, the principal closes the whole exam. Nothing in it changes - not even a
 * reopen - until it is opened again, with a reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->timestamp('marks_closed_at')->nullable()->after('published_at');
            $table->foreignId('marks_closed_by')->nullable()->after('marks_closed_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marks_closed_by');
            $table->dropColumn('marks_closed_at');
        });
    }
};
