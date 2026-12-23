<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Http\Resources\NoticeResource;
use App\Models\Notice;
use App\Services\NoticeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

/**
 * The notice board, read (M23-09).
 *
 * Read-only on purpose. Writing a notice is a considered act - audience,
 * dates, wording - done at a desk on the board screen, and a phone that could
 * publish to the whole staff is a phone that will.
 *
 * Who may see what is **NoticeService's** answer, not a filter written here:
 * the dashboard, the board and this endpoint all ask the same method, so a
 * heads-only notice cannot leak through whichever surface was written last.
 */
class NoticeController extends Controller
{
    /** What is on the board for me today. */
    public function index(Request $request, NoticeService $notices): AnonymousResourceCollection
    {
        return NoticeResource::collection(
            $notices->forUser($request->user(), limit: min((int) $request->query('limit', 20), 50)),
        );
    }

    /** Events still to come, soonest first - the app's diary. */
    public function upcoming(Request $request, NoticeService $notices): AnonymousResourceCollection
    {
        return NoticeResource::collection(
            $notices->upcomingFor($request->user(), limit: min((int) $request->query('limit', 10), 50)),
        );
    }

    public function show(Request $request, Notice $notice, NoticeService $notices): JsonResource
    {
        // A draft, an expired notice, or one for somebody else is not this
        // person's to read - and says so as a refusal, not a 404, because the
        // notice does exist and they simply are not its audience.
        if (! $notice->isPublished() || ! $notices->sees($request->user(), $notice)) {
            throw new DomainRefusal(__('That notice is not on the board for you.'));
        }

        return new NoticeResource($notice->load(['publishedBy.staff.photo', ...Notice::RECIPIENT_RELATIONS]));
    }

    /**
     * Write a notice and put it up at once - everybody it is for gets the
     * bell and, with the app on a phone, a push. CUSTOM takes staff_ids,
     * role_ids and student_ids; the service checks each one.
     */
    public function store(Request $request, NoticeService $notices): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:5000'],
            'audience' => ['nullable', Rule::in(Notice::AUDIENCES)],
            'staff_ids' => ['nullable', 'array'],
            'staff_ids.*' => ['integer'],
            'role_ids' => ['nullable', 'array'],
            'role_ids.*' => ['integer'],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['integer'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'is_pinned' => ['nullable', 'boolean'],
        ]);

        $userId = $request->user()->id;

        $notice = $notices->save([
            'title' => $data['title'],
            'body' => $data['body'] ?? null,
            'kind' => Notice::NOTICE,
            'audience' => $data['audience'] ?? 'ALL',
            'recipients' => [
                'staff' => $data['staff_ids'] ?? [],
                'roles' => $data['role_ids'] ?? [],
                'students' => $data['student_ids'] ?? [],
            ],
            'expires_on' => $data['expires_on'] ?? null,
            'is_pinned' => $data['is_pinned'] ?? false,
        ], null, $userId);

        $notice = $notices->publish($notice, $userId);

        return (new NoticeResource($notice->load(['publishedBy.staff.photo', ...Notice::RECIPIENT_RELATIONS])))
            ->response()
            ->setStatusCode(201);
    }

    /** Members of staff by name, code or mobile - the ids staff_ids takes. */
    public function staff(Request $request, NoticeService $notices): JsonResponse
    {
        $request->validate(['q' => ['required', 'string', 'max:60']]);

        return response()->json(['data' => $notices->searchStaff($request->string('q')->toString())]);
    }
}
