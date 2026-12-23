<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SwitchSessionRequest;
use App\Models\AcademicSession;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The app's session switch - the same switch as the web top bar
 * (Livewire\SessionSwitcher), for staff and parents alike.
 *
 * Switching writes users.academic_session_id and nothing else
 * (SchoolContext::switchTo), so it moves this user's view and no one
 * else's - on the web too, since it is the same column. Everything
 * session-bound in the app (fees, receipts, attendance, exams, results)
 * then reads the selected session.
 */
class SessionController extends Controller
{
    /** GET /sessions - the school's sessions, newest first. */
    public function index(Request $request, SchoolContext $context): JsonResponse
    {
        return $this->list($request->user(), $context);
    }

    /** POST /sessions/switch - pick a session, or null to follow the school default. */
    public function switch(SwitchSessionRequest $request, SchoolContext $context): JsonResponse
    {
        $user = $request->user();

        $context->switchTo($user, $request->chosenSession());

        return $this->list($user->refresh(), $context);
    }

    /**
     * The session this user works in, as `{id, name}` - for the profile on
     * /auth/me and at sign-in. Read from the user's own row rather than the
     * signed-in guard, so it is right at sign-in too.
     *
     * @return array{id: int, name: string}|null
     */
    public static function selected(User $user): ?array
    {
        $session = self::selectedSession($user, app(SchoolContext::class));

        return $session ? ['id' => (int) $session->id, 'name' => (string) $session->name] : null;
    }

    private function list(User $user, SchoolContext $context): JsonResponse
    {
        $default = $context->defaultSession();
        $selected = self::selectedSession($user, $context);

        $sessions = AcademicSession::query()
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get()
            ->map(fn (AcademicSession $s) => [
                'id' => (int) $s->id,
                'name' => (string) $s->name,
                // Date-only columns: no time zone to move them across.
                'starts_on' => $s->starts_on?->toDateString(),
                'ends_on' => $s->ends_on?->toDateString(),
                'is_current' => $default !== null && (int) $default->id === (int) $s->id,
                'is_selected' => $selected !== null && (int) $selected->id === (int) $s->id,
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => $sessions,
            'following_default' => $user->academic_session_id === null,
        ]);
    }

    /** SchoolContext's own two levels: the user's choice, else the school default. */
    private static function selectedSession(User $user, SchoolContext $context): ?AcademicSession
    {
        if ($user->academic_session_id !== null) {
            $chosen = AcademicSession::query()->find($user->academic_session_id);

            if ($chosen !== null) {
                return $chosen;
            }
        }

        return $context->defaultSession();
    }
}
