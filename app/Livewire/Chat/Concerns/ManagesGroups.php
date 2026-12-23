<?php

namespace App\Livewire\Chat\Concerns;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\Chat\ChatGroupRequest;
use App\Models\User;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\GroupService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The Chat page's group drawers (docs/design/staff-chat-plan.md 7, 10.1):
 * "New group" in + New, and Group info. Every change is one GroupService
 * call - the rules live there, for the app's API too (ADR-002). After a
 * change the page's script is told (`chat-changed`) and polls at once, so
 * the grey line and the new name or people show without waiting.
 *
 * @property bool $picking
 * @property string $pickSearch
 * @property string $pickRole
 *
 * @method bool startChat(int $userId)
 */
trait ManagesGroups
{
    /** + New: 'chat' (one person) or 'group'. */
    public string $pickMode = 'chat';

    /** @var list<int> New group: the staff picked so far. */
    public array $groupPicked = [];

    public string $groupTitle = '';

    public bool $groupAdminsOnly = false;

    public ?TemporaryUploadedFile $groupPhoto = null;

    /** Group info: the group shown. */
    public ?int $groupId = null;

    /** Group info: the add-people panel is open. */
    public bool $adding = false;

    /** @var list<int> */
    public array $addPicked = [];

    public string $addSearch = '';

    public string $addRole = '';

    public bool $renaming = false;

    public string $renameTo = '';

    public ?TemporaryUploadedFile $newGroupPhoto = null;

    // ----------------------------------------------------------- New group

    public function startGroup(): void
    {
        abort_unless(Gate::allows('chat.create_group'), 403);

        $this->resetGroupForm();
        $this->pickSearch = '';
        $this->pickRole = '';
        $this->pickMode = 'group';
        $this->picking = true;
    }

    public function switchPick(string $mode): void
    {
        if ($mode === 'group') {
            abort_unless(Gate::allows('chat.create_group'), 403);
        }

        $this->pickMode = $mode === 'group' ? 'group' : 'chat';
        $this->resetErrorBag();
    }

    public function togglePicked(int $userId): void
    {
        $this->groupPicked = self::toggle($this->groupPicked, $userId);
        $this->resetErrorBag('groupPicked');
    }

    public function createGroup(): void
    {
        abort_unless(Gate::allows('chat.create_group'), 403);

        $fields = ['title' => 'groupTitle', 'members' => 'groupPicked', 'photo' => 'groupPhoto', 'only_admins_send' => 'groupAdminsOnly'];

        try {
            Validator::make([
                'title' => $this->groupTitle,
                'members' => $this->groupPicked,
                'photo' => $this->groupPhoto,
                'only_admins_send' => $this->groupAdminsOnly,
            ], ChatGroupRequest::rulesFor(), ChatGroupRequest::messagesFor())->validate();

            $group = app(GroupService::class)->create($this->me(), $this->groupTitle, $this->groupPicked, $this->groupPhoto, $this->groupAdminsOnly);
        } catch (ValidationException $invalid) {
            foreach ($invalid->errors() as $key => $messages) {
                $this->addError($fields[explode('.', $key)[0]] ?? 'groupPicked', (string) $messages[0]);
            }

            return;
        } catch (DomainRefusal $refusal) {
            $this->addError($fields[$refusal->field ?? 'members'] ?? 'groupPicked', $refusal->getMessage());

            return;
        }

        $this->picking = false;
        $this->resetGroupForm();
        $this->open = $group->id;
        $this->toast(__('Group “:name” made.', ['name' => (string) $group->title]));
        $this->dispatch('chat-start', id: $group->id);
    }

    // ---------------------------------------------------------- Group info

    public function showGroup(int $id): void
    {
        try {
            app(GroupService::class)->details($this->me(), $id);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->groupId = $id;
        $this->adding = false;
        $this->renaming = false;
        $this->addPicked = [];
        $this->resetErrorBag();
    }

    public function closeGroup(): void
    {
        $this->groupId = null;
        $this->adding = false;
        $this->renaming = false;
    }

    /** Message (beside a person in Group info): their one-to-one chat opens in place of the drawer. */
    public function messageMember(int $userId): void
    {
        if ($this->startChat($userId)) {
            $this->closeGroup();
        }
    }

    public function startAdding(): void
    {
        $this->adding = true;
        $this->addPicked = [];
        $this->addSearch = '';
        $this->addRole = '';
    }

    public function stopAdding(): void
    {
        $this->adding = false;
        $this->addPicked = [];
    }

    public function toggleAdd(int $userId): void
    {
        $this->addPicked = self::toggle($this->addPicked, $userId);
    }

    public function addPeople(): void
    {
        $this->groupChange(function (GroupService $groups, User $me, int $id) {
            $added = $groups->addMembers($me, $id, $this->addPicked);
            $this->adding = false;
            $this->addPicked = [];

            return trans_choice('{1}1 person added.|[2,*]:count people added.', count($added), ['count' => count($added)]);
        });
    }

    public function removePerson(int $userId): void
    {
        $this->groupChange(function (GroupService $groups, User $me, int $id) use ($userId) {
            $groups->removeMember($me, $id, $userId);

            return __(':name removed from the group.', ['name' => app(ChatPeople::class)->get($userId)['name']]);
        });
    }

    public function makeAdmin(int $userId): void
    {
        $this->groupChange(function (GroupService $groups, User $me, int $id) use ($userId) {
            $groups->makeAdmin($me, $id, $userId);

            return __(':name is now an admin.', ['name' => app(ChatPeople::class)->get($userId)['name']]);
        });
    }

    public function removeAdmin(int $userId): void
    {
        $this->groupChange(function (GroupService $groups, User $me, int $id) use ($userId) {
            $groups->removeAdmin($me, $id, $userId);

            return __(':name is no longer an admin.', ['name' => app(ChatPeople::class)->get($userId)['name']]);
        });
    }

    public function startRename(): void
    {
        $details = $this->groupId !== null ? app(GroupService::class)->details($this->me(), $this->groupId) : null;
        $this->renameTo = (string) ($details['title'] ?? '');
        $this->renaming = true;
        $this->resetErrorBag('renameTo');
    }

    public function cancelRename(): void
    {
        $this->renaming = false;
        $this->resetErrorBag('renameTo');
    }

    public function saveRename(): void
    {
        $this->validate(
            ['renameTo' => ChatGroupRequest::rulesFor(false)['title']],
            ['renameTo.required' => __('Give the group a name.'), 'renameTo.max' => __('A group name can be at most :max characters long.', ['max' => GroupService::MAX_TITLE])],
        );

        $this->groupChange(function (GroupService $groups, User $me, int $id) {
            $groups->rename($me, $id, $this->renameTo);
            $this->renaming = false;

            return __('Group name changed.');
        }, 'renameTo');
    }

    /** A photo is used the moment it is chosen. */
    public function updatedNewGroupPhoto(): void
    {
        if ($this->newGroupPhoto === null) {
            return;
        }

        try {
            $this->validateOnly('newGroupPhoto', ['newGroupPhoto' => ['image', 'mimes:jpg,jpeg,png,webp']], [
                'newGroupPhoto.image' => __('A group photo must be a picture — JPG, PNG or WebP.'),
                'newGroupPhoto.mimes' => __('A group photo must be a picture — JPG, PNG or WebP.'),
            ]);
        } catch (ValidationException $invalid) {
            $this->newGroupPhoto = null;

            throw $invalid;
        }

        $photo = $this->newGroupPhoto;

        $this->groupChange(function (GroupService $groups, User $me, int $id) use ($photo) {
            $groups->changePhoto($me, $id, $photo);

            return __('Group photo changed.');
        }, 'newGroupPhoto');

        $this->newGroupPhoto = null;
    }

    public function removeGroupPhoto(): void
    {
        $this->groupChange(function (GroupService $groups, User $me, int $id) {
            $groups->changePhoto($me, $id, null);

            return __('Group photo removed.');
        });
    }

    public function setAdminsOnly(bool $on): void
    {
        $this->groupChange(function (GroupService $groups, User $me, int $id) use ($on) {
            $groups->setOnlyAdminsSend($me, $id, $on);

            return $on ? __('Now only admins can send messages in this group.') : __('Now everyone can send messages in this group.');
        });
    }

    /** Leave a group - from Group info, or the chat's own menu ($id). */
    public function leaveGroup(?int $id = null): void
    {
        $id ??= $this->groupId;

        if ($id === null) {
            return;
        }

        try {
            $heir = app(GroupService::class)->leave($this->me(), $id);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->groupId = null;
        $this->toast($heir !== null
            ? __('You left the group. :name is now its admin.', ['name' => app(ChatPeople::class)->get($heir)['name']])
            : __('You left the group.'));
        $this->dispatch('chat-changed', id: $id);
    }

    /**
     * What the group drawers show.
     *
     * @return array{group: ?array<string, mixed>, addable: ?array<string, mixed>, picked: list<array{user_id: int, name: string}>}
     */
    protected function groupViewData(User $me): array
    {
        $groups = app(GroupService::class);
        $group = null;

        if ($this->groupId !== null) {
            try {
                $group = $groups->details($me, $this->groupId);
            } catch (DomainRefusal) {
                $this->groupId = null;
            }
        }

        $addable = null;

        if ($group !== null && $this->adding && $group['me']['admin']) {
            $addable = $groups->candidates($me, (int) $this->groupId, $this->addSearch, $this->addRole);
        }

        $people = app(ChatPeople::class);
        $people->load($this->picking ? $this->groupPicked : $this->addPicked);
        $chosen = $this->picking ? $this->groupPicked : $this->addPicked;

        return [
            'group' => $group,
            'addable' => $addable,
            'picked' => array_map(fn (int $id) => ['user_id' => $id, 'name' => $people->get($id)['name']], $chosen),
        ];
    }

    /**
     * One change to the open group: says what happened, or why not (beside
     * $field when given, else as a toast), and tells the page to poll.
     *
     * @param  callable(GroupService, User, int): string  $change
     */
    private function groupChange(callable $change, ?string $field = null): void
    {
        $id = $this->groupId;

        if ($id === null) {
            return;
        }

        try {
            $said = $change(app(GroupService::class), $this->me(), $id);
        } catch (DomainRefusal $refusal) {
            $field !== null ? $this->addError($field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast($said);
        $this->dispatch('chat-changed', id: $id);
    }

    private function resetGroupForm(): void
    {
        $this->groupPicked = [];
        $this->groupTitle = '';
        $this->groupAdminsOnly = false;
        $this->groupPhoto = null;
        $this->resetErrorBag();
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function toggle(array $ids, int $id): array
    {
        $ids = array_map('intval', $ids);

        return in_array($id, $ids, true)
            ? array_values(array_diff($ids, [$id]))
            : [...$ids, $id];
    }
}
