<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ChildAdmitCardRequest;
use App\Http\Resources\ChildAdmitCardResource;
use App\Models\AdmitCardRelease;
use App\Models\Exam;
use App\Models\Student;
use App\Models\User;
use App\Services\AdmitCardService;
use App\Support\Access\ParentScope;
use App\Support\Context\SchoolContext;
use Illuminate\Http\JsonResponse;

/**
 * A parent's admit cards on the app (owner, 2026-11-12): only the exams the
 * office has shown to the child's class on Admit cards, only for the
 * parent's own children. Somebody else's child, or a card not shown, is a
 * 404 - the app cannot tell an exam that exists from one that does not.
 *
 * The route's `ability:admit-cards.child` is the tick on Settings ->
 * Permissions. Thin (ADR-002): AdmitCardService decides what is shown and
 * builds the card the school prints.
 */
class AdmitCardController extends Controller
{
    /** GET /admit-cards?student_id= - every card shown for the child, the latest shown first. */
    public function index(ChildAdmitCardRequest $request, AdmitCardService $cards): JsonResponse
    {
        [$parent, $student] = $this->child($request);

        $shown = $cards->releasedFor($student)
            ->map(fn (AdmitCardRelease $release) => $release->exam ? $this->present($cards, $release->exam, $student, $parent) : null)
            ->filter()
            ->values();

        return response()->json([
            'data' => $shown->map(fn (array $card) => (new ChildAdmitCardResource($card))->resolve($request))->all(),
        ]);
    }

    /** GET /admit-cards/{exam}?student_id= - one card, or 404 while it is not shown. */
    public function show(ChildAdmitCardRequest $request, int $exam, AdmitCardService $cards): JsonResponse
    {
        [$parent, $student] = $this->child($request);

        // Only an exam of the session picked for this login, as the list.
        $found = Exam::query()->where('academic_session_id', app(SchoolContext::class)->sessionId())->find($exam);
        $card = $found ? $this->present($cards, $found, $student, $parent) : null;

        abort_if($card === null, 404, __('This admit card is not ready yet.'));

        return response()->json(['data' => (new ChildAdmitCardResource($card))->resolve($request)]);
    }

    /** @return array{0: User, 1: Student} */
    private function child(ChildAdmitCardRequest $request): array
    {
        /** @var User $parent */
        $parent = $request->user();
        $student = Student::query()->find($request->integer('student_id'));

        abort_if($student === null || ! app(ParentScope::class)->allowsStudent($parent, $student), 404, __('This is not one of your children.'));

        return [$parent, $student];
    }

    /** @return array<string, mixed>|null */
    private function present(AdmitCardService $cards, Exam $exam, Student $student, User $parent): ?array
    {
        $card = $cards->childCard($exam, $student, $parent);

        return $card === null ? null : $card + [
            'student' => $student,
            'pdf_url' => $cards->pdfUrl($exam, $student, $parent),
        ];
    }
}
