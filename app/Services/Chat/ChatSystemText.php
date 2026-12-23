<?php

namespace App\Services\Chat;

use App\Models\Chat\Event;

/**
 * The words of a grey line in a group (docs/design/staff-chat-plan.md 7):
 * "Meena added Ravi", "You left", "Anil is now an admin".
 *
 * Worked out from the chat_events row each line belongs to, for the person
 * reading it - so the person who did it reads "You added Ravi" and the
 * person it was done to reads "Meena added you". The line's own body keeps
 * the same sentence with both names (viewer 0), as it was when it happened,
 * for the chat log.
 */
class ChatSystemText
{
    public function __construct(private readonly ChatPeople $people) {}

    public function text(int $viewerId, Event $event): string
    {
        $this->people->load([$event->actor_id, $event->target_user_id]);

        $actor = $this->who($viewerId, $event->actor_id, true);
        $target = $this->who($viewerId, $event->target_user_id, false);
        $details = $event->details ?? [];

        return match ($event->event) {
            Event::GROUP_CREATED => __(':actor made the group “:title”', ['actor' => $actor, 'title' => (string) ($details['title'] ?? '')]),
            Event::MEMBER_ADDED => __(':actor added :target', ['actor' => $actor, 'target' => $target]),
            Event::MEMBER_REMOVED => __(':actor removed :target', ['actor' => $actor, 'target' => $target]),
            Event::MEMBER_LEFT => __(':actor left', ['actor' => $actor]),
            Event::MADE_ADMIN => match (true) {
                $event->actor_id !== null => __(':actor made :target an admin', ['actor' => $actor, 'target' => $target]),
                $viewerId > 0 && $event->target_user_id === $viewerId => __('You are now an admin'),
                default => __(':target is now an admin', ['target' => $target]),
            },
            Event::REMOVED_AS_ADMIN => __(':actor removed :target as admin', ['actor' => $actor, 'target' => $target]),
            Event::RENAMED => __(':actor changed the group name to “:title”', ['actor' => $actor, 'title' => (string) ($details['new'] ?? '')]),
            Event::PHOTO_CHANGED => ($details['removed'] ?? false)
                ? __(':actor removed the group photo', ['actor' => $actor])
                : __(':actor changed the group photo', ['actor' => $actor]),
            Event::SEND_RULE_CHANGED => ($details['on'] ?? false)
                ? __(':actor changed this group so only admins can send messages', ['actor' => $actor])
                : __(':actor changed this group so everyone can send messages', ['actor' => $actor]),
            default => '',
        };
    }

    /** "You" / "you" for the reader, otherwise the name. */
    private function who(int $viewerId, ?int $userId, bool $first): string
    {
        if ($userId === null) {
            return '';
        }

        if ($viewerId > 0 && $userId === $viewerId) {
            return $first ? __('You') : __('you');
        }

        return $this->people->get($userId)['name'];
    }
}
