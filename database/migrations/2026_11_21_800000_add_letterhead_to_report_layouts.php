<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The school's letterhead on a report layout (owner, 2026-11-21: "Haan,
 * khali jagah mein"): a layout can keep a room at the top of its first page
 * for the letterhead, and the letterhead uploaded on Settings -> School
 * details prints in that room.
 *
 *   - letterhead_mm: how tall the room is, in mm from the top of the page;
 *     0 = the layout has no room (the letterhead never prints on it);
 *   - print_letterhead: print the letterhead there by default (the tick on
 *     Exam reports starts from it). Off for a school on pre-printed
 *     letterhead paper.
 *
 * Layouts installed from the built-in Classes IX - XII sample (sample_key
 * "senior") keep the top 35 mm blank, so they get a 35 mm room. They print
 * the letterhead only if they print the picture too (plain paper): a layout
 * printing values only is on the school's own stationery, which has the
 * heading already.
 *
 * Resumable: each column is added only when missing; the backfill runs with
 * the first column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('report_layouts', 'print_letterhead')) {
            Schema::table('report_layouts', function (Blueprint $table) {
                $table->boolean('print_letterhead')->default(true)->after('print_background');
            });
        }

        if (! Schema::hasColumn('report_layouts', 'letterhead_mm')) {
            Schema::table('report_layouts', function (Blueprint $table) {
                $table->decimal('letterhead_mm', 5, 1)->default(0)->after('print_background');
            });

            DB::table('report_layouts')
                ->where('sample_key', 'senior')
                ->update(['letterhead_mm' => 35, 'print_letterhead' => DB::raw('print_background')]);
        }
    }

    public function down(): void
    {
        foreach (['letterhead_mm', 'print_letterhead'] as $column) {
            if (Schema::hasColumn('report_layouts', $column)) {
                Schema::table('report_layouts', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
