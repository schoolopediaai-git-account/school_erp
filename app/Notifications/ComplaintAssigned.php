<?php

namespace App\Notifications;

use App\Models\FrontDesk\Complaint;
use App\Models\User;
use App\Notifications\Concerns\PushesToPhones;
use App\Support\Access\Abilities;
use App\Support\Access\ComplaintScope;
use App\Support\Notifications\AssignedKinds;
use Illuminate\Notifications\Notification;

/**
 * A complaint has been given to this person to look into (M23-35).
 *
 * The bell is how a teacher without the Complaints page finds it: the link
 * opens the page on this complaint, and ComplaintScope shows them only the
 * ones given to them. Everything the bell draws is copied in now, so the
 * notice still reads as a sentence after the complaint changes.
 *
 * And a push to their phone (owner, 2026-12-12), when push is on and they
 * have the app; the dashboard shows the complaints still open for them.
 */
class ComplaintAssigned extends Notification
{
    use PushesToPhones;

    /** The push opens the app's Assigned screen on its Complaints tab. */
    public const ROUTE = AssignedKinds::ROUTE;

    public function __construct(
        private readonly Complaint $complaint,
        private readonly string $from,
        private readonly string $type,
    ) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => AssignedKinds::COMPLAINT,
            'icon' => 'lists',
            'accent' => 'amber',
            'title' => __(':name gave you a complaint to look into', ['name' => $this->from]),
            'body' => __(':type · from :person', ['type' => $this->type, 'person' => $this->complaint->complainant_name]),
            // The desk opens its own page; anybody else the page of the
            // complaints given to them (ComplaintScope).
            'url' => route(
                $notifiable instanceof User && Abilities::allows($notifiable, ComplaintScope::DESK) ? 'frontdesk.complaints' : 'frontdesk.complaints.mine',
                ['complaint' => $this->complaint->id],
                false,
            ),
            'complaint_id' => $this->complaint->id,
        ];
    }

    /**
     * The phone push: lock-screen words - who gave it and the kind of
     * complaint, never what the complaint says or who made it.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string, extra: array<string, string>}
     */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => __('A complaint for you'),
            'body' => __(':name gave you a complaint to look into (:type).', ['name' => $this->from, 'type' => $this->type]),
            'route' => self::ROUTE,
            'type' => AssignedKinds::COMPLAINT,
            'id' => (string) $this->complaint->id,
            'extra' => ['tab' => (string) AssignedKinds::tab(AssignedKinds::COMPLAINT)],
        ];
    }
}
