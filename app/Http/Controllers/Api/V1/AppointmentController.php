<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AskAppointmentRequest;
use App\Http\Requests\Api\CancelAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Services\AppointmentService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * A parent's appointments with the school, from the app
 * (appointments-plan.md §4, §10): the form's choices, their own list, asking
 * and cancelling. Every rule is AppointmentService's; somebody else's child
 * is 403, never quietly read.
 */
class AppointmentController extends Controller
{
    public function __construct(private readonly AppointmentService $appointments) {}

    /** The children, whom to meet, the slots and the days - the form is built from this. */
    public function options(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->appointments->options($request->user())]);
    }

    /** Their own children's appointments, the latest day first. */
    public function index(Request $request): AnonymousResourceCollection
    {
        return AppointmentResource::collection(
            $this->appointments->forParent($request->user())->paginate(max(1, min((int) $request->query('per_page', 20), 50))),
        );
    }

    public function store(AskAppointmentRequest $request, LookupCatalogue $lookups): JsonResponse
    {
        $appointment = $this->appointments->request($request->user(), [
            'student_id' => $request->integer('student_id'),
            'meet_with_id' => $request->input('meet_with_id') ?? $lookups->find('appointment_with', $request->string('meet_with')->toString()),
            'slot_id' => $request->input('slot_id') ?? $lookups->find('appointment_slot', $request->string('slot')->toString()),
            'asked_on' => $request->input('asked_on'),
            'reason' => $request->input('reason'),
        ]);

        return response()->json([
            'message' => __('Request sent. The school will confirm the time.'),
            'data' => new AppointmentResource($appointment),
        ], 201);
    }

    public function cancel(CancelAppointmentRequest $request, Appointment $appointment): JsonResponse
    {
        return response()->json([
            'message' => __('Appointment cancelled. The school is told.'),
            'data' => new AppointmentResource($this->appointments->cancelByParent($request->user(), $appointment, $request->input('note'))),
        ]);
    }
}
