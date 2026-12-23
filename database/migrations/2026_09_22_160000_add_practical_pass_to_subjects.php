<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two pass marks for a subject examined in theory and practical: the board
 * asks for a pass in each, not only in the total (CBSE: 33% in theory, 33%
 * in practical).
 *
 * pass_percent stays the theory pass mark - for a subject with no practical
 * it is simply the pass mark. practical_pass_percent is the share of the
 * practical marks needed to pass them; left empty, the subject passes on its
 * total as before, so nothing already decided changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('subjects', 'practical_pass_percent')) {
            Schema::table('subjects', function (Blueprint $table) {
                $table->unsignedTinyInteger('practical_pass_percent')->nullable()->after('pass_percent');
            });
        }
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->dropColumn('practical_pass_percent');
        });
    }
};
