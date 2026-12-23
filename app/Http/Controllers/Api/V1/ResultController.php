<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ReadsOneStudent;
use App\Http\Controllers\Controller;
use App\Http\Controllers\ReportCardController;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\Student;
use App\Services\ResultRosterService;
use App\Services\ResultService;
use App\Support\Access\Abilities;
use App\Support\Access\TeachingScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Results, read (M12-09). Only what has been published: an unpublished
 * result is the office's unfinished work. The same stored results the
 * screens and the report cards read.
 */
class ResultController extends Controller
{
    use ReadsOneStudent;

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

    /**
     * GET /results/{setup}/filters - the classes this published result covers
     * and their sections, for the staff Results screen. Needs only
     * `exams.results`, not the Students permission (ResultRosterService).
     */
    public function filters(Request $request, ResultSetup $setup, ResultRosterService $roster): JsonResponse
    {
        abort_unless($setup->isPublished(), 404);

        return response()->json(['data' => ['classes' => $roster->filters($setup, $request->user())]]);
    }

    /** GET /results/{setup}/students?class_id&section_id - the section's students with their result. */
    public function students(Request $request, ResultSetup $setup, ResultRosterService $roster): JsonResponse
    {
        abort_unless($setup->isPublished(), 404);

        $data = $request->validate([
            'class_id' => ['required', 'integer'],
            'section_id' => ['required', 'integer'],
        ]);

        return response()->json([
            'data' => $roster->students($setup, (int) $data['class_id'], (int) $data['section_id'], $request->user())->all(),
        ]);
    }

    /** One student's published result. */
    public function show(ResultSetup $setup, Student $student): JsonResponse
    {
        abort_unless($setup->isPublished(), 404);

        $result = Result::query()->where('result_setup_id', $setup->id)->where('student_id', $student->id)->firstOrFail();

        // A teacher: only a student of a class they teach.
        abort_unless(app(TeachingScope::class)->allowsRecord(auth()->user(), $student->id, (int) $result->school_class_id, $result->section_id, $setup->academic_session_id), 403);

        return response()->json(['data' => $this->present($result->setRelation('setup', $setup), $student, url('/api/v1/results/cards/'.$result->id))]);
    }

    /** The report card PDF of a published result. */
    public function card(Result $result, ResultService $results): Response
    {
        abort_unless($result->setup?->isPublished(), 404);

        return app(ReportCardController::class)->show($result, $results);
    }

    /**
     * GET /students/{student}/results - every published result of this
     * child, newest session first: the parent app's Results page.
     *
     * Published is what "the school has made it visible" means: a result
     * being made, or one taken back for corrections, is not sent at all.
     * Staff see the results of the classes they teach (each result is
     * checked against the class it was made for, so last year's class is
     * last year's teacher's).
     */
    public function student(Request $request, Student $student): JsonResponse
    {
        $user = $this->authorizeStudentRead($request, $student, __('Results'), ['exams.results'], Abilities::CHILD_RESULTS);
        $scope = app(TeachingScope::class);

        $results = Result::query()
            ->where('student_id', $student->id)
            ->whereHas('setup', fn ($q) => $q->whereNotNull('published_at'))
            ->with('setup.academicSession')
            ->get()
            ->filter(fn (Result $r) => $scope->allowsRecord($user, $student->id, (int) $r->school_class_id, $r->section_id, $r->setup->academic_session_id))
            ->sortByDesc(fn (Result $r) => [$r->setup->academicSession?->starts_on?->toDateString(), $r->setup->published_at?->getTimestamp()])
            ->values();

        return response()->json([
            'data' => $results->map(fn (Result $r) => $this->present(
                $r,
                $student,
                route('api.students.results.card', ['student' => $student->id, 'result' => $r->id]),
            ))->all(),
        ]);
    }

    /** GET /students/{student}/results/{result}/card - that child's report card PDF. */
    public function studentCard(Request $request, Student $student, Result $result, ResultService $results): Response
    {
        $user = $this->authorizeStudentRead($request, $student, __('Results'), ['exams.results'], Abilities::CHILD_RESULTS);

        // Another child's result under this child's address is no result of theirs.
        abort_unless((int) $result->student_id === (int) $student->id && $result->setup?->isPublished(), 404);

        // Staff: the class the result was made for, which may be last year's.
        if (! app(TeachingScope::class)->allowsRecord($user, $student->id, (int) $result->school_class_id, $result->section_id, $result->setup->academic_session_id)) {
            throw new AuthorizationException(__('This student is not in a class you teach.'));
        }

        return app(ReportCardController::class)->show($result, $results);
    }

    /**
     * One stored result, as every result endpoint sends it.
     *
     * @return array<string, mixed>
     */
    private function present(Result $result, Student $student, string $cardUrl): array
    {
        $setup = $result->setup;
        // A child's place in the class is never sent to a parent (the parent
        // app's design, 2026-10-12): staff may see it, a family does not.
        $ranks = ! app(TeachingScope::class)->isParent(auth()->user());

        $data = [
            'id' => $result->id,
            'result' => $setup->name,
            'result_setup_id' => $setup->id,
            'title' => $setup->title(),
            'session' => $setup->academicSession?->name,
            'published_at' => $setup->published_at?->toIso8601String(),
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
            'report_card_url' => $cardUrl,
        ];

        if (! $ranks) {
            unset($data['rank'], $data['section_rank']);
        }

        return $data;
    }
}
