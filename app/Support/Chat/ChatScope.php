<?php

namespace App\Support\Chat;

use App\Models\Chat\Member;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Which chats a login may open (docs/design/staff-chat-plan.md 11): the
 * ones they are, or were, a member of - and only while they hold chat.use.
 *
 * Two answers, because the plan needs both:
 *
 *   - **is a member** - in the chat now: may send, and sees new messages;
 *   - **was a member** - left or removed: still reads the messages up to
 *     leaving and downloads their files, but sends nothing (plan 7).
 *
 * Chat.use comes first in both: taking it away closes every chat at once,
 * and giving it back opens them again (plan 3.1). A parent's or student's
 * login never holds it (Abilities::STAFF_ONLY).
 *
 * Its own class, like ParentScope and TeachingScope - one audience, one
 * rule. Each membership is read once per request and remembered.
 */
class ChatScope
{
    /** @var array<string, Member|null> "user:conversation" => their row, null for never a member */
    private array $rows = [];

    public function forget(): void
    {
        $this->rows = [];
    }

    /** Whether this login may use chat at all. */
    public function canUseChat(?User $user): bool
    {
        return $user !== null && Gate::forUser($user)->allows('chat.use');
    }

    /** Their membership row - now or in the past - or null for never. */
    public function membership(int $userId, int $conversationId): ?Member
    {
        $key = $userId.':'.$conversationId;

        if (! array_key_exists($key, $this->rows)) {
            $this->rows[$key] = Member::query()
                ->where('conversation_id', $conversationId)
                ->where('user_id', $userId)
                ->first();
        }

        return $this->rows[$key];
    }

    /** In the chat now, with chat.use: may send and sees new messages. */
    public function isMember(?User $user, int $conversationId): bool
    {
        if (! $this->canUseChat($user)) {
            return false;
        }

        /** @var User $user */
        return $this->membership($user->id, $conversationId)?->isCurrent() ?? false;
    }

    /** In the chat now or before, with chat.use: may read up to leaving and download its files. */
    public function wasMember(?User $user, int $conversationId): bool
    {
        if (! $this->canUseChat($user)) {
            return false;
        }

        /** @var User $user */
        return $this->membership($user->id, $conversationId) !== null;
    }

    /**
     * Every chat this person is in (or was in, with $includingLeft).
     *
     * @return list<int>
     */
    public function conversationIds(int $userId, bool $includingLeft = true): array
    {
        return Member::query()
            ->where('user_id', $userId)
            ->when(! $includingLeft, fn ($query) => $query->whereNull('left_at'))
            ->orderBy('conversation_id')
            ->pluck('conversation_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * The membership row, or a 403 - for every screen and endpoint that opens
     * one chat. $current: only somebody in it now (sending, adding people).
     *
     * @throws HttpException
     */
    public function authorize(?User $user, int $conversationId, bool $current = false): Member
    {
        $allowed = $current ? $this->isMember($user, $conversationId) : $this->wasMember($user, $conversationId);

        abort_unless($allowed, 403, __('You are not in this chat.'));

        /** @var User $user */
        /** @var Member */
        return $this->membership($user->id, $conversationId);
    }
}
