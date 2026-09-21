<?php

namespace App\Livewire\Communication;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Notice;
use App\Services\NoticeService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * The notice board (M23-05): what the office and the principal put up, and
 * what every member of staff reads on their dashboard.
 *
 * Thin by ADR-002 - who may see a notice, when it is live and who gets told
 * are all NoticeService's answers. This screen writes the form and shows the
 * list.
 */
class NoticeBoard extends Component
{
    use InteractsWithToasts;

    /** ALL, DRAFT, PUBLISHED or ARCHIVED. */
    #[Url(as: 'show')]
    public string $status = 'ALL';

    /** NOTICE, EVENT, or null for both. */
    #[Url(as: 'kind')]
    public ?string $kind = null;

    /** The notice being written; 0 while putting up a new one. */
    #[Url(as: 'notice')]
    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    public function mount(): void
    {
        $this->mayWrite();

        if ($this->editingId) {
            $this->edit($this->editingId);
        }
    }

    // --------------------------------------------------------------- form

    public function compose(): void
    {
        $this->editingId = 0;
        $this->form = self::blank();
    }

    public function edit(int $id): void
    {
        $notice = Notice::find($id);

        if (! $notice) {
            $this->editingId = null;

            return;
        }

        $this->editingId = $notice->id;
        $this->form = [
            'title' => $notice->title,
            'body' => $notice->body ?? '',
            'kind' => $notice->kind,
            'audience' => $notice->audience,
            'event_on' => $notice->event_on?->toDateString() ?? '',
            'event_time' => $notice->event_time ?? '',
            'venue' => $notice->venue ?? '',
            'publish_on' => $notice->publish_on?->toDateString() ?? '',
            'expires_on' => $notice->expires_on?->toDateString() ?? '',
            'is_pinned' => (bool) $notice->is_pinned,
        ];
    }

    public function close(): void
    {
        $this->editingId = null;
        $this->form = [];
    }

    public function save(NoticeService $notices): void
    {
        $saved = $this->attempt(fn () => $notices->save(
            $this->form,
            $this->editingId ? Notice::findOrFail($this->editingId) : null,
            auth()->id(),
        ));

        if ($saved) {
            $this->close();
            $this->toast(__('Saved as a draft. Put it up when it is ready.'));
        }
    }

    /** Write it and put it on the board in one press - the usual case. */
    public function saveAndPublish(NoticeService $notices): void
    {
        $notice = $this->attempt(fn () => $notices->save(
            $this->form,
            $this->editingId ? Notice::findOrFail($this->editingId) : null,
            auth()->id(),
        ));

        if (! $notice) {
            return;
        }

        $this->attempt(fn () => $notices->publish($notice, auth()->id()));
        $this->close();
        $this->toast(__('On the board. Everybody it is for has been told.'));
    }

    // ------------------------------------------------------------- actions

    public function publish(int $id, NoticeService $notices): void
    {
        if ($this->attempt(fn () => $notices->publish(Notice::findOrFail($id), auth()->id()))) {
            $this->toast(__('On the board. Everybody it is for has been told.'));
        }
    }

    public function archive(int $id, NoticeService $notices): void
    {
        if ($this->attempt(fn () => $notices->archive(Notice::findOrFail($id)))) {
            $this->toast(__('Taken down. It stays in the list.'));
        }
    }

    public function togglePin(int $id, NoticeService $notices): void
    {
        $this->mayWrite();

        $notice = Notice::findOrFail($id);
        $notices->pin($notice, ! $notice->is_pinned);
    }

    public function delete(int $id, NoticeService $notices): void
    {
        if ($this->attempt(fn () => $notices->delete(Notice::findOrFail($id)))) {
            $this->close();
            $this->toast(__('Removed.'));
        }
    }

    /**
     * Run a service call and turn its refusal into a toast.
     *
     * The one try/catch on this screen rather than five - the same reasoning
     * as the API's single renderer, at a smaller scale.
     */
    private function attempt(callable $work): mixed
    {
        // Checked on every write, not only on the way in: mount() runs once,
        // and a Livewire action is a fresh request that would otherwise reach
        // the service on a component somebody kept open after losing the
        // ability - or hydrated by hand.
        $this->mayWrite();

        try {
            return $work();
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return null;
        }
    }

    /**
     * Only the school itself puts a notice up: super admin, admin, principal
     * (Support\Access\Abilities). Everybody else reads the board on their
     * dashboard and never reaches this screen - the route refuses it, the
     * sidebar does not offer it, and this refuses it again.
     */
    private function mayWrite(): void
    {
        abort_unless(auth()->check() && Gate::allows('notices.manage'), 403);
    }

    /** @return array<string, mixed> */
    private static function blank(): array
    {
        return [
            'title' => '', 'body' => '', 'kind' => Notice::NOTICE, 'audience' => 'ALL',
            'event_on' => '', 'event_time' => '', 'venue' => '',
            'publish_on' => now()->toDateString(), 'expires_on' => '', 'is_pinned' => false,
        ];
    }

    #[Layout('components.layouts.app')]
    public function render(NoticeService $notices)
    {
        return view('livewire.communication.notice-board', [
            'notices' => $notices->board($this->status, $this->kind),
            'summary' => $notices->summary(),
            'staffCount' => $notices->staffCount(),
        ])->title(__('Notice board'));
    }
}
