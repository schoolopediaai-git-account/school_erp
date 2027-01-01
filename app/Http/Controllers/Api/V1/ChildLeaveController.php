<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AskChildLeaveRequest;
use App\Http\Requests\Api\DecideChildLeaveRequest;
use App\Http\Resources\ChildLeaveResource;
use App\Models\ChildLeaveRequest;
use App\Services\ChildLeaveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Leave for a child: a parent sends a leave note for their own child, and
 * the class teacher approves or refuses it.
 *
 * One list, two audiences, one rule written once in ChildLeaveService: a
 * parent's token sees their own children's notes; a teacher's sees the notes
 * of the sections they are class teacher of (every section with "See every
 * class"). An id in the address that is somebody else's is refused, never
 * quietly read.
 */
class ChildLeaveController extends Controller
{
    public function __construct(private readonly ChildLeaveService $leave) {}

    /**
     * The rules a client writes and decides a note within - the file, the
     * length of the words, the dates a note may cover, the statuses - so the
     * app keeps no limit of its own - and whether this person may attach a
     * file at all (`can_attach`).
     */
    public function form(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->leave->formRules($request->user())]);
    }

    /**
     * ?status=PENDING|APPROVED|REJECTED|CANCELLED|ALL, ?student_id, ?class_id,
     * ?section_id, ?q. A parent sees every status by default; staff see the
     * waiting notes.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $default = $this->leave->isParent($user) ? 'ALL' : ChildLeaveRequest::PENDING;

        $notes = $this->leave->query($user, [
            'status' => strtoupper((string) $request->query('status', $default)),
            'student_id' => $request->query('student_id'),
            'school_class_id' => $request->query('class_id'),
            'section_id' => $request->query('section_id'),
            'search' => $request->query('q'),
        ])->paginate(max(1, min((int) $request->query('per_page', 20), 50)));

        return ChildLeaveResource::collection($notes)->additional([
            // The tabs, in order with their words; `counts` is keyed by the same codes.
            'statuses' => $this->leave->statusOptions(),
            'counts' => $this->leave->counts($user, [
                'student_id' => $request->query('student_id'),
                'school_class_id' => $request->query('class_id'),
                'section_id' => $request->query('section_id'),
                'search' => $request->query('q'),
            ]),
        ]);
    }

    /**
     * One note, for its details page: a parent's own child's, or one a
     * teacher may see on the list. Anybody else's is a 404, never a 403, so
     * an id in the address tells nobody that a note exists.
     */
    public function show(Request $request, int $childLeave): JsonResponse
    {
        $note = $this->leave->find($request->user(), $childLeave);

        abort_if($note === null, 404, __('No such leave request.'));

        return response()->json(['data' => new ChildLeaveResource($note)]);
    }

    public function store(AskChildLeaveRequest $request): JsonResponse
    {
        $note = $this->leave->ask(
            $request->user(),
            $request->only(['student_id', 'from_date', 'to_date', 'reason']),
            $request->file('attachment'),
        );

        return response()->json([
            'message' => __('Leave request sent. The class teacher will decide it.'),
            'data' => new ChildLeaveResource($note),
        ], 201);
    }

    public function cancel(Request $request, ChildLeaveRequest $childLeave): JsonResponse
    {
        return response()->json([
            'message' => __('Leave request taken back.'),
            'data' => new ChildLeaveResource($this->leave->cancel($request->user(), $childLeave)),
        ]);
    }

    public function approve(DecideChildLeaveRequest $request, ChildLeaveRequest $childLeave): JsonResponse
    {
        $result = $this->leave->approve($request->user(), $childLeave, $request->input('note'));

        return response()->json([
            'message' => __('Leave approved. The parent is told.'),
            'data' => new ChildLeaveResource($result['note']),
            'meta' => ['attendance_days_marked' => $result['marked']],
        ]);
    }

    public function reject(DecideChildLeaveRequest $request, ChildLeaveRequest $childLeave): JsonResponse
    {
        return response()->json([
            'message' => __('Leave not approved. The parent is told why.'),
            'data' => new ChildLeaveResource($this->leave->reject($request->user(), $childLeave, $request->input('reason'))),
        ]);
    }
}
