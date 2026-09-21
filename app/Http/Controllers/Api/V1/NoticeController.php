<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Http\Resources\NoticeResource;
use App\Models\Notice;
use App\Services\NoticeService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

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

        return new NoticeResource($notice->load('publishedBy'));
    }
}
