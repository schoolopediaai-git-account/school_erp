<?php

namespace App\Livewire;

use App\Models\AcademicSession;
use App\Support\Context\SchoolContext;
use Livewire\Component;

/**
 * The session picker in the header.
 *
 * Switching writes to users.academic_session_id and nothing else, so it moves
 * this user's view of the data and no one else's. An accountant can open last
 * year to answer a question while a teacher is marking today's attendance.
 *
 * Clearing the choice puts the user back on the school default, which is the
 * only way back once you have switched - so it is offered explicitly rather
 * than left as a puzzle.
 */
class SessionSwitcher extends Component
{
    public ?int $sessionId = null;

    public function mount(SchoolContext $context): void
    {
        $this->sessionId = auth()->user()?->academic_session_id ?? $context->sessionId();
    }

    public function switchTo(int $id, SchoolContext $context): void
    {
        $session = AcademicSession::findOrFail($id);

        $context->switchTo(auth()->user(), $session);
        $this->sessionId = $session->id;

        // This one navigates, so the message rides along in the session and the
        // layout's toast picks it up on the next page.
        session()->flash('status', __('You are now working in :name. No other user is affected.', [
            'name' => $session->name,
        ]));

        // Everything on screen is session-scoped, so a full reload is the
        // honest response - a partial refresh would leave stale panels behind.
        $this->redirect(request()->header('Referer') ?? route('dashboard'), navigate: true);
    }

    public function followDefault(SchoolContext $context): void
    {
        $context->switchTo(auth()->user(), null);

        session()->flash('status', __('You are following the school default session again.'));

        $this->redirect(request()->header('Referer') ?? route('dashboard'), navigate: true);
    }

    public function render()
    {
        $context = app(SchoolContext::class);

        return view('livewire.session-switcher', [
            'sessions' => AcademicSession::query()->orderByDesc('starts_on')->get(),
            'active' => $context->session(),
            'default' => $context->defaultSession(),
            'followingDefault' => $context->isFollowingDefault(),
        ]);
    }
}
