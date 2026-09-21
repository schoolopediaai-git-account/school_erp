<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ReportCardController;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\Student;
use App\Services\ResultService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Results, read (M12-09). Only what has been published: an unpublished
 * result is the office's unfinished work. The same stored results the
 * screens and the report cards read.
 */
class ResultController extends Controller
{
    /** This session's published results. */
    public function index(ResultService $results): JsonResponse
    {
        return response()->json([
            'data' => $results->setups()
                ->filter(fn (ResultSetup $s) => $s->isPublished())
                ->map(fn (ResultSetup $s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'title' => $s->title(),
                    'published_at' => $s->published_at->toIso8601String(),
                    'classes' => $s->classes->pluck('code')->values(),
                ])->values(),
        ]);
    }

    /** One student's published result. */
    public function show(ResultSetup $setup, Student $student): JsonResponse
    {
        abort_unless($setup->isPublished(), 404);

        $result = Result::query()->where('result_setup_id', $setup->id)->where('student_id', $student->id)->firstOrFail();

        return response()->json(['data' => [
            'id' => $result->id,
            'result' => $setup->name,
            'student' => ['id' => $student->id, 'name' => $student->fullName(), 'admission_no' => $student->admission_no],
            'obtained' => (float) $result->obtained,
            'max' => (float) $result->max,
            'percent' => $result->percent === null ? null : (float) $result->percent,
            'grade' => $result->grade,
            'rank' => $result->rank,
            'section_rank' => $result->section_rank,
            'status' => $result->status,
            'status_label' => $result->statusLabel(),
            'attendance_percent' => $result->attendance_percent === null ? null : (float) $result->attendance_percent,
            'remark' => app(ResultService::class)->remarkFor($result),
            'subjects' => collect($result->subjects)->map(fn (array $s) => [
                'code' => $s['code'],
                'name' => $s['name'],
                'part' => $s['part'],
                'graded' => $s['graded'],
                'obtained' => $s['obtained'],
                'max' => $s['max'],
                'percent' => $s['percent'],
                'grade' => $s['grade'],
                'passed' => $s['passed'],
                'absent' => $s['absent'],
            ])->values(),
            'report_card_url' => url('/api/v1/results/cards/'.$result->id),
        ]]);
    }

    /** The report card PDF of a published result. */
    public function card(Result $result, ResultService $results): Response
    {
        abort_unless($result->setup?->isPublished(), 404);

        return app(ReportCardController::class)->show($result, $results);
    }
}
