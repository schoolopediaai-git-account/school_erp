<?php

namespace App\Services\Chat;

use App\Models\Role;
use App\Models\Staff;
use App\Models\User;

/**
 * The staff picker behind "+ New" (docs/design/staff-chat-plan.md 3.1, 7):
 * search by name, filter by role, and only staff who may chat - on the
 * roll (status Active), with a login that is not blocked, and holding
 * chat.use. Nobody can start a chat with, or add to a group, somebody who
 * is not allowed. Never the person asking.
 *
 * Read by the Chat page now and the app's GET /api/v1/chat/staff later.
 */
class ChatDirectory
{
    /** The most one search shows: type more of the name to narrow it. */
    public const LIMIT = 50;

    public function __construct(private readonly ChatPeople $people) {}

    /**
     * The roles to filter by - the roles table's staff roles.
     *
     * @return array<string, string> code => name
     */
    public function roleOptions(): array
    {
        return Role::query()->forStaff()->ordered()->pluck('name', 'code')->map(fn ($name) => (string) $name)->all();
    }

    /**
     * @return array{people: list<array{user_id: int, name: string, role: string, photo_url: ?string, initials: string}>, more: bool}
     */
    public function search(User $me, string $search = '', ?string $roleCode = null): array
    {
        $roleId = $roleCode !== null && $roleCode !== ''
            ? Role::query()->forStaff()->where('code', $roleCode)->value('id')
            : null;

        if ($roleCode !== null && $roleCode !== '' && $roleId === null) {
            return ['people' => [], 'more' => false];
        }

        // A few more than shown: some of them may turn out not to hold chat.use.
        $staff = Staff::query()
            ->active()
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $me->id)
            ->search(trim($search))
            ->whereHas('user', fn ($q) => $q->whereNull('blocked_at')->when($roleId !== null, fn ($q) => $q->where('role_id', $roleId)))
            ->with('user.role')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(self::LIMIT * 2)
            ->get();

        $this->people->load($staff->pluck('user_id'));

        $people = [];

        foreach ($staff as $member) {
            $person = $this->people->get((int) $member->user_id);

            if ($person['left'] || ! $person['has_chat']) {
                continue;
            }

            $people[] = [
                'user_id' => $person['id'],
                'name' => $person['name'],
                'role' => (string) ($member->user?->role?->name ?? ''),
                'photo_url' => $person['photo_url'],
                'initials' => mb_strtoupper(mb_substr((string) $member->first_name, 0, 1).mb_substr((string) $member->last_name, 0, 1)),
            ];
        }

        return [
            'people' => array_slice($people, 0, self::LIMIT),
            'more' => count($people) > self::LIMIT,
        ];
    }
}
