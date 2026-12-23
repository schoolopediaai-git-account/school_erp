<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Notifications\AssignedKinds;
use App\Support\Push\Audience;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * This person's notifications on the app - the same rows the bell and the
 * Notifications page read on the website, so something read on one is read
 * on the other.
 *
 * Work given to this person (an enquiry, a complaint, a parent to meet -
 * AssignedKinds) is left out of the list and of `unread`: the app shows it on
 * its Assigned screen (GET /assigned) instead.
 *
 * A login that can switch between Staff and Parent (ViewAs) sees only the
 * rows of the view it is in (`for` on each row, Support\Push\Audience):
 * Parent lists `for: parent`, Staff lists the rest. Every other login sees
 * all of its rows.
 *
 * No ability guards it: like one's own profile, a person's inbox is theirs
 * by being signed in. Every lookup goes through `$request->user()->notifications()`,
 * so an id in the address is never a key into anybody else's.
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $page = Audience::onView(AssignedKinds::except($user->notifications()), $user)
            ->latest()
            ->paginate(max(1, min((int) $request->query('per_page', 20), 50)));

        return response()->json([
            'data' => collect($page->items())->map(fn (DatabaseNotification $n) => [
                'id' => $n->id,
                'kind' => $n->data['kind'] ?? null,
                'icon' => $n->data['icon'] ?? null,
                'title' => $n->data['title'] ?? null,
                'body' => $n->data['body'] ?? null,
                'data' => $n->data,
                'read_at' => $n->read_at?->toIso8601String(),
                'created_at' => $n->created_at?->toIso8601String(),
            ])->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'unread' => Audience::onView(AssignedKinds::except($user->unreadNotifications()), $user)->count(),
            ],
        ]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $request->user()->notifications()->whereKey($id)->firstOrFail()->markAsRead();

        return response()->json(['message' => __('Marked as read.')]);
    }

    public function readAll(Request $request): JsonResponse
    {
        // What the list shows: work on the Assigned screen stays unread
        // until that screen is opened.
        // A login that can switch (Staff / Parent) marks only this view's rows.
        $count = Audience::onView(AssignedKinds::except($request->user()->unreadNotifications()), $request->user())->update(['read_at' => now()]);

        return response()->json([
            'message' => trans_choice('{0}Everything was already read.|{1}Marked 1 notification read.|[2,*]Marked :count notifications read.', $count, ['count' => $count]),
        ]);
    }
}
