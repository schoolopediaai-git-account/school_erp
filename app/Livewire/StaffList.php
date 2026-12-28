<?php

namespace App\Livewire;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Lookup;
use App\Models\Staff;
use App\Services\Payroll\SalarySetupService;
use App\Services\StaffExportService;
use App\Services\StaffOrderService;
use App\Services\StaffService;
use App\Support\Access\Abilities;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff directory. Thin (ADR-002): filters, an action, render().
 *
 * Filters live in the URL so back-button, refresh and a shared link all land on
 * the same list somebody was looking at.
 */
class StaffList extends Component
{
    use InteractsWithToasts, WithPagination;

    /**
     * What the directory can be sorted by (sorted()): the school's staff
     * order - department, then designation (Staff -> Staff order) - or a
     * heading's column.
     */
    private const SORTS = ['order', 'code', 'name', 'joined', 'status'];

    #[Url]
    public string $search = '';

    #[Url]
    public string $department = '';

    #[Url]
    public string $status = '';

    /** '' = everyone, 'yes' = teaching, 'no' = non-teaching. */
    #[Url]
    public string $teaching = '';

    #[Url]
    public int $perPage = 15;

    /**
     * What the directory is sorted by, one of SORTS. The staff order first
     * (owner, 2026-12-07); a heading changes it, Staff order brings it back.
     */
    #[Url]
    public string $sort = 'order';

    #[Url]
    public string $dir = 'asc';

    /** The person pending deletion - the dialog has to name them. */
    public ?int $confirmingId = null;

    /**
     * People ticked to be removed together - this page's, or every one the
     * filters leave. Only people who can be removed are ever ticked (not a
     * class or subject teacher this session, StaffService::removalBlocks()).
     * Cleared when a filter changes, so nobody removes a person they can no
     * longer see on the list.
     *
     * @var list<int|string>
     */
    public array $selected = [];

    /** The "Remove selected staff" dialog is open. */
    public bool $removingTicked = false;

    /** The person open in the side panel, in the URL like the filters. */
    #[Url(as: 'person')]
    public ?int $viewingId = null;

    // ------------------------------------------- a person who has left

    /** The person the Staff left box is open for. */
    public ?int $leavingId = null;

    /** A staff_status code that works as Resigned, Retired or Terminated. */
    public string $leftStatus = '';

    /** Y-m-d; today to start with. */
    public string $leftOn = '';

    public string $leftReason = '';

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function updated(string $property): void
    {
        // Any filter change starts the list again, or page 4 of a 2-page
        // result shows an empty screen that looks like a bug.
        if (in_array($property, ['search', 'department', 'status', 'teaching', 'perPage'], true)) {
            $this->resetPage();
            $this->selected = [];
        }
    }

    /**
     * A heading clicked: sort by it, or turn the direction round when it is
     * already the one in use.
     */
    public function sortOn(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    /** Back to the school's staff order after a heading was pressed. */
    public function sortByOrder(): void
    {
        $this->sort = 'order';
        $this->dir = 'asc';
        $this->resetPage();
    }

    public function view(int $id): void
    {
        $this->viewingId = $id;
    }

    public function closeView(): void
    {
        $this->viewingId = null;
    }

    public function confirmDelete(int $id, StaffService $staff): void
    {
        // A class or subject teacher stays until Timetable setup lets them go.
        if (($why = $staff->removalBlocks([$id])[$id] ?? null) !== null) {
            $this->toastError(__('This person cannot be removed: :why. Take them off on Timetable setup first.', ['why' => $why]));

            return;
        }

        // Deleting from inside the panel: the panel goes, the dialog stays.
        $this->viewingId = null;
        $this->confirmingId = $id;
    }

    /**
     * Open the Staff left box (owner, 2026-12-12): how they left - resigned,
     * retired or terminated - the day, and why. Only for somebody still on
     * the roll.
     */
    #[Can('staff.view:edit')]
    public function askLeft(int $id): void
    {
        $person = Staff::query()->find($id);

        if ($person === null || ! in_array($person->status, ['ACTIVE', 'ON_LEAVE'], true)) {
            return;
        }

        $this->viewingId = null;
        $this->leavingId = $person->id;
        $this->leftStatus = '';
        $this->leftOn = today()->toDateString();
        $this->leftReason = '';
        $this->resetValidation();
    }

    public function cancelLeft(): void
    {
        $this->reset(['leavingId', 'leftStatus', 'leftOn', 'leftReason']);
        $this->resetValidation();
    }

    #[Can('staff.view:edit')]
    public function markLeft(StaffService $staff): void
    {
        $person = $this->leavingId ? Staff::query()->find($this->leavingId) : null;

        if ($person === null) {
            $this->cancelLeft();

            return;
        }

        $this->resetValidation();

        try {
            $saved = $staff->markLeft($person, $this->leftStatus, $this->leftOn, $this->leftReason, auth()->user());
        } catch (DomainRefusal $refusal) {
            $refusal->field ? $this->addError($refusal->field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

            return;
        }

        $this->cancelLeft();
        $this->toast($saved->user_id
            ? __(':name is marked :status. Their login is blocked.', ['name' => $saved->fullName(), 'status' => $saved->statusLabel()])
            : __(':name is marked :status.', ['name' => $saved->fullName(), 'status' => $saved->statusLabel()]));
    }

    public function cancelDelete(): void
    {
        $this->confirmingId = null;
        $this->removingTicked = false;
    }

    /**
     * Tick or untick everybody on this page who can be removed: untick when
     * they all are ticked already.
     *
     * @param  list<int|string>  $ids
     */
    public function togglePage(array $ids, StaffService $staff): void
    {
        if (! $this->canRemove()) {
            return;
        }

        $ids = $this->removable(array_map('intval', $ids), $staff);
        $chosen = array_map('intval', $this->selected);

        $this->selected = array_diff($ids, $chosen) === []
            ? array_values(array_diff($chosen, $ids))
            : array_values(array_unique([...$chosen, ...$ids]));
    }

    /** Everybody the filters leave who can be removed, on every page. */
    public function selectAllMatching(StaffService $staff): void
    {
        if ($this->canRemove()) {
            $this->selected = $this->removable($this->filtered()->pluck('staff.id')->map(fn ($id) => (int) $id)->all(), $staff);
        }
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function askRemoveTicked(): void
    {
        if ($this->canRemove() && $this->selected !== []) {
            $this->viewingId = null;
            $this->removingTicked = true;
        }
    }

    /**
     * Remove the person in the dialog, or every ticked one. Each is checked
     * again as it goes (StaffService::delete): somebody made a class teacher
     * since they were ticked stays, and the toast says how many.
     */
    #[Can('staff.view:delete')]
    public function delete(StaffService $staff): void
    {
        if ($this->removingTicked) {
            $removed = 0;
            $refused = [];

            foreach (Staff::query()->whereKey(array_map('intval', $this->selected))->get() as $person) {
                try {
                    $staff->delete($person);
                    $removed++;
                } catch (DomainRefusal $e) {
                    $refused[] = $e->getMessage();
                }
            }

            $this->selected = [];
            $this->removingTicked = false;
            $this->resetPage();

            if ($removed > 0) {
                $this->toast(trans_choice('{1}1 person has been removed from the directory.|[2,*]:count people have been removed from the directory.', $removed, ['count' => $removed]));
            }

            if ($refused !== []) {
                $this->toastError(count($refused) === 1 ? $refused[0] : trans_choice('{1}1 person could not be removed.|[2,*]:count people could not be removed.', count($refused), ['count' => count($refused)]));
            }

            return;
        }

        $person = Staff::findOrFail($this->confirmingId);
        $name = $person->fullName();

        try {
            $staff->delete($person);
        } catch (DomainRefusal $e) {
            $this->confirmingId = null;
            $this->toastError($e->getMessage());

            return;
        }

        $this->confirmingId = null;
        $this->selected = array_values(array_diff(array_map('intval', $this->selected), [$person->id]));
        $this->toast(__(':name has been removed from the directory.', ['name' => $name]));
    }

    /** Whether this person may remove staff: Delete on the Staff directory. */
    public function canRemove(): bool
    {
        return Gate::allows('staff.view:delete');
    }

    /**
     * @param  list<int>  $ids
     * @return list<int> those of them who can be removed
     */
    private function removable(array $ids, StaffService $staff): array
    {
        $blocked = $staff->removalBlocks($ids);

        return array_values(array_filter($ids, fn (int $id) => ! isset($blocked[$id])));
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'department', 'status', 'teaching']);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->department !== '' || $this->status !== '' || $this->teaching !== '';
    }

    /**
     * Everybody the filters leave - every page, not only this one - as an
     * Excel workbook (StaffExportService).
     */
    public function export(StaffExportService $export): StreamedResponse
    {
        abort_unless(Gate::allows('staff.export'), 403);

        return $export->download($this->sorted(), 'staff-'.now()->format('Y-m-d').'.xlsx');
    }

    /** @return Builder<Staff> the directory as the filters leave it */
    private function filtered(): Builder
    {
        $catalogue = app(LookupCatalogue::class);

        return Staff::query()
            ->search($this->search)
            ->when($this->status !== '', fn ($q) => $q->where('status_id', $catalogue->find('staff_status', $this->status)))
            ->when($this->teaching !== '', fn ($q) => $q->where('is_teaching', $this->teaching === 'yes'))
            ->when($this->department !== '', fn ($q) => $q->where(
                'department_id',
                $catalogue->id('department', $this->department),
            ));
    }

    /**
     * The directory in the school's staff order, or the order a heading
     * asks for. The name is surname
     * first, as a staff room reads it, and breaks every other tie, so a page
     * never reshuffles between loads.
     *
     * @return Builder<Staff>
     */
    private function sorted(): Builder
    {
        $query = $this->filtered();
        $dir = $this->dir === 'desc' ? 'desc' : 'asc';

        match (in_array($this->sort, self::SORTS, true) ? $this->sort : 'order') {
            // Department, then designation, in the school's order.
            'order' => app(StaffOrderService::class)->applyTo($query),
            'code' => $query->orderBy('staff.employee_code', $dir),
            'joined' => $query->orderBy('staff.joined_on', $dir),
            // In the order the school keeps its statuses, not A to Z.
            'status' => $query->orderBy(Lookup::query()->select('sort_order')->whereColumn('lookups.id', 'staff.status_id')->limit(1), $dir),
            default => null,
        };

        $nameDir = $this->sort === 'name' ? $dir : 'asc';

        return $query->orderBy('staff.last_name', $nameDir)
            ->orderBy('staff.first_name', $nameDir)
            ->orderBy('staff.id');
    }

    /**
     * The "Show me how" walk-through, in the order a first-time clerk works.
     *
     * Each balloon names a real thing on the page (`data-guide`). A balloon
     * about a button this person is not given is left out, so the guide never
     * talks about something they cannot press; one whose thing is just not on
     * screen now - the headings and the row menu on an empty list - is
     * skipped by the guide.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $canAdd = Gate::allows('staff.view:add');
        $canEdit = Gate::allows('staff.view:edit');
        $canLogins = Abilities::allows(auth()->user(), 'staff.logins');

        // What else the row menu holds for this person, one sentence each.
        $more = array_filter([
            $canLogins ? __('Give login lets the person sign in to the ERP. Login access changes a login they already have.') : null,
            Gate::allows('staff.view:delete') ? __('Remove takes the person off the list after asking you. Their record is kept for payslips and certificates. A class teacher or subject teacher of this session cannot be removed until they are taken off on Timetable setup.') : null,
        ]);

        return array_values(array_filter([
            [
                'target' => '[data-guide="filters"]',
                'title' => __('Find staff'),
                'body' => __('Type a name, employee code or mobile number in Search. Pick a Department, Kind or Status to make the list shorter. Clear filters shows everyone again.'),
            ],
            [
                'target' => '[data-guide="sort"]',
                'title' => __('Sort the list'),
                'body' => __('Staff are listed department by department, then designation by designation, as set on Staff order. Press a heading like Name or Joined to sort by it instead, and again to turn it round. Staff order brings the first order back.'),
            ],
            [
                'target' => '[data-guide="row-actions"]',
                'title' => __('Open a person'),
                'body' => $canEdit
                    ? __('Click a row to see the whole record on the side. Actions has View, and Edit for the full form.')
                    : __('Click a row, or View under Actions, to see the whole record on the side.'),
            ],
            $more !== [] ? [
                'target' => '[data-guide="row-actions"]',
                'title' => __('More in Actions'),
                'body' => implode(' ', $more),
            ] : null,
            $this->canRemove() ? [
                'target' => '[data-guide="tick"]',
                'title' => __('Remove many at once'),
                'body' => __('Select the box beside each person, or the box at the top for the whole page, then press Remove selected staff. A class teacher or subject teacher cannot be selected.'),
            ] : null,
            $canAdd ? [
                'target' => '[data-guide="add-staff"]',
                'title' => __('Add a new person'),
                'body' => __('Press Add staff and fill in the form. The person then shows in this list.'),
            ] : null,
            $canAdd && $canEdit ? [
                'target' => '[data-guide="import"]',
                'title' => __('Add many at once'),
                'body' => __('Import reads an Excel sheet. It adds new staff and changes the ones already here.'),
            ] : null,
            Gate::allows('staff.export') ? [
                'target' => '[data-guide="export"]',
                'title' => __('Get the list in Excel'),
                'body' => __('Export to Excel saves everyone in this list, on every page, as a sheet.'),
            ] : null,
        ]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $catalogue = app(LookupCatalogue::class);

        $people = $this->sorted()
            ->with(['photo', 'role'])
            ->paginate($this->perPage);

        // Salaries are Payroll's: shown only to a payroll.view holder, all of
        // this page's figures in one query.
        $canSeePay = Gate::allows('payroll.view');
        $canRemove = $this->canRemove();
        $staffService = app(StaffService::class);

        return view('livewire.staff-list', [
            'people' => $people,
            'canRemove' => $canRemove,
            // Who on this page cannot be removed, and why - their tick box is
            // off and Remove is not in their menu.
            'blocks' => $canRemove ? $staffService->removalBlocks($people->pluck('id')) : [],
            'tickedPeople' => $this->removingTicked
                ? Staff::query()->whereKey(array_map('intval', $this->selected))->orderBy('last_name')->orderBy('first_name')->get()
                : collect(),
            'canSeePay' => $canSeePay,
            'salaries' => $canSeePay ? app(SalarySetupService::class)->monthlySalaries($people->pluck('id')) : [],
            'canManageLogins' => Abilities::allows(auth()->user(), 'staff.logins'),
            // Setting a salary is the form's Salary step: Edit and payroll.structure both.
            'canSetSalary' => Gate::allows('staff.view:edit') && Gate::allows('payroll.structure'),
            'guide' => $this->guideSteps(),
            'departments' => $catalogue->options('department'),
            'statuses' => $catalogue->options('staff_status'),
            'confirming' => $this->confirmingId ? Staff::find($this->confirmingId) : null,
            'leaving' => $this->leavingId ? Staff::find($this->leavingId) : null,
            'leavingOptions' => $this->leavingId ? $staffService->leavingOptions() : [],
            'viewing' => $this->viewingId
                ? Staff::with(['photo', 'role', 'reportsTo', 'documents'])->find($this->viewingId)
                : null,
        ]);
    }
}
