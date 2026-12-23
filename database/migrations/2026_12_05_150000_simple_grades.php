<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Simple grades (docs/design/simple-grades-plan.md): a subject picks its grade
 * scale, one scale grades totals, two result types (Number / Grade).
 *
 * Resumable step by step. The live server gets the same in
 * database/updates/simple-grades-2026-12-05.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('grade_scales', 'for_total')) {
            Schema::table('grade_scales', function (Blueprint $table) {
                $table->boolean('for_total')->default(false)->after('kind');
            });
        }

        if (! Schema::hasColumn('subjects', 'grade_scale_id')) {
            Schema::table('subjects', function (Blueprint $table) {
                $table->foreignId('grade_scale_id')->nullable()->after('result_id')->constrained('grade_scales')->nullOnDelete();
            });
        }

        foreach (DB::table('schools')->pluck('id') as $schoolId) {
            $this->backfill((int) $schoolId);
        }

        // How a scale's grades are given follows its latest bands: every grade
        // with a percentage - marks turn into it and it may be picked (BOTH);
        // none - picked only (DIRECT).
        foreach (DB::table('grade_scales')->whereNull('deleted_at')->get(['id']) as $scale) {
            $version = DB::table('grade_scale_versions')->where('grade_scale_id', $scale->id)->whereNull('deleted_at')
                ->orderByDesc('effective_from')->orderByDesc('id')->value('id');
            $bands = DB::table('grade_bands')->where('grade_scale_version_id', $version)->get(['min_percent']);

            if ($bands->isNotEmpty()) {
                DB::table('grade_scales')->where('id', $scale->id)
                    ->update(['kind' => $bands->every(fn ($b) => $b->min_percent !== null) ? 'BOTH' : 'DIRECT']);
            }
        }

        // Two result types: Number and Grade.
        DB::table('lookups')->where('school_id', 0)->where('type', 'subject_result')->where('code', 'MARKS')->update(['name' => 'Number']);
        DB::table('lookups')->where('school_id', 0)->where('type', 'subject_result')->where('code', 'MARKS_OR_GRADE')->update(['name' => 'Grade']);
    }

    /** The old part + class matching, written down once per subject. */
    private function backfill(int $schoolId): void
    {
        $scales = DB::table('grade_scales')->where('school_id', $schoolId)->whereNull('deleted_at')->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'kind']);

        if ($scales->isEmpty()) {
            $this->mergeResultTypes($schoolId);

            return;
        }

        $uses = DB::table('grade_scale_uses')->whereIn('grade_scale_id', $scales->pluck('id'))->get()->groupBy('grade_scale_id');
        $converts = fn (object $scale) => in_array($scale->kind, ['MARKS', 'BOTH'], true);
        $picked = fn (object $scale) => in_array($scale->kind, ['DIRECT', 'BOTH'], true);

        $kindId = fn (string $code) => DB::table('lookups')->where('type', 'subject_kind')->where('code', $code)
            ->whereIn('school_id', [0, $schoolId])->orderByDesc('school_id')->value('id');

        $match = function (?int $partId, ?int $classId, bool $needsMarks) use ($scales, $uses, $converts, $picked): ?int {
            $best = null;
            $bestScore = -1;

            foreach ($scales as $scale) {
                if ($needsMarks && ! $converts($scale)) {
                    continue;
                }

                foreach ($uses->get($scale->id, collect()) as $use) {
                    if (($use->report_card_part_id && (int) $use->report_card_part_id !== $partId)
                        || ($use->school_class_id && (int) $use->school_class_id !== $classId)) {
                        continue;
                    }

                    $score = ($use->school_class_id ? 4 : 0) + ($use->report_card_part_id ? 2 : 0)
                        + (! $needsMarks && $picked($scale) ? 1 : 0);

                    if ($score > $bestScore) {
                        [$best, $bestScore] = [(int) $scale->id, $score];
                    }
                }
            }

            return $best;
        };

        // The scale that grades totals: the marks scale most Number subjects had.
        $totals = [];

        foreach (DB::table('subjects')->where('school_id', $schoolId)->whereNull('deleted_at')->get(['id', 'category', 'result_as', 'grade_scale_id']) as $subject) {
            $classId = DB::table('class_subject')->where('subject_id', $subject->id)->where('is_active', true)->orderBy('school_class_id')->value('school_class_id');
            $partId = $subject->category ? $kindId((string) $subject->category) : null;
            $number = $subject->result_as === 'MARKS';

            if ($number) {
                $total = $match($partId, $classId ? (int) $classId : null, true);
                if ($total) {
                    $totals[$total] = ($totals[$total] ?? 0) + 1;
                }
            }

            if ($subject->grade_scale_id === null) {
                // A Number subject keeps a scale only when it has one of its own
                // marks scale (its grade column); a Grade subject the one its
                // grades were picked from, or its marks turned into.
                $scaleId = $number
                    ? null
                    : $match($partId, $classId ? (int) $classId : null, $subject->result_as === 'MARKS_TO_GRADE');

                if ($scaleId) {
                    DB::table('subjects')->where('id', $subject->id)->update(['grade_scale_id' => $scaleId]);
                }
            }
        }

        if (! DB::table('grade_scales')->where('school_id', $schoolId)->where('for_total', true)->exists()) {
            arsort($totals);
            $total = array_key_first($totals);

            if ($total) {
                DB::table('grade_scales')->where('id', $total)->update(['for_total' => true]);
            }
        }

        $this->mergeResultTypes($schoolId);
    }

    /** GRADE and MARKS_TO_GRADE subjects become Grade (MARKS_OR_GRADE). */
    private function mergeResultTypes(int $schoolId): void
    {
        $grade = DB::table('lookups')->where('type', 'subject_result')->where('code', 'MARKS_OR_GRADE')->where('school_id', 0)->value('id');

        DB::table('subjects')->where('school_id', $schoolId)->whereIn('result_as', ['GRADE', 'MARKS_TO_GRADE'])
            ->update(['result_as' => 'MARKS_OR_GRADE', 'result_id' => $grade, 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('subjects', 'grade_scale_id')) {
            Schema::table('subjects', function (Blueprint $table) {
                $table->dropConstrainedForeignId('grade_scale_id');
            });
        }

        if (Schema::hasColumn('grade_scales', 'for_total')) {
            Schema::table('grade_scales', fn (Blueprint $table) => $table->dropColumn('for_total'));
        }
    }
};
