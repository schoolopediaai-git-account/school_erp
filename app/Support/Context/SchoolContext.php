<?php

namespace App\Support\Context;

use App\Models\AcademicSession;
use App\Models\School;
use App\Models\User;

/**
 * The current school and session, resolved in one place.
 *
 * "Current session" must never be implicit (ADR-012). Every scoped query and
 * every new record goes through here, so when a user switches session it
 * changes one class rather than two hundred call sites.
 *
 * Two levels, in this order:
 *   1. the signed-in user's own choice (users.academic_session_id)
 *   2. the school default (academic_sessions.is_current)
 *
 * That ordering is the whole point of per-user switching: an accountant can
 * open last year to answer a question without moving the ground under every
 * teacher who is marking today's attendance.
 *
 * The mobile app has no session switch (owner, 2026-12-31): a request to
 * /api/* skips level 1 and always works in the school default, whatever this
 * user has picked on the website.
 */
class SchoolContext
{
    private ?School $school = null;

    private ?AcademicSession $session = null;

    private bool $sessionResolved = false;

    public function school(): ?School
    {
        return $this->school ??= School::query()->first();
    }

    public function schoolId(): ?int
    {
        return $this->school()?->id;
    }

    public function session(): ?AcademicSession
    {
        if ($this->sessionResolved) {
            return $this->session;
        }

        $this->sessionResolved = true;
        $schoolId = $this->schoolId();

        if ($schoolId === null) {
            return $this->session = null;
        }

        $chosen = request()->is('api/*') ? null : auth()->user()?->academic_session_id;

        if ($chosen !== null) {
            // scope-exempt: the id came from this user's own row, and the
            // where() below still pins it to their school.
            $session = AcademicSession::query()
                ->withoutGlobalScopes()
                ->where('school_id', $schoolId)
                ->find($chosen);

            if ($session) {
                return $this->session = $session;
            }
        }

        return $this->session = AcademicSession::query()
            ->where('school_id', $schoolId)
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->first();
    }

    public function sessionId(): ?int
    {
        return $this->session()?->id;
    }

    /** The school-wide default, regardless of who is signed in. */
    public function defaultSession(): ?AcademicSession
    {
        return AcademicSession::query()
            ->where('school_id', $this->schoolId())
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->first();
    }

    public function isFollowingDefault(): bool
    {
        return auth()->user()?->academic_session_id === null;
    }

    /** Switch this user only. Nobody else's view moves. */
    public function switchTo(User $user, ?AcademicSession $session): void
    {
        $user->forceFill(['academic_session_id' => $session?->id])->save();

        $this->forget();
    }

    public function useSession(AcademicSession $session): void
    {
        $this->session = $session;
        $this->sessionResolved = true;
    }

    public function forget(): void
    {
        $this->school = null;
        $this->session = null;
        $this->sessionResolved = false;
    }
}
