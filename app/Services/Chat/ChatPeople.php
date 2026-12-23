<?php

namespace App\Services\Chat;

use App\Models\Staff;
use App\Models\StaffDocument;
use App\Models\User;
use App\Models\UserAbility;
use App\Support\Access\RoleAbilities;
use App\Support\License\LicenseModules;
use Insidedigit\ErpLicence\License;

/**
 * The names and photos of the people on a chat screen
 * (docs/design/staff-chat-plan.md 4.2). The chat database holds only the
 * main database's users.id, so every name comes from here - read for all the
 * people on screen together (users, their staff record and photograph,
 * their role, and their own chat ticks: a fixed handful of queries, never one
 * per message) and remembered for the rest of the request.
 *
 * Each person says whether they have left the school (staff record removed,
 * status Resigned / Retired / Terminated, or login blocked) and whether they
 * still hold chat.use. Their old messages stay either way; the screen adds
 * "(left school)" or "(no chat access)" after the name.
 *
 * A photo is served by the chat's own door (GET /chat/people/{user}/photo,
 * chat.use) - not the staff file route, which needs staff.view and a web
 * session. Its address is made as each person is handed out, for whichever
 * surface asked: the website's route, or the app's /api/v1 one.
 */
class ChatPeople
{
    /** Staff statuses that mean the person no longer works here (staff_status maps_to). */
    private const LEFT_STATUSES = ['RESIGNED', 'RETIRED', 'TERMINATED'];

    /** @var array<int, array{id: int, name: string, photo: ?string, left: bool, has_chat: bool}> */
    private array $people = [];

    public function __construct(private readonly RoleAbilities $roles) {}

    public function forget(): void
    {
        $this->people = [];
    }

    /**
     * Read everybody not read yet in this request, together.
     *
     * @param  iterable<int|null>  $userIds
     */
    public function load(iterable $userIds): void
    {
        $wanted = [];

        foreach ($userIds as $id) {
            if ($id !== null && $id > 0 && ! isset($this->people[(int) $id])) {
                $wanted[(int) $id] = true;
            }
        }

        if ($wanted === []) {
            return;
        }

        $ids = array_keys($wanted);

        $users = User::query()
            ->whereIn('id', $ids)
            ->with([
                'role',
                // A removed staff record still names who wrote the old messages.
                'staff' => fn ($query) => $query->withTrashed(),
                'staff.photo',
            ])
            ->get()
            ->keyBy('id');

        // Each person's own Chat tick (Staff -> Login access), all at once.
        $ownTicks = UserAbility::query()
            ->whereIn('user_id', $ids)
            ->where('ability', 'chat.use')
            ->pluck('granted', 'user_id')
            ->map(fn ($granted) => (bool) $granted)
            ->all();

        $chatModuleOn = ! LicenseModules::isOff('chat.use', app(License::class)->current()->disabledModules());

        foreach ($ids as $id) {
            $user = $users->get($id);

            $this->people[$id] = $user === null
                ? ['id' => $id, 'name' => __('Unknown'), 'photo' => null, 'left' => true, 'has_chat' => false]
                : $this->describe($user, $ownTicks[$id] ?? null, $chatModuleOn);
        }
    }

    /** @return array{id: int, name: string, photo_url: ?string, left: bool, has_chat: bool} */
    public function get(int $userId): array
    {
        $this->load([$userId]);

        ['photo' => $version] = $person = $this->people[$userId];
        unset($person['photo']);

        return [...$person, 'photo_url' => $version === null ? null : self::photoUrl($userId, $version)];
    }

    /**
     * The chat's address for a person's photo: the app's /api/v1 route when
     * the request came in through the API (its token cannot open a web
     * route), the website's otherwise. The version changes with the photo,
     * so a browser or the app's cache never shows the old one.
     */
    public static function photoUrl(int $userId, string $version): string
    {
        return route(request()->is('api/*') ? 'api.chat.person-photo' : 'chat.person-photo', [
            'user' => $userId,
            'v' => $version,
        ]);
    }

    /**
     * A staff member's photograph for the chat - null for a parent, a
     * student, a login with no staff record, or no photo. A removed staff
     * record still shows on their old messages, so it still has its photo.
     */
    public function photoFile(int $userId): ?StaffDocument
    {
        $user = User::query()->with('role')->find($userId);

        if ($user === null || $user->role === null || in_array($user->role->scope, ['parent', 'student'], true)) {
            return null;
        }

        /** @var Staff|null $staff */
        $staff = $user->staff()->withTrashed()->with('photo')->first();

        return $staff?->photo;
    }

    /** The name as a chat shows it: "Meena Sharma (left school)". */
    public function label(int $userId): string
    {
        $person = $this->get($userId);

        return match (true) {
            $person['left'] => __(':name (left school)', ['name' => $person['name']]),
            ! $person['has_chat'] => __(':name (no chat access)', ['name' => $person['name']]),
            default => $person['name'],
        };
    }

    /** @return array{id: int, name: string, photo: ?string, left: bool, has_chat: bool} */
    private function describe(User $user, ?bool $ownTick, bool $chatModuleOn): array
    {
        /** @var Staff|null $staff */
        $staff = $user->staff;
        $name = $staff ? $staff->fullName() : '';

        $left = $user->isBlocked()
            || ($staff !== null && ($staff->trashed() || in_array($staff->status, self::LEFT_STATUSES, true)));

        return [
            'id' => (int) $user->id,
            'name' => $name !== '' ? $name : (string) $user->name,
            'photo' => $staff?->photo ? substr(md5($staff->photo->id.'|'.$staff->photo->path), 0, 10) : null,
            'left' => $left,
            'has_chat' => ! $left && $chatModuleOn && $this->holdsChat($user, $ownTick),
        ];
    }

    /**
     * chat.use as RoleAbilities answers it - role, then the person's own
     * tick - without one query per person: the role is read once per role,
     * the ticks were read for everybody together.
     */
    private function holdsChat(User $user, ?bool $ownTick): bool
    {
        $role = $user->role;

        if ($role === null || in_array($role->scope, ['parent', 'student'], true)) {
            return false;
        }

        if ($role->isSuperAdmin()) {
            return true;
        }

        return $ownTick ?? in_array('chat.use', $this->roles->forRole($role), true);
    }
}
