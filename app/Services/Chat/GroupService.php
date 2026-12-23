<?php

namespace App\Services\Chat;

use App\Exceptions\DomainRefusal;
use App\Models\Chat\Conversation;
use App\Models\Chat\Event;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\User;
use App\Support\Chat\ChatScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Groups (docs/design/staff-chat-plan.md 7): make one, add and remove
 * people, make and unmake admins, rename, change the photo, "only admins can
 * send", and leave.
 *
 * The one place these happen - the Chat page calls it now, /api/v1/chat
 * will call it too (ADR-002). It takes the person and plain values and
 * returns models or plain arrays; nothing here knows about a screen.
 *
 * Rules:
 *   - making a group needs chat.create_group (and chat.use); the maker is
 *     its first admin;
 *   - only an admin changes a group; anybody in it may leave;
 *   - the last admin leaving hands the group to the member who has been in
 *     it longest;
 *   - only staff who may chat (active, chat.use) can be added, up to the
 *     school's group size (Chat settings, default 100, the admin counted);
 *   - a new member sees only what is sent from joining on; somebody who left
 *     or was removed keeps reading up to that moment and sends nothing - both
 *     are the member row's joined_at / left_at, read by ChatService::canSee;
 *   - every change is a grey line in the chat (a `system` message) and a
 *     chat_events row; the row's message_id points at its line, and the line's
 *     words for each reader come from ChatSystemText.
 *
 * Every write goes to the chat database only (plan 4.2). The group row is
 * locked while people are added, so two admins adding at once cannot pass
 * the size limit between them.
 */
class GroupService
{
    /** The longest group name (chat_conversations.title). */
    public const MAX_TITLE = 100;

    /** A group photo is kept as a square this many pixels wide. */
    public const PHOTO_EDGE = 320;

    /** @var list<string> what a group photo may be, by its bytes */
    public const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly ChatScope $scope,
        private readonly ChatPeople $people,
        private readonly ChatSettingsService $settings,
        private readonly ChatDirectory $directory,
        private readonly ChatSystemText $text,
        private readonly ImageManager $images,
    ) {}

    /**
     * Make a group: a name, the staff in it (not counting the maker), an
     * optional photo. The maker is its admin.
     *
     * @param  list<int>  $memberIds
     */
    public function create(User $me, string $title, array $memberIds, ?UploadedFile $photo = null, bool $onlyAdminsSend = false): Conversation
    {
        abort_unless($this->scope->canUseChat($me) && Gate::forUser($me)->allows('chat.create_group'), 403, __('You are not allowed to make chat groups.'));

        $title = $this->cleanTitle($title);
        $ids = $this->cleanIds($memberIds, $me);

        if ($ids === []) {
            throw DomainRefusal::forField('members', __('Pick at least one staff member for the group.'));
        }

        $this->assertSize(count($ids) + 1);
        $this->assertMayJoin($ids);
        $photoPath = $photo !== null ? $this->storePhoto($photo) : null;

        $conversation = DB::connection('chat')->transaction(function () use ($me, $title, $ids, $photoPath, $onlyAdminsSend) {
            $now = now();

            $conversation = Conversation::create([
                'type' => Conversation::GROUP,
                'title' => $title,
                'photo_path' => $photoPath,
                'only_admins_send' => $onlyAdminsSend,
                'created_by' => $me->id,
            ]);

            Member::create([
                'conversation_id' => $conversation->id,
                'user_id' => $me->id,
                'role' => Member::ADMIN,
                'joined_at' => $now,
            ]);

            foreach ($ids as $id) {
                Member::create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $id,
                    'role' => Member::MEMBER,
                    'joined_at' => $now,
                ]);
            }

            $line = $this->line($conversation, (int) $me->id, Event::GROUP_CREATED, null, ['title' => $title, 'only_admins_send' => $onlyAdminsSend], $now);

            // Everybody put in at the start is in the log one by one; the
            // chat itself shows the one "made the group" line.
            foreach ($ids as $id) {
                Event::create([
                    'conversation_id' => $conversation->id,
                    'actor_id' => $me->id,
                    'event' => Event::MEMBER_ADDED,
                    'target_user_id' => $id,
                    'details' => ['at_create' => true],
                    'created_at' => $now,
                ]);
            }

            // The maker has seen their own line.
            Member::query()->where('conversation_id', $conversation->id)->where('user_id', $me->id)
                ->update(['last_read_message_id' => $line->id, 'last_delivered_message_id' => $line->id]);

            return $conversation;
        });

        $this->scope->forget();

        return $conversation->refresh();
    }

    /**
     * Add people (admins only). Somebody already in the group is skipped;
     * somebody who left before comes back, seeing only what is sent from now.
     *
     * @param  list<int>  $userIds
     * @return list<int> who was added
     */
    public function addMembers(User $me, int $conversationId, array $userIds): array
    {
        $this->adminOf($me, $conversationId);

        $current = $this->currentIds($conversationId);
        $ids = array_values(array_diff($this->cleanIds($userIds, $me), $current));

        if ($ids === []) {
            throw DomainRefusal::forField('members', __('Pick at least one staff member who is not in the group yet.'));
        }

        $this->assertMayJoin($ids);

        DB::connection('chat')->transaction(function () use ($me, $conversationId, $ids) {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversationId);

            // Counted again under the lock: another admin may have just added people.
            $this->assertSize(Member::query()->where('conversation_id', $conversationId)->whereNull('left_at')->count() + count($ids));

            foreach ($ids as $id) {
                $now = now();
                // Older messages never count as unread for them: they cannot see them.
                $upTo = (int) $conversation->last_message_id;

                $row = Member::query()->where('conversation_id', $conversationId)->where('user_id', $id)->first();
                $values = [
                    'role' => Member::MEMBER,
                    'joined_at' => $now,
                    'left_at' => null,
                    'last_read_message_id' => $upTo,
                    'last_delivered_message_id' => $upTo,
                    'marked_unread' => false,
                ];

                if ($row === null) {
                    Member::create(['conversation_id' => $conversationId, 'user_id' => $id, ...$values]);
                } else {
                    $row->forceFill($values)->save();
                }

                $line = $this->line($conversation, (int) $me->id, Event::MEMBER_ADDED, $id, null, $now);
                $conversation->last_message_id = $line->id;
            }
        });

        $this->scope->forget();

        return $ids;
    }

    /** Take somebody out of the group (admins only). Removing yourself is leaving. */
    public function removeMember(User $me, int $conversationId, int $userId): void
    {
        if ($userId === (int) $me->id) {
            $this->leave($me, $conversationId);

            return;
        }

        $this->adminOf($me, $conversationId);
        $target = $this->currentRow($conversationId, $userId);

        DB::connection('chat')->transaction(function () use ($me, $conversationId, $target) {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversationId);
            $now = now();

            $target->forceFill(['left_at' => $now, 'role' => Member::MEMBER])->save();
            $this->line($conversation, (int) $me->id, Event::MEMBER_REMOVED, $target->user_id, null, $now);
        });

        $this->scope->forget();
    }

    /** Make somebody in the group an admin (admins only). */
    public function makeAdmin(User $me, int $conversationId, int $userId): Member
    {
        $this->adminOf($me, $conversationId);
        $target = $this->currentRow($conversationId, $userId);

        if ($target->isAdmin()) {
            return $target;
        }

        DB::connection('chat')->transaction(function () use ($me, $conversationId, $target) {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversationId);
            $now = now();

            $target->forceFill(['role' => Member::ADMIN])->save();
            $this->line($conversation, (int) $me->id, Event::MADE_ADMIN, $target->user_id, null, $now);
        });

        $this->scope->forget();

        return $target->refresh();
    }

    /**
     * Take the admin role back (admins only). A group always keeps one
     * admin: the last one cannot step down - they make somebody else admin
     * first, or leave (which hands the group on).
     */
    public function removeAdmin(User $me, int $conversationId, int $userId): Member
    {
        $this->adminOf($me, $conversationId);
        $target = $this->currentRow($conversationId, $userId);

        if (! $target->isAdmin()) {
            return $target;
        }

        DB::connection('chat')->transaction(function () use ($me, $conversationId, $target) {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversationId);

            $admins = Member::query()->where('conversation_id', $conversationId)->whereNull('left_at')->where('role', Member::ADMIN)->count();

            if ($admins <= 1) {
                throw new DomainRefusal(__('A group needs at least one admin. Make somebody else an admin first.'));
            }

            $now = now();
            $target->forceFill(['role' => Member::MEMBER])->save();
            $this->line($conversation, (int) $me->id, Event::REMOVED_AS_ADMIN, $target->user_id, null, $now);
        });

        $this->scope->forget();

        return $target->refresh();
    }

    /** Give the group a new name (admins only). */
    public function rename(User $me, int $conversationId, string $title): Conversation
    {
        $this->adminOf($me, $conversationId);
        $title = $this->cleanTitle($title);

        DB::connection('chat')->transaction(function () use ($me, $conversationId, $title) {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversationId);

            if ($conversation->title === $title) {
                return;
            }

            $old = $conversation->title;
            $conversation->forceFill(['title' => $title])->save();
            $this->line($conversation, (int) $me->id, Event::RENAMED, null, ['old' => $old, 'new' => $title], now());
        });

        return Conversation::query()->findOrFail($conversationId);
    }

    /**
     * A new group photo, or none (null) - admins only. The old photo stays
     * on disk: files are kept (plan 9, Q4).
     */
    public function changePhoto(User $me, int $conversationId, ?UploadedFile $photo): Conversation
    {
        $this->adminOf($me, $conversationId);
        $path = $photo !== null ? $this->storePhoto($photo) : null;

        DB::connection('chat')->transaction(function () use ($me, $conversationId, $path) {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversationId);

            if ($path === null && $conversation->photo_path === null) {
                return;
            }

            $conversation->forceFill(['photo_path' => $path])->save();
            $this->line($conversation, (int) $me->id, Event::PHOTO_CHANGED, null, ['removed' => $path === null], now());
        });

        return Conversation::query()->findOrFail($conversationId);
    }

    /** "Only admins can send messages" on or off (admins only). */
    public function setOnlyAdminsSend(User $me, int $conversationId, bool $on): Conversation
    {
        $this->adminOf($me, $conversationId);

        DB::connection('chat')->transaction(function () use ($me, $conversationId, $on) {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversationId);

            if ($conversation->only_admins_send === $on) {
                return;
            }

            $conversation->forceFill(['only_admins_send' => $on])->save();
            $this->line($conversation, (int) $me->id, Event::SEND_RULE_CHANGED, null, ['on' => $on], now());
        });

        return Conversation::query()->findOrFail($conversationId);
    }

    /**
     * Leave the group. They keep reading what was sent up to now and send
     * nothing more. If they were its last admin, the member who has been in
     * the group longest becomes admin.
     *
     * @return ?int the user who became admin, if anybody did
     */
    public function leave(User $me, int $conversationId): ?int
    {
        $member = $this->scope->authorize($me, $conversationId, current: true);
        $this->assertGroup($conversationId);

        $heir = DB::connection('chat')->transaction(function () use ($me, $conversationId, $member) {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversationId);
            $now = now();
            $wasAdmin = $member->isAdmin();

            Member::query()->whereKey($member->id)->update(['left_at' => $now, 'role' => Member::MEMBER, 'updated_at' => $now]);
            $line = $this->line($conversation, (int) $me->id, Event::MEMBER_LEFT, null, null, $now);
            $conversation->last_message_id = $line->id;

            $rest = Member::query()->where('conversation_id', $conversationId)->whereNull('left_at');

            if (! $wasAdmin || (clone $rest)->where('role', Member::ADMIN)->exists()) {
                return null;
            }

            /** @var Member|null $oldest */
            $oldest = (clone $rest)->orderBy('joined_at')->orderBy('id')->first();

            if ($oldest === null) {
                return null;
            }

            $oldest->forceFill(['role' => Member::ADMIN])->save();
            $this->line($conversation, null, Event::MADE_ADMIN, $oldest->user_id, ['reason' => 'last_admin_left'], $now);

            return $oldest->user_id;
        });

        $this->scope->forget();

        return $heir;
    }

    /**
     * Group info: its name, photo, rules and the people in it now - admins
     * first, then by name. Anybody who is or was in it may look; only an
     * admin may change it (`me.admin`).
     *
     * @return array{id: int, title: string, has_photo: bool, photo_url: ?string, only_admins_send: bool, created_by: int, created_by_name: string, created_at: ?string, max_members: int, me: array{admin: bool, current: bool}, members: list<array{user_id: int, name: string, label: string, photo_url: ?string, initials: string, admin: bool, me: bool, has_chat: bool, left: bool, joined_at: string}>}
     */
    public function details(User $me, int $conversationId): array
    {
        $mine = $this->scope->authorize($me, $conversationId);
        $conversation = $this->assertGroup($conversationId);

        $rows = Member::query()->where('conversation_id', $conversationId)->whereNull('left_at')->get();
        $this->people->load([...$rows->pluck('user_id')->all(), $conversation->created_by]);

        $members = $rows->map(fn (Member $row) => [
            'user_id' => $row->user_id,
            'name' => $this->people->get($row->user_id)['name'],
            'label' => $this->people->label($row->user_id),
            'photo_url' => $this->people->get($row->user_id)['photo_url'],
            'initials' => ChatFeed::initials($this->people->get($row->user_id)['name']),
            'admin' => $row->isAdmin(),
            'me' => $row->user_id === (int) $me->id,
            // Message (a one-to-one chat) only for somebody who can still use chat.
            'has_chat' => $this->people->get($row->user_id)['has_chat'],
            'left' => $this->people->get($row->user_id)['left'],
            'joined_at' => $row->joined_at->toIso8601String(),
        ])->sort(fn (array $a, array $b) => [! $a['me'], ! $a['admin'], mb_strtolower($a['name'])] <=> [! $b['me'], ! $b['admin'], mb_strtolower($b['name'])])
            ->values()->all();

        return [
            'id' => $conversation->id,
            'title' => (string) $conversation->title,
            'has_photo' => $conversation->photo_path !== null,
            'photo_url' => ChatFeed::groupPhotoUrl($conversation),
            'only_admins_send' => $conversation->only_admins_send,
            'created_by' => $conversation->created_by,
            'created_by_name' => $this->people->get($conversation->created_by)['name'],
            'created_at' => $conversation->created_at?->toIso8601String(),
            'max_members' => $this->settings->current()->max_group_members,
            'me' => ['admin' => $mine->isCurrent() && $mine->isAdmin(), 'current' => $mine->isCurrent()],
            'members' => $members,
        ];
    }

    /**
     * The staff an admin may add: the picker's people (active, chat.use),
     * less those in the group now.
     *
     * @return array{people: list<array{user_id: int, name: string, role: string, photo_url: ?string, initials: string}>, more: bool}
     */
    public function candidates(User $me, int $conversationId, string $search = '', ?string $roleCode = null): array
    {
        $this->adminOf($me, $conversationId);
        $current = $this->currentIds($conversationId);
        $found = $this->directory->search($me, $search, $roleCode);

        return [
            'people' => array_values(array_filter($found['people'], fn (array $p) => ! in_array($p['user_id'], $current, true))),
            'more' => $found['more'],
        ];
    }

    /**
     * Where the group's photo is on the private disk ('local'), for anybody
     * who is or was in the group; null when it has none.
     */
    public function photoPath(User $me, int $conversationId): ?string
    {
        $this->scope->authorize($me, $conversationId);

        return $this->assertGroup($conversationId)->photo_path;
    }

    // ------------------------------------------------------------ helpers

    /**
     * A grey line in the chat and its log row, as one change. The line's
     * body is the sentence in English with both names, for the chat log.
     *
     * @param  array<string, mixed>|null  $details
     */
    private function line(Conversation $conversation, ?int $actorId, string $event, ?int $targetId, ?array $details, Carbon $now): Message
    {
        $row = new Event([
            'conversation_id' => $conversation->id,
            'actor_id' => $actorId,
            'event' => $event,
            'target_user_id' => $targetId,
            'details' => $details,
            'created_at' => $now,
        ]);

        $line = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $actorId,
            'type' => Message::SYSTEM,
            'body' => $this->englishText($row),
            'created_at' => $now,
        ]);

        $row->setAttribute('message_id', $line->id);
        $row->save();

        Conversation::query()->whereKey($conversation->id)->update([
            'last_message_id' => $line->id,
            'last_message_at' => $now,
            'updated_at' => $now,
        ]);

        return $line;
    }

    /** The line's words for the log: English, both names, nobody's "You". */
    private function englishText(Event $event): string
    {
        $locale = app()->getLocale();
        app()->setLocale('en');

        try {
            return $this->text->text(0, $event);
        } finally {
            app()->setLocale($locale);
        }
    }

    /** In the group now, as an admin - or a 403 / a refusal that says why. */
    private function adminOf(User $me, int $conversationId): Member
    {
        $member = $this->scope->authorize($me, $conversationId, current: true);
        $this->assertGroup($conversationId);

        if (! $member->isAdmin()) {
            throw new DomainRefusal(__('Only the group admins can change the group.'));
        }

        return $member;
    }

    private function assertGroup(int $conversationId): Conversation
    {
        $conversation = Conversation::query()->findOrFail($conversationId);

        if (! $conversation->isGroup()) {
            throw new DomainRefusal(__('This is not a group.'));
        }

        return $conversation;
    }

    private function currentRow(int $conversationId, int $userId): Member
    {
        $row = Member::query()->where('conversation_id', $conversationId)->where('user_id', $userId)->whereNull('left_at')->first();

        if ($row === null) {
            throw new DomainRefusal(__('This person is not in the group.'));
        }

        return $row;
    }

    /** @return list<int> */
    private function currentIds(int $conversationId): array
    {
        return Member::query()->where('conversation_id', $conversationId)->whereNull('left_at')
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    private function cleanTitle(string $title): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');

        if ($title === '') {
            throw DomainRefusal::forField('title', __('Give the group a name.'));
        }

        if (mb_strlen($title) > self::MAX_TITLE) {
            throw DomainRefusal::forField('title', __('A group name can be at most :max characters long.', ['max' => self::MAX_TITLE]));
        }

        return $title;
    }

    /**
     * @param  array<int|string, mixed>  $ids
     * @return list<int> unique, positive, never the person asking
     */
    private function cleanIds(array $ids, User $me): array
    {
        $clean = [];

        foreach ($ids as $id) {
            $id = (int) $id;

            if ($id > 0 && $id !== (int) $me->id) {
                $clean[$id] = $id;
            }
        }

        return array_values($clean);
    }

    /** @param  list<int>  $ids */
    private function assertMayJoin(array $ids): void
    {
        $this->people->load($ids);

        foreach ($ids as $id) {
            $person = $this->people->get($id);

            if ($person['left'] || ! $person['has_chat']) {
                throw DomainRefusal::forField('members', __(':name cannot use chat, so cannot be added to a group.', ['name' => $person['name']]));
            }
        }
    }

    private function assertSize(int $total): void
    {
        $max = $this->settings->current()->max_group_members;

        if ($total > $max) {
            throw DomainRefusal::forField('members', __('A group can have at most :max people (Chat settings). This would make :count.', ['max' => $max, 'count' => $total]));
        }
    }

    /**
     * Check and keep a group photo: a JPG, PNG or WebP (by its bytes) within
     * the chat file size limit, cut to a square and saved as WebP on the
     * private disk. Never public: it is shown through the ERP, to members.
     */
    private function storePhoto(UploadedFile $photo): string
    {
        $mime = $photo->getMimeType() ?: '';

        if (! in_array($mime, self::PHOTO_MIMES, true)) {
            throw DomainRefusal::forField('photo', __('A group photo must be a picture — JPG, PNG or WebP.'));
        }

        $max = $this->settings->effectiveMaxFileBytes();

        if (($photo->getSize() ?: 0) > $max) {
            throw DomainRefusal::forField('photo', __('The photo must be smaller than :size.', ['size' => ChatFiles::sizeLabel($max)]));
        }

        try {
            $encoded = (string) $this->images->read((string) $photo->getRealPath())
                ->cover(self::PHOTO_EDGE, self::PHOTO_EDGE)
                ->toWebp(80);
        } catch (Throwable) {
            throw DomainRefusal::forField('photo', __('This picture could not be read. Try another one.'));
        }

        $path = 'chat/groups/'.now()->format('Y/m').'/'.Str::random(40).'.webp';
        Storage::disk(ChatFiles::DISK)->put($path, $encoded);

        return $path;
    }
}
