<?php

namespace App\Livewire\Staff;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Role;
use App\Models\Staff;
use App\Services\LoginExportService;
use App\Services\StaffLoginBulkService;
use App\Services\StaffLoginService;
use App\Support\Auth\DefaultPassword;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff -> Staff logins: every member of staff's login on one page, and one
 * change made to many at once. Thin (ADR-002) - the list and every change are
 * StaffLoginBulkService's; one person's login in detail is still
 * Staff\LoginAccess, linked from each row.
 *
 * Ticking: the boxes on this page, or every person the filters leave
 * ($allMatching) - held as a flag, not as thousands of ids, so a big school's
 * page stays light. A filter change clears the ticks, so nobody changes a
 * person they can no longer see.
 */
class StaffLogins extends Component
{
    use InteractsWithToasts, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $department = '';

    #[Url]
    public string $role = '';

    /** '' | none | on | off | first */
    #[Url]
    public string $status = '';

    #[Url]
    public int $perPage = 25;

    /** @var list<int|string> ticked staff ids on the pages seen */
    public array $selected = [];

    /** Every person the filters leave is ticked. */
    public bool $allMatching = false;

    /** The action waiting in the confirm dialog: on | off | make | reset. */
    public ?string $confirming = null;

    /**
     * What the last action did, for the panel under the bar.
     *
     * @var array{action: string, done: int, skipped: int, skips: list<array{name: string, code: string, reason: string}>}|null
     */
    public ?array $result = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('staff.logins'), 403);

        if (! in_array($this->status, StaffLoginBulkService::STATUSES, true)) {
            $this->status = '';
        }

        $this->perPage = in_array($this->perPage, [25, 50, 100], true) ? $this->perPage : 25;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'department', 'role', 'status', 'perPage'], true)) {
            $this->resetPage();
            $this->clearSelection();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'department', 'role', 'status']);
        $this->resetPage();
        $this->clearSelection();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->department !== '' || $this->role !== '' || $this->status !== '';
    }

    /**
     * The heading's tick box: tick every person on this page, or untick them
     * when they all are.
     *
     * @param  list<int|string>  $ids
     */
    public function togglePage(array $ids): void
    {
        $this->allMatching = false;
        $ids = array_map('intval', $ids);
        $chosen = array_map('intval', $this->selected);

        $this->selected = array_diff($ids, $chosen) === []
            ? array_values(array_diff($chosen, $ids))
            : array_values(array_unique([...$chosen, ...$ids]));
    }

    public function selectAllMatching(): void
    {
        $this->allMatching = true;
    }

    public function clearSelection(): void
    {
        $this->selected = [];
        $this->allMatching = false;
    }

    /** Open the confirm dialog for an action on the ticked people. */
    public function ask(string $action): void
    {
        if (! in_array($action, StaffLoginBulkService::ACTIONS, true)) {
            return;
        }

        if ($this->chosenCount() === 0) {
            $this->toastError(__('Select at least one person first.'));

            return;
        }

        $this->confirming = $action;
    }

    public function cancel(): void
    {
        $this->confirming = null;
    }

    #[Can('staff.logins')]
    public function run(StaffLoginBulkService $bulk): void
    {
        $action = $this->confirming;
        $this->confirming = null;

        if ($action === null || ! in_array($action, StaffLoginBulkService::ACTIONS, true)) {
            return;
        }

        $outcome = $bulk->apply($action, $bulk->targets($this->filters(), $this->chosenIds()), auth()->user());

        $this->result = ['action' => $action] + $outcome;
        $this->clearSelection();

        $message = $this->summary($action, $outcome['done'], $outcome['skipped'], $outcome['skips']);
        $outcome['done'] === 0 && $outcome['skipped'] > 0 ? $this->toastError($message) : $this->toast($message);
    }

    /** Everybody the filters leave, as a workbook (LoginExportService) - not only the ticked ones. */
    #[Can('staff.logins')]
    public function export(StaffLoginBulkService $bulk, LoginExportService $export): StreamedResponse
    {
        return $export->downloadStaff($bulk->query($this->filters()), 'staff-logins-'.now()->format('Y-m-d').'.xlsx');
    }

    public function closeResult(): void
    {
        $this->result = null;
    }

    /** "12 turned off. 2 skipped: Ravi Kumar - this is your own login; ..." */
    private function summary(string $action, int $done, int $skipped, array $skips): string
    {
        $doneText = match ($action) {
            StaffLoginBulkService::TURN_ON => trans_choice('{0}No login turned on.|{1}1 login turned on.|[2,*]:count logins turned on.', $done, ['count' => $done]),
            StaffLoginBulkService::TURN_OFF => trans_choice('{0}No login turned off.|{1}1 login turned off.|[2,*]:count logins turned off.', $done, ['count' => $done]),
            StaffLoginBulkService::MAKE => trans_choice('{0}No login made.|{1}1 login made.|[2,*]:count logins made.', $done, ['count' => $done]),
            default => trans_choice('{0}No password reset.|{1}1 password reset.|[2,*]:count passwords reset.', $done, ['count' => $done]),
        };

        if ($skipped === 0) {
            return $doneText;
        }

        $named = collect($skips)->take(3)->map(fn (array $s) => $s['name'].' - '.mb_lcfirst(rtrim($s['reason'], '.')))->implode('; ');
        $more = $skipped > 3 ? ' '.__('and :count more.', ['count' => $skipped - 3]) : '.';

        return $doneText.' '.__(':count skipped: :names', ['count' => $skipped, 'names' => $named]).$more;
    }

    /** @return array{search: string, department: string, role: string, status: string} */
    private function filters(): array
    {
        return [
            'search' => $this->search,
            'department' => $this->department,
            'role' => $this->role,
            'status' => $this->status,
        ];
    }

    /** @return list<int>|null the ticked ids, or null for everybody the filters leave */
    private function chosenIds(): ?array
    {
        return $this->allMatching ? null : array_values(array_unique(array_map('intval', $this->selected)));
    }

    public function chosenCount(): int
    {
        $ids = $this->chosenIds();

        if ($ids === []) {
            return 0;
        }

        return app(StaffLoginBulkService::class)->targets($this->filters(), $ids)->count();
    }

    #[Layout('components.layouts.app')]
    public function render(StaffLoginBulkService $bulk, StaffLoginService $logins, LookupCatalogue $catalogue): View
    {
        $people = $bulk->query($this->filters())
            ->with(['photo', 'role', 'user'])
            ->paginate($this->perPage);

        $userIds = $people->getCollection()->pluck('user_id')->filter()->map(fn ($id) => (int) $id)->values()->all();

        // Why somebody with no login has none - "needs an email" - so the
        // office knows what to fix before pressing "Make logins".
        $noLoginReasons = $people->getCollection()
            ->filter(fn (Staff $person) => $person->user_id === null)
            ->mapWithKeys(fn (Staff $person) => [$person->id => $logins->whyNoDefaultLogin($person)])
            ->all();

        return view('livewire.staff.staff-logins', [
            'people' => $people,
            'lastSeen' => $bulk->lastSeen($userIds),
            'noLoginReasons' => $noLoginReasons,
            'departments' => $catalogue->options('department'),
            'roles' => Role::query()->forStaff()->where('code', '!=', 'super_admin')->ordered()->pluck('name', 'id')->all(),
            'statuses' => [
                'none' => __('No login'),
                'on' => __('On'),
                'off' => __('Off'),
                'first' => __('Has not chosen own password yet'),
            ],
            'chosen' => $this->confirming !== null || $this->allMatching || $this->selected !== [] ? $this->chosenCount() : 0,
            'defaultPassword' => DefaultPassword::value(),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The "Show me how" walk-through. The tick column and the row buttons are
     * only on screen with somebody on the list, the action buttons only once
     * somebody is ticked, the result only after an action; their balloons are
     * skipped otherwise. Every button here is staff.logins, which the page
     * itself needs, so no balloon is left out by role.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'target' => '[data-guide="filters"]',
                'title' => __('Find staff'),
                'body' => __('Search for a name, employee code or mobile, or pick a Department or a Role. Set Login to No login to see who has none yet. Clear filters shows everyone again.'),
            ],
            [
                'target' => '[data-guide="tick"]',
                'title' => __('Change many at once'),
                'body' => __('Select the people you want. Buttons then show up to Turn login on, Turn login off, Make logins or Reset password for all of them. Each one asks you first.'),
            ],
            [
                'target' => '[data-guide="bulk-bar"]',
                'title' => __('What each button does'),
                'body' => __('Turn login on lets them sign in again. Turn login off signs them out at once. Make logins gives a login to those who have none. Reset password sets the password to :password. Unselect all clears what you selected.', ['password' => DefaultPassword::value()]),
            ],
            [
                'target' => '[data-guide="result"]',
                'title' => __('What was done'),
                'body' => __('After an action, this note says how many people were changed, and who was skipped and why. Close hides it.'),
            ],
            [
                'target' => '[data-guide="row-open"]',
                'title' => __('One person at a time'),
                'body' => __('Press Open to see one person\'s login. Press Give login if they do not have one yet.'),
            ],
            [
                'target' => '[data-guide="export"]',
                'title' => __('Get the list in Excel'),
                'body' => __('Export to Excel saves everyone in this list, selected or not, with how they sign in.'),
            ],
            [
                'target' => '[data-guide="back"]',
                'title' => __('Back to staff'),
                'body' => __('Back to staff opens the staff list again.'),
            ],
        ];
    }
}
