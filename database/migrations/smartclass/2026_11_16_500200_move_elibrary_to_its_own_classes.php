<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 3.3, E13.2): turns
 * the rows already entered over from the ERP's classes to the E-library's
 * own class list.
 *
 *  1. One sc_classes row for every ERP class in use - ticked on a subject
 *     (sc_subject_classes) or holding a chapter (sc_chapters.class_id). It is
 *     named as the ERP class is now and ordered by its sequence: a one-time
 *     copy of the name, no ERP id is kept. Two ERP classes of one name (two
 *     schools) become one E-library class.
 *  2. A class subject ticked for N classes becomes N subjects, one per
 *     class. The first class (in that order) keeps the original row and id,
 *     so its PDFs and their opens stay where they are; every other class
 *     gets a copy, with the chapters made for that class moved to it - their
 *     topics hang on the chapter and follow, and the chapter's PDFs get the
 *     copy's subject_id. A ticked class with no chapters still gets its
 *     (empty) copy.
 *  3. General subjects are left alone. A class subject with no class ticked
 *     and no chapter cannot be placed; it stays with no class, so it reads
 *     as a general subject from 2026_11_16_500300 on.
 *
 * Removed rows (soft deleted) are moved too, so an old PDF still points at
 * a subject of the right class.
 *
 * The class names live in the main database. This migration therefore sets
 * no $connection: the migrator would make `smartclass` the default
 * connection while it runs, and DB::connection() must stay the main one.
 * Every smart class table is reached through DB::connection('smartclass').
 *
 * Safe to run twice and on an empty database: it acts only while the old
 * columns are there and only on class subjects with no sc_class_id yet. The
 * whole move is one transaction on the smart class database (no DDL in it),
 * so a failure leaves nothing half moved.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sc = DB::connection('smartclass');
        $schema = Schema::connection('smartclass');

        $hasTicks = $schema->hasTable('sc_subject_classes');
        $hasChapterClass = $schema->hasColumn('sc_chapters', 'class_id');

        if (! $hasTicks && ! $hasChapterClass) {
            return;
        }

        $sc->transaction(function () use ($sc, $hasTicks, $hasChapterClass) {
            // Class subjects not placed in an E-library class yet.
            $subjects = $sc->table('sc_subjects')
                ->where('is_class_subject', true)
                ->whereNull('sc_class_id')
                ->orderBy('id')
                ->get();

            if ($subjects->isEmpty()) {
                return;
            }

            $subjectIds = $subjects->pluck('id')->all();

            /** @var array<int, list<int>> $erpClassesOf subject id => ERP class ids */
            $erpClassesOf = [];

            if ($hasTicks) {
                foreach ($sc->table('sc_subject_classes')->whereIn('subject_id', $subjectIds)->get(['subject_id', 'class_id']) as $tick) {
                    $erpClassesOf[(int) $tick->subject_id][] = (int) $tick->class_id;
                }
            }

            $chapters = $hasChapterClass
                ? $sc->table('sc_chapters')->whereIn('subject_id', $subjectIds)->get(['id', 'subject_id', 'class_id'])
                : collect();

            foreach ($chapters as $chapter) {
                $erpClassesOf[(int) $chapter->subject_id][] = (int) $chapter->class_id;
            }

            $classFor = $this->elibraryClasses($sc, array_merge([], ...array_values($erpClassesOf)));

            foreach ($subjects as $subject) {
                $erpIds = array_values(array_unique($erpClassesOf[(int) $subject->id] ?? []));

                if ($erpIds === []) {
                    continue;
                }

                // E-library class id => its position, in the class list's order.
                $targets = [];

                foreach ($erpIds as $erpId) {
                    $targets[$classFor[$erpId]['id']] = $classFor[$erpId]['order'];
                }

                asort($targets);
                $order = array_keys($targets);

                /** @var array<int, int> $subjectIn E-library class id => subject id there */
                $subjectIn = [];

                foreach ($order as $i => $classId) {
                    if ($i === 0) {
                        $sc->table('sc_subjects')->where('id', $subject->id)->update(['sc_class_id' => $classId]);
                        $subjectIn[$classId] = (int) $subject->id;

                        continue;
                    }

                    $subjectIn[$classId] = (int) $sc->table('sc_subjects')->insertGetId([
                        'sc_class_id' => $classId,
                        'name' => $subject->name,
                        'is_class_subject' => true,
                        'short_name' => $subject->short_name,
                        'colour' => $subject->colour,
                        'sort_order' => $subject->sort_order,
                        'is_active' => $subject->is_active,
                        'created_by' => $subject->created_by,
                        'updated_by' => $subject->updated_by,
                        'alive' => $subject->alive,
                        'created_at' => $subject->created_at,
                        'updated_at' => $subject->updated_at,
                        'deleted_at' => $subject->deleted_at,
                    ]);
                }

                // Each chapter goes to the copy for the class it was made for.
                foreach ($chapters->where('subject_id', $subject->id) as $chapter) {
                    $to = $subjectIn[$classFor[(int) $chapter->class_id]['id']];

                    if ($to === (int) $subject->id) {
                        continue;
                    }

                    $sc->table('sc_chapters')->where('id', $chapter->id)->update(['subject_id' => $to]);
                    $sc->table('sc_documents')->where('chapter_id', $chapter->id)->update(['subject_id' => $to]);
                }
            }
        });
    }

    /**
     * Nothing to undo row by row: the split subjects stay split. Rolling the
     * columns back (500100 .. 500500) restores the old shape, empty of ticks.
     */
    public function down(): void {}

    /**
     * One E-library class per ERP class name, made when missing.
     *
     * @param  list<int>  $erpIds
     * @return array<int, array{id: int, order: array{int, int}}> ERP class id => E-library class and its place in the list
     */
    private function elibraryClasses(Connection $sc, array $erpIds): array
    {
        $erpIds = array_values(array_unique($erpIds));

        // Main database, removed classes too: a name, never the id.
        // scope-exempt: a one-time copy of class names across all schools in this database.
        $erp = DB::connection()->table('school_classes')
            ->whereIn('id', $erpIds ?: [0])
            ->get(['id', 'name', 'sequence'])
            ->keyBy('id');

        $out = [];

        foreach ($erpIds as $erpId) {
            $row = $erp->get($erpId);
            $name = $row !== null ? trim((string) $row->name) : '';
            $name = $name !== '' ? $name : 'Class '.$erpId;
            $sequence = $row !== null ? (int) $row->sequence : 0;

            $class = $sc->table('sc_classes')->where('name', $name)->whereNull('deleted_at')->first(['id', 'sort_order']);

            if ($class === null) {
                $id = (int) $sc->table('sc_classes')->insertGetId([
                    'name' => $name,
                    'sort_order' => $sequence,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $class = (object) ['id' => $id, 'sort_order' => $sequence];
            }

            $out[$erpId] = ['id' => (int) $class->id, 'order' => [(int) $class->sort_order, (int) $class->id]];
        }

        return $out;
    }
};
