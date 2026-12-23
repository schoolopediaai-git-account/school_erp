<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marks distribution types: the parts a result is made of - Theory, Periodic
 * test, Notebook, Subject enrichment - as a list the school keeps (Settings
 * -> Lists -> Exams), not a name typed afresh on every class (owner,
 * 2026-09-23: "id se link ho, hard code text value entry na ho").
 *
 * Each type says how it is counted (lookups.maps_to): the exam paper the date
 * sheet dates, a practical, or class work. A part of a class's distribution
 * points at its type (exam_components.part_id); its title is the type's name
 * as it was when saved. Classes are matched part for part by that id - when
 * a split is saved for several classes, copied, or its papers copied - not by
 * spelling.
 *
 * Every part saved so far is linked to the type of its name: a built-in one
 * where the name matches, else a new value of the school's own, counted the
 * way the part already was.
 */
return new class extends Migration
{
    public function up(): void
    {
        LookupBackfill::seed('mark_part', [
            ['THEORY', 'Theory', 'WRITTEN'],
            ['WRITTEN', 'Written exam', 'WRITTEN'],
            ['TERM_EXAM', 'Term exam', 'WRITTEN'],
            ['PRACTICAL', 'Practical', 'PRACTICAL'],
            ['INTERNAL', 'Internal assessment', 'INTERNAL'],
            ['PERIODIC_TEST', 'Periodic test', 'INTERNAL'],
            ['NOTEBOOK', 'Notebook', 'INTERNAL'],
            ['SUBJECT_ENRICH', 'Subject enrichment', 'INTERNAL'],
            ['ORAL', 'Oral / activity', 'INTERNAL'],
            ['PORTFOLIO', 'Portfolio', 'INTERNAL'],
            ['MULTI_ASSESS', 'Multiple assessment', 'INTERNAL'],
            ['PROJECT', 'Project', 'INTERNAL'],
        ]);

        if (! Schema::hasColumn('exam_components', 'part_id')) {
            Schema::table('exam_components', function (Blueprint $table) {
                $table->foreignId('part_id')->nullable()->after('sequence')->constrained('lookups');
            });
        }

        $parts = DB::table('exam_components')
            ->whereNull('part_id')
            ->select('school_id', 'title', 'source')
            ->distinct()
            ->get();

        foreach ($parts as $part) {
            $id = LookupBackfill::idFor('mark_part', $part->title, (int) $part->school_id);

            // A value made just now says how its part was counted.
            DB::table('lookups')->where('id', $id)->whereNull('maps_to')->update([
                'maps_to' => in_array($part->source, ['WRITTEN', 'PRACTICAL', 'INTERNAL'], true) ? $part->source : 'INTERNAL',
            ]);

            DB::table('exam_components')
                ->where('school_id', $part->school_id)
                ->where('title', $part->title)
                ->whereNull('part_id')
                ->update(['part_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::table('exam_components', function (Blueprint $table) {
            $table->dropConstrainedForeignId('part_id');
        });
    }
};
