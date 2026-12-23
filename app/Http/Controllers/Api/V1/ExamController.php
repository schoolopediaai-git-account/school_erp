<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Api\V1\Concerns\ReadsOneStudent;
use App\Http\Controllers\Controller;
use App\Http\Resources\ExamPaperResource;
use App\Http\Resources\ExamResource;
use App\Models\Exam;
use App\Models\ExamSubject;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\ExamService;
use App\Services\StudentSubjectService;
use App\Support\Access\Abilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The exam date sheet, read (M11-09).
 *
 * Only what has been put out. A draft is the office's unfinished work, and a
 * phone showing it would send a class to an exam that is about to move.
 * Setting exams up is read-only here on purpose - it is a desk job, like the
 * notice board and permissions.
 *
 * Which papers count is ExamService's answer - the same subjects-ticked-for-
 * exams rule the Exam subjects screen lists by.
 */
class ExamController extends Controller
{
    use ReadsOneStudent;

    /** This session's exams whose date sheet is out, soonest first. */
    public function index(ExamService $exams): AnonymousResourceCollection
    {
        return ExamResource::collection(
            // An exam is there once it has its subjects - nothing is put out first.
            // A test typed in another exam's part is not listed on its own.
            $exams->listedExams()->filter(fn (Exam $exam) => $exams->papers($exam)->exists())->values(),
        );
    }

    /**
     * GET /students/{student}/exams - every exam the child's class sits this
     * session, each with its date sheet: what /exams and
     * /exams/{exam}/date-sheet give, for a parent who may not name a class.
     *
     * Since 2026-09-23 exams are not dated and nothing is put out first, so a
     * "date sheet" is the class's subjects for the exam, in marksheet order,
     * with their marks and pass marks; an exam is listed once it has them.
     * Only the subjects this child takes: an optional subject they did not
     * choose is not theirs to sit (StudentSubjectService).
     */
    public function student(Request $request, Student $student, ExamService $exams, StudentSubjectService $subjects): JsonResponse
    {
        $this->authorizeStudentRead($request, $student, __('Exams'), ['exams.view'], Abilities::CHILD_EXAMS);

        $class = $this->currentEnrollment($student)->schoolClass;
        $takes = array_map('intval', $subjects->subjectsFor($student)->modelKeys());

        $sheets = $exams->exams()
            ->filter(fn (Exam $exam) => $exam->classes->contains('id', $class->id) && ! $exams->isTypedElsewhere($exam, $class->id))
            ->map(fn (Exam $exam) => [
                'exam' => $exam,
                'papers' => $exams->dateSheet($exam, $class)
                    ->filter(fn (ExamSubject $paper) => in_array((int) $paper->subject_id, $takes, true))
                    ->values(),
            ])
            ->filter(fn (array $sheet) => $sheet['papers']->isNotEmpty())
            ->values();

        return response()->json([
            'data' => $sheets->map(fn (array $sheet) => [
                'exam' => (new ExamResource($sheet['exam']))->resolve($request),
                'class' => $class->code,
                'papers' => ExamPaperResource::collection($sheet['papers'])->resolve($request),
            ])->all(),
        ]);
    }

    /** One exam's date sheet for one class: `?class=VIII`. */
    public function dateSheet(Request $request, Exam $exam, ExamService $exams): JsonResponse
    {
        if (! $request->filled('class')) {
            throw DomainRefusal::forField('class', __('Say which class — ?class=VIII.'));
        }

        $class = SchoolClass::query()->where('code', $request->query('class'))->firstOrFail();

        return response()->json([
            'data' => [
                'exam' => new ExamResource($exam->load('classes')),
                'class' => $class->code,
                'papers' => ExamPaperResource::collection($exams->dateSheet($exam, $class)),
            ],
        ]);
    }
}
