<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ConfirmAppointmentRequest;
use App\Http\Requests\Api\DeclineAppointmentRequest;
use App\Http\Requests\Api\FinishAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Services\AppointmentService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * The desk's appointments on the staff app (appointments-plan.md §5, §6.2):
 * the list, one appointment, and confirm / decline / done - the same
 * AppointmentService the Appointments page calls, so whichever of phone and
 * desktop acts first wins and the other is told "Already confirmed by …".
 */
class FrontDeskAppointmentController extends Controller
{
    public function __construct(private readonly AppointmentService $appointments) {}

    /**
     * ?status=waiting|confirmed|declined|cancelled|done|no_show|all (waiting
     * by default), ?from, ?to (Y-m-d, on the day it is for), ?meet_with_id
     * or ?meet_with (code), ?q. Paged, with `counts` and `statuses`.
     */
    public function index(Request $request, LookupCatalogue $lookups): AnonymousResourceCollection
    {
        $user = $request->user();
        $status = strtolower((string) $request->query('status', Appointment::WAITING));
        $meetWith = $request->query('meet_with_id') ?? $lookups->find('appointment_with', (string) $request->query('meet_with', ''));

        $rows = $this->appointments->staffQuery($user, [
            'status' => $status === 'all' ? null : $status,
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'meet_with_id' => $meetWith,
            'search' => $request->query('q'),
        ])->paginate(max(1, min((int) $request->query('per_page', 20), 50)));

        return AppointmentResource::collection($rows)->additional([
            'counts' => $this->appointments->counts($user),
            'decline_reasons' => $this->appointments->declineReasons(),
            'statuses' => [
                ...array_map(fn (string $s) => ['code' => $s, 'label' => Appointment::statusLabel($s)], Appointment::STATUSES),
                ['code' => 'all', 'label' => __('All')],
            ],
        ]);
    }

    public function show(Request $request, int $appointment): JsonResponse
    {
        return response()->json([
            'data' => new AppointmentResource($this->found($request, $appointment)),
            'decline_reasons' => $this->appointments->declineReasons(),
        ]);
    }

    public function confirm(ConfirmAppointmentRequest $request, int $appointment): JsonResponse
    {
        $found = $this->found($request, $appointment);
        $moving = $found->status === Appointment::CONFIRMED;

        $saved = $this->appointments->confirm($request->user(), $found, $request->only([
            'confirmed_on', 'confirmed_time', 'meet_staff_id', 'note_to_parent', 'seen_status',
        ]));

        return response()->json([
            'message' => $moving ? __('Time changed. The parent is told on the app.') : __('Appointment confirmed. The parent is told on the app.'),
            'data' => new AppointmentResource($saved),
        ]);
    }

    public function decline(DeclineAppointmentRequest $request, LookupCatalogue $lookups, int $appointment): JsonResponse
    {
        $found = $this->found($request, $appointment);
        $reasonId = $request->input('decline_reason_id') ?? $lookups->find('appointment_decline_reason', $request->string('decline_reason')->toString());

        if ($reasonId === null) {
            throw ValidationException::withMessages(['decline_reason_id' => __('Choose why it is declined.')]);
        }

        $saved = $this->appointments->decline($request->user(), $found, (int) $reasonId, $request->input('decline_note'), $request->input('seen_status'));

        return response()->json([
            'message' => __('Appointment declined. The parent is told on the app.'),
            'data' => new AppointmentResource($saved),
        ]);
    }

    public function done(FinishAppointmentRequest $request, int $appointment): JsonResponse
    {
        $noShow = $request->boolean('no_show');

        $saved = $this->appointments->markDone(
            $request->user(),
            $this->found($request, $appointment),
            $noShow,
            $request->boolean('add_to_visitor_book'),
            $request->input('seen_status'),
        );

        return response()->json([
            'message' => match (true) {
                $noShow => __('Marked as did not come.'),
                $saved->visitor_id !== null => __('Marked as met, and written in the visitor book.'),
                default => __('Marked as met.'),
            },
            'data' => new AppointmentResource($saved),
        ]);
    }

    /** Take one off the list (soft delete; history kept, parent not told). */
    public function destroy(Request $request, int $appointment): JsonResponse
    {
        $this->appointments->remove($request->user(), $this->found($request, $appointment));

        return response()->json(['message' => __('Appointment removed.')]);
    }

    /** One the desk may see, or 404 - the same as one that never existed. */
    private function found(Request $request, int $id): Appointment
    {
        return $this->appointments->findForStaff($request->user(), $id) ?? abort(404);
    }
}
