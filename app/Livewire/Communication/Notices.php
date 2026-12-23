<?php

namespace App\Livewire\Communication;

use App\Models\Notice;
use App\Services\NoticeService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The notice board, read - what every member of staff opens from the bell or
 * the dashboard.
 *
 * Writing stays on Communication → Notice board, which only the admin and the
 * principal can open. This page was missing at first: the bell sent every
 * teacher to the writing screen, and every teacher got a 403 for trying to read
 * a notice that was meant for them.
 *
 * Who may see a notice is NoticeService's answer - the same one the dashboard
 * and `/api/v1/notices` ask - so this page cannot show a heads-only notice to a
 * teacher that the dashboard would have kept back.
 */
class Notices extends Component
{
    /** The notice somebody was sent here to read, from the bell or the dashboard. */
    #[Url(as: 'notice')]
    public ?int $noticeId = null;

    /**
     * Drawn as the Notices tab of the Notifications page rather than as a page
     * of its own: the page supplies the heading, so this one leaves its out.
     */
    public bool $embedded = false;

    public function open(int $id): void
    {
        $this->noticeId = $this->noticeId === $id ? null : $id;
    }

    #[Layout('components.layouts.app')]
    public function render(NoticeService $notices)
    {
        $user = auth()->user();
        $board = $notices->forUser($user, null);

        // A link can outlive its notice: the bell keeps a message about a
        // notice that has since come down. One this person may still see but
        // that is no longer on the board is shown on its own above the list;
        // one they may not see at all is not described - only said to be gone.
        $opened = null;
        $gone = false;

        if ($this->noticeId && ! $board->contains('id', $this->noticeId)) {
            $candidate = Notice::query()->with('publishedBy')->find($this->noticeId);

            if ($candidate && $candidate->isPublished() && $notices->sees($user, $candidate)) {
                $opened = $candidate;
            } else {
                $gone = true;
            }
        }

        // Signed, short-lived addresses for the documents - only ever made
        // for notices this person may read, which is all this page lists.
        $fileUrls = $board->concat(array_filter([$opened]))
            ->filter(fn (Notice $n) => $n->hasAttachment())
            ->mapWithKeys(fn (Notice $n) => [$n->id => $notices->attachmentUrl($n)])
            ->all();

        return view('livewire.communication.notices', [
            'fileUrls' => $fileUrls,
            'board' => $board,
            'upcoming' => $notices->upcomingFor($user, 20),
            'opened' => $opened,
            'gone' => $gone,
            // A parent reads how many students a notice went to, not who.
            'nameStudents' => ! $notices->readsAsParent($user),
        ])->title(__('Notices'));
    }
}
