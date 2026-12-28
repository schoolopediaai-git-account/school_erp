<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ApplyLeaveRequest;
use App\Http\Resources\LeaveRequestResource;
use App\Http\Resources\LeaveTypeResource;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Staff;
use App\Services\LeaveService;
use App\Support\Access\Abilities;
use App\Support\Staff\StaffPhotoUrl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * Leave: apply and status (M17-06).
 *
 * Two kinds of caller share these routes, and the difference is one rule
 * written once in `mine()`: somebody with `leave.manage` acts for the whole
 * school, and everybody else acts for themselves only. A teacher cannot read
 * a colleague's balance or apply in their name by putting another id in the
 * body - the id is checked, not trusted.
 *
 * Everything else - working days, clashes, balances, marking the register on
 * approval - is LeaveService, the same one the screen calls.
 */
class LeaveController extends Controller
{
    /** What GET /leave/approvals takes as `status`. */
    private const APPROVAL_STATUSES = [LeaveRequest::PENDING, LeaveRequest::APPROVED, LeaveRequest::REJECTED, 'ALL'];

    public function types(Request $request, LeaveService $leave): AnonymousResourceCollection
    {
        return LeaveTypeResource::collection(LeaveType::query()->active()->ordered()->get())->additional([
            // The form's half-day choices; `code: null` is the whole day.
            'half_days' => $leave->halfDayOptions(),
            // Whether this person may send a file, and the limit per kind.
            'attachment' => $leave->attachmentRules($request->user()),
            // Whether POST /leave/types is there; an older server says nothing.
            'can_add_type' => true,
        ]);
    }

    /**
     * A kind that is not on the list, added by the person applying (owner,
     * 2026-12-24). The name only: it is unpaid with no yearly limit until
     * the office says otherwise on the Leave page, so nobody can give
     * themselves paid leave from a phone.
     */
    public function addType(Request $request, LeaveService $leave): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $type = $leave->quickType($data['name']);

        return response()->json([
            'message' => $type->wasRecentlyCreated ? __('Added.') : __('It is already on the list.'),
            'data' => new LeaveTypeResource($type),
        ], $type->wasRecentlyCreated ? 201 : 200);
    }

    /** What this person has left, kind by kind. */
    public function balances(Request $request, LeaveService $leave): JsonResponse
    {
        $staff = $this->subject($request, $request->query('staff_id'));

        return response()->json([
            'data' => [
                'staff' => ['id' => $staff->id, 'name' => $staff->fullName(), 'photo_url' => StaffPhotoUrl::for($staff, $request->user())],
                'balances' => $leave->balances($staff)->map(fn (array $row) => [
                    'type' => new LeaveTypeResource($row['type']),
                    'allotted' => $row['allotted'],
                    'carried_in' => $row['carried_in'],
                    'total' => $row['total'],
                    'used' => $row['used'],
                    // Null where there is no limit - not zero, which would
                    // read as "none left".
                    'left' => $row['left'],
                    'pending' => $row['pending'],
                ])->values(),
            ],
        ]);
    }

    public function index(Request $request, LeaveService $leave): AnonymousResourceCollection
    {
        $status = $request->query('status', 'ALL');

        // Without leave.manage you see your own applications, whatever you ask for.
        $staffId = Abilities::allows($request->user(), 'leave.manage')
            ? $request->query('staff_id')
            : $this->subject($request, null)->id;

        return LeaveRequestResource::collection($leave->requests($status, $staffId ? (int) $staffId : null));
    }

    /**
     * The approver's list: everybody's applications this session, read the
     * same way the Leave page's queue reads them (LeaveService::requests).
     * PENDING by default; APPROVED, REJECTED or ALL on asking. Same item
     * shape as index(), so the app draws both lists with one card.
     */
    public function approvals(Request $request, LeaveService $leave): AnonymousResourceCollection
    {
        $status = strtoupper((string) $request->query('status', LeaveRequest::PENDING));

        if (! in_array($status, self::APPROVAL_STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => __('Status must be one of: :list.', ['list' => implode(', ', self::APPROVAL_STATUSES)]),
            ]);
        }

        return LeaveRequestResource::collection($leave->requests($status));
    }

    public function apply(ApplyLeaveRequest $request, LeaveService $leave): JsonResponse
    {
        $staff = $this->subject($request, $request->input('staff_id'));

        $leaveRequest = $leave->apply([
            'staff_id' => $staff->id,
            'leave_type_id' => (int) $request->input('leave_type_id'),
            'from_date' => $request->input('from_date'),
            'to_date' => $request->input('to_date') ?: $request->input('from_date'),
            'half_day' => $request->input('half_day'),
            'reason' => $request->input('reason'),
        ], $request->user()->id, $request->file('attachment'));

        return response()->json([
            'message' => __('Applied. It is waiting for a decision.'),
            'data' => new LeaveRequestResource($leaveRequest->load(['staff.photo', 'leaveType'])),
        ], 201);
    }

    public function approve(Request $request, LeaveRequest $leaveRequest, LeaveService $leave): JsonResponse
    {
        return $this->decided(
            $leave->approve($leaveRequest, $request->user()->id, $request->input('note')),
            __('Approved.'),
        );
    }

    public function reject(Request $request, LeaveRequest $leaveRequest, LeaveService $leave): JsonResponse
    {
        return $this->decided(
            $leave->reject($leaveRequest, $request->user()->id, $request->input('note')),
            __('Refused.'),
        );
    }

    /** Anybody may take back their own; the office may take back anybody's. */
    public function cancel(Request $request, LeaveRequest $leaveRequest, LeaveService $leave): JsonResponse
    {
        if (! Abilities::allows($request->user(), 'leave.manage')) {
            // An account with no staff record gets its own sentence first.
            $this->subject($request, null);

            if (! $leave->actsFor($request->user(), $leaveRequest)) {
                throw new AuthorizationException(__('That is somebody else’s application.'));
            }
        }

        return $this->decided($leave->cancel($leaveRequest, $request->user()->id), __('Taken back.'));
    }

    private function decided(LeaveRequest $request, string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'data' => new LeaveRequestResource($request->load(['staff.photo', 'leaveType', 'decidedBy'])),
        ]);
    }

    /**
     * Whose leave this call is about.
     *
     * The office may name anybody. Everybody else is themselves, and an id in
     * the body that is not theirs is refused rather than quietly ignored -
     * silently swapping it would let a client believe it had applied for a
     * colleague.
     */
    private function subject(Request $request, mixed $staffId): Staff
    {
        $own = $request->user()->staff;

        if (Abilities::allows($request->user(), 'leave.manage')) {
            return $staffId ? Staff::findOrFail((int) $staffId) : ($own ?? Staff::findOrFail(0));
        }

        if (! $own) {
            throw new AuthorizationException(__('This account is not linked to a staff record, so it has no leave of its own.'));
        }

        if ($staffId && (int) $staffId !== $own->id) {
            throw new AuthorizationException(__('You may only do that for yourself.'));
        }

        return $own;
    }
}
