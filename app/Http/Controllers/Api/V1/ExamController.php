<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Http\Resources\ExamPaperResource;
use App\Http\Resources\ExamResource;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Services\ExamService;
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
    /** This session's exams whose date sheet is out, soonest first. */
    public function index(ExamService $exams): AnonymousResourceCollection
    {
        return ExamResource::collection(
            $exams->exams()->filter(fn (Exam $exam) => $exam->isPublished())->values(),
        );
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
