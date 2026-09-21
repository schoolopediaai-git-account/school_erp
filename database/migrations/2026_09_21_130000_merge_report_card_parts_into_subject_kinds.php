<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One list, not two: a subject kind IS its part of the report card.
 *
 * Until now a school kept "Subject kinds" (Language, Additional) and "Report
 * card parts" (Scholastic, Co-scholastic), and every kind pointed at a part.
 * People could not tell the two apart. From here each kind prints as its own
 * part of the report card, and says itself whether a new subject of that kind
 * starts marked or graded - what the part used to say.
 *
 *   - lookups (subject_kind).maps_to   was a part's code; now MARKS or GRADE
 *   - subjects.category                was the part's code; now the kind's code
 *   - grade_scale_uses.report_card_part_id   now points at a kind
 *   - report_card_part                 gone from Settings -> Lists
 *
 * A part no kind matches (by code, then by name) becomes a kind. A school's
 * own kind that used to sit inside a part becomes a part of its own, taking
 * that part's marks-or-grade and its grade scales with it, so nothing grades
 * differently the day after.
 *
 * Resumable: a kind already saying MARKS or GRADE is left as it is, and every
 * other step only acts on what is still in the old shape.
 */
return new class extends Migration
{
    private const BEHAVIOURS = ['MARKS', 'GRADE'];

    public function up(): void
    {
        $now = now();
        $parts = DB::table('lookups')->where('type', 'report_card_part')->get();
        $kinds = fn () => DB::table('lookups')->where('type', 'subject_kind')->get();

        /** The part a school sees under a code: its own row, else the national one. */
        $partFor = fn (int $schoolId, ?string $code) => $parts->where('code', $code)->where('school_id', $schoolId)->first()
            ?? $parts->where('code', $code)->where('school_id', 0)->first();

        // 1. A kind that still points at a part takes that part's marks or
        //    grade. Remember which part it came from, for its grade scales.
        $cameFrom = [];

        foreach ($kinds() as $kind) {
            if (in_array($kind->maps_to, self::BEHAVIOURS, true)) {
                continue;
            }

            $part = $partFor((int) $kind->school_id, $kind->maps_to);
            $cameFrom[$kind->id] = $part?->id;

            DB::table('lookups')->where('id', $kind->id)->update([
                'maps_to' => in_array($part?->maps_to, self::BEHAVIOURS, true) ? $part->maps_to : 'MARKS',
                'updated_at' => $now,
            ]);
        }

        // 2. Every part becomes a kind: the kind of the same code, else one of
        //    the same name, else a new kind.
        $kindForPart = [];

        foreach ($parts as $part) {
            $all = $kinds();
            $match = $all->where('school_id', $part->school_id)->where('code', $part->code)->first()
                ?? $all->where('school_id', $part->school_id)
                    ->first(fn ($k) => mb_strtolower(trim($k->name)) === mb_strtolower(trim($part->name)));

            if (! $match) {
                $id = DB::table('lookups')->insertGetId([
                    'school_id' => $part->school_id,
                    'board_code' => $part->board_code,
                    'type' => 'subject_kind',
                    'code' => $part->code,
                    'name' => $part->name,
                    'maps_to' => in_array($part->maps_to, self::BEHAVIOURS, true) ? $part->maps_to : 'MARKS',
                    'sort_order' => $part->sort_order,
                    'is_active' => $part->is_active,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $match = DB::table('lookups')->find($id);
            } elseif (! isset($cameFrom[$match->id]) || $cameFrom[$match->id] !== $part->id) {
                // Matched by name: the part's marks or grade wins, since that
                // is what its subjects were graded by.
                DB::table('lookups')->where('id', $match->id)->update([
                    'maps_to' => in_array($part->maps_to, self::BEHAVIOURS, true) ? $part->maps_to : $match->maps_to,
                    'updated_at' => $now,
                ]);
            }

            $kindForPart[$part->id] = $match->id;
        }

        // 3. Grade scales that applied to a part now apply to its kind, and to
        //    every kind that used to sit inside it.
        foreach (DB::table('grade_scale_uses')->whereIn('report_card_part_id', $parts->pluck('id'))->get() as $use) {
            $kindIds = collect([$kindForPart[$use->report_card_part_id] ?? null])
                ->merge(collect($cameFrom)->filter(fn ($partId) => $partId === $use->report_card_part_id)->keys())
                ->filter()->unique()->values();

            foreach ($kindIds as $i => $kindId) {
                if ($i === 0) {
                    DB::table('grade_scale_uses')->where('id', $use->id)->update(['report_card_part_id' => $kindId, 'updated_at' => $now]);

                    continue;
                }

                DB::table('grade_scale_uses')->insertOrIgnore([
                    'school_id' => $use->school_id,
                    'grade_scale_id' => $use->grade_scale_id,
                    'report_card_part_id' => $kindId,
                    'school_class_id' => $use->school_class_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 4. A subject's part is its kind. One with no kind yet takes the kind
        //    its old part became.
        $codes = DB::table('lookups')->where('type', 'subject_kind')->pluck('code', 'id');

        foreach (DB::table('subjects')->get(['id', 'school_id', 'kind_id', 'category']) as $subject) {
            $kindId = $subject->kind_id;

            if (! $kindId && ($part = $partFor((int) $subject->school_id, $subject->category))) {
                $kindId = $kindForPart[$part->id] ?? null;
            }

            if ($kindId && isset($codes[$kindId]) && ($subject->kind_id !== $kindId || $subject->category !== $codes[$kindId])) {
                DB::table('subjects')->where('id', $subject->id)->update(['kind_id' => $kindId, 'category' => $codes[$kindId]]);
            }
        }

        // 5. The parts list itself.
        DB::table('lookups')->where('type', 'report_card_part')->delete();
    }

    public function down(): void
    {
        // Two lists cannot be told apart again from one; restore from a backup.
    }
};
