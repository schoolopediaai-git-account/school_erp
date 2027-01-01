<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An optional note the librarian writes when a book comes back ("page 12 is
 * torn"), shown on the library reports.
 *
 * Resumable: the column is added only when missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('library_issues', 'return_note')) {
            Schema::table('library_issues', function (Blueprint $table) {
                $table->string('return_note', 255)->nullable()->after('return_condition');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('library_issues', 'return_note')) {
            Schema::table('library_issues', fn (Blueprint $table) => $table->dropColumn('return_note'));
        }
    }
};
