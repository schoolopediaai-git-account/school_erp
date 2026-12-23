<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AssignedAppointmentDoneRequest;
use App\Http\Requests\Api\AssignedComplaintUpdateRequest;
use App\Http\Requests\Api\AssignedFollowUpRequest;
use App\Models\AdmissionEnquiry;
use App\Models\Appointment;
use App\Models\FrontDesk\Complaint;
use App\Models\User;
use App\Services\AppointmentService;
use App\Services\AssignedWorkService;
use App\Services\ComplaintService;
use App\Services\EnquiryService;
use App\Support\Access\TeachingScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The app's Assigned screen: the enquiries, parent meetings and complaints
 * given to this member of staff (AssignedWorkService keeps the rules).
 *
 * No ability: like one's own inbox, it is theirs by being signed in. A
 * parent's login is refused; a login without a staff record gets empty
 * lists.
 *
 * Reading the lists marks nothing: the app's Home tile reads them every
 * minute for its number. The screen, once open, says so on POST
 * /assigned/seen, and only then are the notifications about this work read.
 *
 * One item and its action (2026-12-14): only an item given to this login's
 * staff record is found - anything else is 404, the same as one that never
 * existed. No module permission is needed: being given the work is the
 * permission. The rules of each action stay in its module's service.
 */
class AssignedController extends Controller
{
    public function __construct(private readonly AssignedWorkService $assigned) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_if(app(TeachingScope::class)->isParent($user), 403, __('This is for school staff.'));

        $lists = $this->assigned->lists($user);
        $counts = AssignedWorkService::counts($lists);

        return response()->json([
            'data' => $lists,
            'meta' => [
                'counts' => $counts,
                'total' => array_sum($counts),
            ],
        ]);
    }

    /** The Assigned screen was opened: the notifications about this work are read. */
    public function seen(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_if(app(TeachingScope::class)->isParent($user), 403, __('This is for school staff.'));

        $this->assigned->markSeen($user);

        return response()->json(['message' => __('Marked as read.')]);
    }

    // ------------------------------------------------------------ enquiries

    public function enquiry(Request $request, int $id): JsonResponse
    {
        return response()->json($this->assigned->enquiryDetail($this->enquiryOf($request, $id)));
    }

    public function followUp(AssignedFollowUpRequest $request, EnquiryService $enquiries, int $id): JsonResponse
    {
        $enquiry = $this->enquiryOf($request, $id);

        $enquiries->followUp($enquiry, $request->followUp(), (int) $this->user($request)->id);

        return response()->json($this->assigned->enquiryDetail($this->enquiryOf($request, $id)));
    }

    // --------------------------------------------------------- appointments

    public function appointment(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->assigned->appointmentDetail($this->appointmentOf($request, $id))]);
    }

    public function appointmentDone(AssignedAppointmentDoneRequest $request, AppointmentService $appointments, int $id): JsonResponse
    {
        $appointment = $this->appointmentOf($request, $id);

        $appointments->markDoneByMeetingStaff($this->user($request), $appointment, $request->input('note'));

        return response()->json(['data' => $this->assigned->appointmentDetail($this->appointmentOf($request, $id))]);
    }

    // ----------------------------------------------------------- complaints

    public function complaint(Request $request, int $id): JsonResponse
    {
        return response()->json($this->assigned->complaintDetail($this->user($request), $this->complaintOf($request, $id)));
    }

    public function complaintUpdate(AssignedComplaintUpdateRequest $request, ComplaintService $complaints, int $id): JsonResponse
    {
        $complaints->update($this->user($request), $this->complaintOf($request, $id), $request->changes());

        return response()->json($this->assigned->complaintDetail($this->user($request), $this->complaintOf($request, $id)));
    }

    // -------------------------------------------------------------- helpers

    /** The login, refused when it is a parent's (or a parent view). */
    private function user(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User || app(TeachingScope::class)->isParent($user), 403, __('This is for school staff.'));

        return $user;
    }

    private function enquiryOf(Request $request, int $id): AdmissionEnquiry
    {
        return $this->assigned->enquiry($this->user($request), $id) ?? abort(404);
    }

    private function appointmentOf(Request $request, int $id): Appointment
    {
        return $this->assigned->appointment($this->user($request), $id) ?? abort(404);
    }

    private function complaintOf(Request $request, int $id): Complaint
    {
        return $this->assigned->complaint($this->user($request), $id) ?? abort(404);
    }
}
