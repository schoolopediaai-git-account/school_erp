<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeGroup;
use App\Models\FeeHead;
use App\Services\FeeGroupService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Fee setup → Assign to students → "Groups given by ticks" (owner,
 * 2026-10-13).
 *
 * A fee group with no class - "BUS ROUTE 1", "HOSTEL" - is given to students
 * by ticking them above, not by class. This is where such a group is made,
 * named, filled with heads at its own amounts, and deleted; it used to be
 * step 3 of the old wizard. A group linked to classes belongs to the class
 * fee chart and is not listed here.
 *
 * Every change is saved as it is made, through FeeGroupService; the list of
 * groups above ("1 · Pick a fees group") is told to read itself again.
 */
class TickGroups extends Component
{
    use InteractsWithToasts;

    /** The name of a group being started. */
    public string $newGroupName = '';

    /** @var array<int|string, array{head?: string, amount?: string}> a head being added to a group, by group */
    public array $adding = [];

    /** The group whose Delete is waiting on a yes. */
    #[Locked]
    public ?int $confirmingGroupDelete = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);
    }

    /** Start a group - "BUS ROUTE 1". Its heads are added one by one. */
    #[Can('fees.setup:add')]
    public function addGroup(): void
    {
        if ($this->closed()) {
            return;
        }

        $this->newGroupName = trim($this->newGroupName);

        $this->validate(
            ['newGroupName' => ['required', 'string', 'max:80']],
            attributes: ['newGroupName' => __('group name')],
        );

        try {
            $group = app(FeeGroupService::class)->saveGroup(['name' => $this->newGroupName]);
        } catch (DomainRefusal $refusal) {
            $this->addError('newGroupName', $refusal->getMessage());

            return;
        }

        $this->newGroupName = '';
        $this->changed();
        $this->toast(__('Group “:name” added. Now add its heads.', ['name' => $group->name]));
    }

    /** Rename a group straight from its card - on blur, in the background. */
    #[Can('fees.setup:edit')]
    public function renameGroup(int $id, string $name): void
    {
        $group = $this->group($id);

        if ($group === null || $this->closed()) {
            return;
        }

        $this->resetErrorBag("groupName.{$id}");
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 80) {
            $this->addError("groupName.{$id}", $name === ''
                ? __('A group needs a name.')
                : __('A group name can be at most 80 characters.'));

            return;
        }

        if ($name === $group->name) {
            return;
        }

        try {
            app(FeeGroupService::class)->saveGroup(['name' => $name], $group);
        } catch (DomainRefusal $refusal) {
            $this->addError("groupName.{$id}", $refusal->getMessage());

            return;
        }

        $this->changed();
    }

    /**
     * Put a head in a group at the amount typed beside it - or at the head's
     * own amount when the box is left empty and the head has one.
     */
    #[Can('fees.setup:edit')]
    public function addGroupHead(int $groupId): void
    {
        $group = $this->group($groupId);
        $headId = (string) ($this->adding[$groupId]['head'] ?? '');
        $amount = trim((string) ($this->adding[$groupId]['amount'] ?? ''));

        if ($group === null || $this->closed()) {
            return;
        }

        $this->resetErrorBag("adding.{$groupId}.head");

        if (! ctype_digit($headId)) {
            $this->addError("adding.{$groupId}.head", __('Choose a head to add.'));

            return;
        }

        try {
            $done = app(FeeGroupService::class)->setGroupHead($group, (int) $headId, $amount === '' ? null : $amount);
        } catch (DomainRefusal $refusal) {
            $this->addError("adding.{$groupId}.head", $refusal->getMessage());

            return;
        }

        $this->reportSpread($done);

        unset($this->adding[$groupId]);
        $this->changed();
    }

    /** Set what a head costs inside one group, straight from the card. */
    #[Can('fees.setup:edit')]
    public function setGroupHeadAmount(int $groupId, int $headId, string $typed): void
    {
        $group = $this->group($groupId);

        if ($group === null || $this->closed()) {
            return;
        }

        $this->resetErrorBag("groupAmount.{$groupId}.{$headId}");

        // An emptied box is not "no charge": a head the group does not charge
        // comes out with its ×, so the empty box is said, not ignored.
        if (trim($typed) === '') {
            $this->addError("groupAmount.{$groupId}.{$headId}", __('Type an amount above ₹0, or take the head out of this group.'));

            return;
        }

        try {
            $done = app(FeeGroupService::class)->setGroupHead($group, $headId, $typed);
        } catch (DomainRefusal $refusal) {
            $this->addError("groupAmount.{$groupId}.{$headId}", $refusal->getMessage());

            return;
        }

        $this->reportSpread($done);

        $this->changed();
    }

    #[Can('fees.setup:edit')]
    public function removeGroupHead(int $groupId, int $headId): void
    {
        $group = $this->group($groupId);

        if ($group === null || $this->closed()) {
            return;
        }

        try {
            $done = app(FeeGroupService::class)->removeGroupHead($group, $headId);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->reportSpread($done);
        $this->changed();
    }

    /**
     * What a group's change did to the students who already have it (owner,
     * 2026-11-18: FeeGroupService::spreadHeadChange): bills changed, and bills
     * kept because money was taken on that fee.
     *
     * @param  array{changed: int, kept: int, refused: list<array{student: string, reason: string}>}|null  $done
     */
    private function reportSpread(?array $done): void
    {
        if ($done === null || $done['changed'] + $done['kept'] + count($done['refused']) === 0) {
            return;
        }

        $said = trim(
            trans_choice('{0}|{1}The bill of 1 student who has this group changed.|[2,*]The bills of :count students who have this group changed.', $done['changed'], ['count' => $done['changed']]).' '
            .trans_choice('{0}|{1}1 student who already paid that fee kept their bill.|[2,*]:count students who already paid that fee kept their bill.', $done['kept'], ['count' => $done['kept']]),
        );

        if ($said !== '') {
            $this->toast($said);
        }

        if ($done['refused'] !== []) {
            $first = $done['refused'][0];
            $this->toastError(trans_choice('{1}1 student could not be changed: :who - :why|[2,*]:count students could not be changed, for example :who - :why', count($done['refused']), [
                'count' => count($done['refused']), 'who' => $first['student'], 'why' => $first['reason'],
            ]));
        }
    }

    /** The first press on Delete: ask, naming what happens. */
    #[Can('fees.setup:delete')]
    public function askDeleteGroup(int $id): void
    {
        $this->confirmingGroupDelete = $this->group($id)?->id;
    }

    public function cancelDeleteGroup(): void
    {
        $this->confirmingGroupDelete = null;
    }

    /**
     * Delete the group asked about. Never given to anybody, it goes; given to
     * students, it is retired - their bills stand and it is offered no more.
     */
    #[Can('fees.setup:delete')]
    public function deleteGroup(): void
    {
        $group = $this->confirmingGroupDelete === null ? null : $this->group($this->confirmingGroupDelete);
        $this->confirmingGroupDelete = null;

        if ($group === null || $this->closed()) {
            return;
        }

        try {
            app(FeeGroupService::class)->deleteGroup($group);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->changed();

        // Given to somebody in any session, the service retires it instead.
        FeeGroup::query()->whereKey($group->id)->exists()
            ? $this->toast(__('Group “:name” retired. Fees already given stand.', ['name' => $group->name]))
            : $this->toast(__('Group “:name” deleted.', ['name' => $group->name]));
    }

    public function render()
    {
        $session = app(SchoolContext::class)->session();
        $groups = app(FeeGroupService::class)->groups()->filter(fn (array $g) => $g['classes'] === [])->values();

        return view('livewire.fees.tick-groups', [
            'groups' => $groups,
            'heads' => FeeHead::query()->where('is_active', true)->chargeable()->with('plan')->orderBy('sort_order')->orderBy('id')->get(),
            'confirmingGroup' => $this->confirmingGroupDelete === null ? null : $groups->firstWhere('id', $this->confirmingGroupDelete),
            'readOnly' => $session === null || $session->isClosed(),
            'canEdit' => Gate::allows('fees.setup:edit'),
            'canAdd' => Gate::allows('fees.setup:add'),
            'canDelete' => Gate::allows('fees.setup:delete'),
        ]);
    }

    /** Only a group given by ticks - one linked to classes is the chart's. */
    private function group(int $id): ?FeeGroup
    {
        return FeeGroup::query()->active()->whereDoesntHave('classes')->find($id);
    }

    private function closed(): bool
    {
        $session = app(SchoolContext::class)->session();

        if ($session !== null && ! $session->isClosed()) {
            return false;
        }

        $this->toastError(__('This session is closed, so its fees cannot change.'));

        return true;
    }

    /** "1 · Pick a fees group" above reads its groups again. */
    private function changed(): void
    {
        $this->dispatch('fee-groups-changed');
    }
}
