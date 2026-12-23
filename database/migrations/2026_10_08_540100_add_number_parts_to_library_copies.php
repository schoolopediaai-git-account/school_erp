<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The book number split once, when the copy is written: "P-0012" is prefix
 * "p-" (lower case, as the collation compares) and number 12. The next
 * automatic number is then one indexed MAX() on (school, prefix) instead of
 * a REGEXP over every copy of the library - which made a 5,000-book import
 * crawl, since every row asked again (LibraryBookService::highestNumber).
 *
 * LibraryCopy fills both on every save; existing copies are filled here.
 * Resumable: the columns are added only when missing, and the fill touches
 * only rows not filled yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('library_copies', 'number_seq')) {
            Schema::table('library_copies', function (Blueprint $table) {
                // Everything before the trailing digits, lower case; null when the number does not end in digits.
                $table->string('number_prefix', 30)->nullable()->after('accession_no');
                $table->unsignedBigInteger('number_seq')->nullable()->after('number_prefix');
                $table->index(['school_id', 'number_prefix', 'number_seq'], 'idx_library_copies_number');
            });
        }

        DB::table('library_copies')
            ->whereNull('number_seq')
            ->orderBy('id')
            ->select(['id', 'accession_no'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    if (preg_match('/^(.*?)(\d{1,18})$/u', (string) $row->accession_no, $m) !== 1) {
                        continue;
                    }

                    DB::table('library_copies')->where('id', $row->id)->update([
                        'number_prefix' => mb_strtolower($m[1]),
                        'number_seq' => (int) $m[2],
                    ]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('library_copies', 'number_seq')) {
            Schema::table('library_copies', function (Blueprint $table) {
                $table->dropIndex('idx_library_copies_number');
                $table->dropColumn(['number_prefix', 'number_seq']);
            });
        }
    }
};
