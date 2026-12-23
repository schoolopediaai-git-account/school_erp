<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DecideFeeReliefRequest;
use App\Http\Resources\FeeReliefRequestResource;
use App\Models\FeeReliefRequest;
use App\Services\FeeReliefApprovalService;
use App\Support\Context\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Waive off approvals on the app (director-app-contract.md 3): the requests
 * above the counter limit, and Approve / Refuse.
 *
 * Every decision is FeeReliefApprovalService's - the one Student fees ->
 * Waive off approvals calls - so the relief is posted, the asker is told on
 * the bell and the waiting figure drops exactly as on the web. Session by
 * the token's session switch, like every list.
 */
class FeeReliefController extends Controller
{
    private const PER_PAGE = 20;

    public function index(Request $request, SchoolContext $context): AnonymousResourceCollection
    {
        $validated = $request->validate([
            // `decided` (the app's Decided tab): approved and refused together.
            'status' => ['nullable', Rule::in(['pending', 'approved', 'refused', 'decided', 'all'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $status = $validated['status'] ?? FeeReliefRequest::PENDING;

        $scope = FeeReliefRequest::query()->where('academic_session_id', $context->sessionId());

        $query = (clone $scope)
            ->with(['student.currentEnrollment.schoolClass', 'student.currentEnrollment.section', 'requester.role', 'decider']);

        $rows = match ($status) {
            'all' => $query->latest('id'),
            // Newest decision first.
            'decided' => $query->whereIn('status', [FeeReliefRequest::APPROVED, FeeReliefRequest::REFUSED])
                ->orderByDesc('decided_at')->orderByDesc('id'),
            default => $query->where('status', $status)->latest('id'),
        };
        $rows = $rows->paginate(self::PER_PAGE);

        return FeeReliefRequestResource::collection($rows)->additional([
            'meta' => ['pending' => (clone $scope)->pending()->count()],
        ]);
    }

    public function approve(DecideFeeReliefRequest $request, FeeReliefRequest $feeReliefRequest, FeeReliefApprovalService $service): JsonResponse
    {
        $note = $request->validated('note');

        return $this->decided($service->approve($feeReliefRequest, $request->user(), is_string($note) ? $note : null), __('Approved.'));
    }

    public function refuse(DecideFeeReliefRequest $request, FeeReliefRequest $feeReliefRequest, FeeReliefApprovalService $service): JsonResponse
    {
        return $this->decided($service->refuse($feeReliefRequest, $request->user(), (string) $request->validated('note')), __('Refused.'));
    }

    private function decided(FeeReliefRequest $relief, string $message): JsonResponse
    {
        $relief->load(['student.currentEnrollment.schoolClass', 'student.currentEnrollment.section', 'requester.role', 'decider']);

        return response()->json([
            'data' => new FeeReliefRequestResource($relief),
            'message' => $message,
        ]);
    }
}
