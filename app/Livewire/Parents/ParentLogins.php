<?php

namespace App\Livewire\Parents;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Guardian;
use App\Services\GuardianLoginService;
use App\Services\LoginExportService;
use App\Services\ParentLoginBulkService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Auth\DefaultPassword;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Parents -> Parent logins: every father's and mother's login on one page,
 * and one change made to many at once. The parents' twin of
 * Staff\StaffLogins. Thin (ADR-002) - the list and every change are
 * ParentLoginBulkService's; one family's logins in detail are still
 * Parents\LoginAccess, linked from each row.
 *
 * Ticking: the boxes on this page, or every parent the filters leave
 * ($allMatching) - held as a flag, not as thousands of ids. A filter change
 * clears the ticks, so nobody changes a parent they can no longer see.
 */
class ParentLogins extends Component
{
    use InteractsWithToasts, WithPagination;

    /** The filters that, when changed, start the list again from page one. */
    private const FILTERS = ['search', 'class', 'section', 'relationship', 'status'];

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** A code of the 'relationship' list (FATHER, MOTHER, ...), or ''. */
    #[Url]
    public string $relationship = '';

    /** '' | none | on | off | first */
    #[Url]
    public string $status = '';

    #[Url]
    public int $perPage = 25;

    /** @var list<int|string> ticked guardian ids on the pages seen */
    public array $selected = [];

    /** Every parent the filters leave is ticked. */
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
        abort_unless(Gate::allows('parents.logins'), 403);

        if (! in_array($this->status, ParentLoginBulkService::STATUSES, true)) {
            $this->status = '';
        }

        if ($this->relationship !== '' && ! array_key_exists($this->relationship, $this->relationshipOptions())) {
            $this->relationship = '';
        }

        // A class or section in the address bar that this person does not
        // teach is dropped, not obeyed.
        if ($this->class && ! array_key_exists($this->class, $this->classOptions())) {
            $this->class = null;
        }

        if ($this->section && ! array_key_exists($this->section, $this->sectionOptions())) {
            $this->section = null;
        }

        $this->perPage = in_array($this->perPage, [25, 50, 100], true) ? $this->perPage : 25;
    }

    public function updated(string $property): void
    {
        if (in_array($property, [...self::FILTERS, 'perPage'], true)) {
            $this->resetPage();
            $this->clearSelection();
        }
    }

    /** A new class brings its own sections: the old choice is cleared. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function clearFilters(): void
    {
        $this->reset(self::FILTERS);
        $this->resetPage();
        $this->clearSelection();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->class !== null || $this->section !== null
            || $this->relationship !== '' || $this->status !== '';
    }

    /**
     * The heading's tick box: tick every parent on this page, or untick them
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

    /** Open the confirm dialog for an action on the ticked parents. */
    public function ask(string $action): void
    {
        if (! in_array($action, ParentLoginBulkService::ACTIONS, true)) {
            return;
        }

        if ($this->chosenCount() === 0) {
            $this->toastError(__('Select at least one parent first.'));

            return;
        }

        $this->confirming = $action;
    }

    public function cancel(): void
    {
        $this->confirming = null;
    }

    #[Can('parents.logins')]
    public function run(ParentLoginBulkService $bulk): void
    {
        $action = $this->confirming;
        $this->confirming = null;

        if ($action === null || ! in_array($action, ParentLoginBulkService::ACTIONS, true)) {
            return;
        }

        $user = auth()->user();
        $outcome = $bulk->apply($action, $bulk->targets($this->filters(), $this->chosenIds(), $user), $user);

        $this->result = ['action' => $action] + $outcome;
        $this->clearSelection();

        $message = $this->summary($action, $outcome['done'], $outcome['skipped'], $outcome['skips']);
        $outcome['done'] === 0 && $outcome['skipped'] > 0 ? $this->toastError($message) : $this->toast($message);
    }

    /** Every parent the filters leave, as a workbook (LoginExportService) - not only the ticked ones. */
    #[Can('parents.logins')]
    public function export(ParentLoginBulkService $bulk, LoginExportService $export): StreamedResponse
    {
        $user = auth()->user();

        return $export->downloadParents($bulk->query($this->filters(), $user), $user, 'parent-logins-'.now()->format('Y-m-d').'.xlsx');
    }

    public function closeResult(): void
    {
        $this->result = null;
    }

    /**
     * "12 turned off. 2 skipped: Subodh Das - no email; ..."
     *
     * @param  list<array{name: string, code: string, reason: string}>  $skips
     */
    private function summary(string $action, int $done, int $skipped, array $skips): string
    {
        $doneText = match ($action) {
            ParentLoginBulkService::TURN_ON => trans_choice('{0}No login turned on.|{1}1 login turned on.|[2,*]:count logins turned on.', $done, ['count' => $done]),
            ParentLoginBulkService::TURN_OFF => trans_choice('{0}No login turned off.|{1}1 login turned off.|[2,*]:count logins turned off.', $done, ['count' => $done]),
            ParentLoginBulkService::MAKE => trans_choice('{0}No login made.|{1}1 login made.|[2,*]:count logins made.', $done, ['count' => $done]),
            default => trans_choice('{0}No password reset.|{1}1 password reset.|[2,*]:count passwords reset.', $done, ['count' => $done]),
        };

        if ($skipped === 0) {
            return $doneText;
        }

        $named = collect($skips)->take(3)->map(fn (array $s) => $s['name'].' - '.mb_lcfirst(rtrim($s['reason'], '.')))->implode('; ');
        $more = $skipped > 3 ? ' '.__('and :count more.', ['count' => $skipped - 3]) : '.';

        return $doneText.' '.__(':count skipped: :names', ['count' => $skipped, 'names' => $named]).$more;
    }

    /** @return array{search: string, class: ?int, section: ?int, relationship: string, status: string} */
    private function filters(): array
    {
        return [
            'search' => $this->search,
            'class' => $this->class,
            'section' => $this->section,
            'relationship' => $this->relationship,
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

        return app(ParentLoginBulkService::class)->targets($this->filters(), $ids, auth()->user())->count();
    }

    /**
     * The classes this person may pick: every one, or for a teacher those
     * they teach (TeachingScope).
     *
     * @return array<int, string>
     */
    private function classOptions(): array
    {
        return app(ClassSectionOptions::class)->classes(auth()->user());
    }

    /**
     * The sections the chosen class runs - for a teacher, only those they teach.
     *
     * @return array<int, string>
     */
    private function sectionOptions(): array
    {
        return app(ClassSectionOptions::class)->sections($this->class, auth()->user());
    }

    /** @return array<string, string> code => label, from the school's own list */
    private function relationshipOptions(): array
    {
        return app(LookupCatalogue::class)->options('relationship');
    }

    #[Layout('components.layouts.app')]
    public function render(ParentLoginBulkService $bulk, GuardianLoginService $logins, TeachingScope $scope): View
    {
        $user = auth()->user();

        $parents = $bulk->query($this->filters(), $user)
            ->with([
                'user.role',
                // Only the children this person may see, with their class.
                'family.students' => fn ($q) => $scope->onStudents($q, $user)
                    ->whereHas('enrollments', fn ($e) => $e->where('academic_session_id', app(SchoolContext::class)->sessionId()))
                    ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])
                    ->orderBy('id'),
            ])
            ->paginate($this->perPage);

        $userIds = $parents->getCollection()->pluck('user_id')->filter()->map(fn ($id) => (int) $id)->values()->all();

        // Why a parent with no login has none - "needs an email" - so the
        // office knows what to fix before pressing "Make logins".
        $noLoginReasons = $parents->getCollection()
            ->filter(fn (Guardian $parent) => $parent->user_id === null)
            ->mapWithKeys(fn (Guardian $parent) => [$parent->id => $logins->whyNoDefaultLogin($parent)])
            ->all();

        return view('livewire.parents.parent-logins', [
            'parents' => $parents,
            'lastSeen' => $bulk->lastSeen($userIds),
            'noLoginReasons' => $noLoginReasons,
            'classes' => $this->classOptions(),
            'sections' => $this->sectionOptions(),
            'relationships' => $this->relationshipOptions(),
            'statuses' => [
                'none' => __('No login'),
                'on' => __('On'),
                'off' => __('Off'),
                'first' => __('Has not chosen own password yet'),
            ],
            'chosen' => $this->confirming !== null || $this->allMatching || $this->selected !== [] ? $this->chosenCount() : 0,
            'defaultPassword' => DefaultPassword::value(),
            'guide' => $this->guideSteps(),
            'confirmGuide' => $this->confirming !== null ? $this->confirmGuideSteps() : [],
        ]);
    }

    /**
     * The "Show me how" walk-through. The tick column and the row buttons are
     * only on screen with a parent on the list, the action buttons only once
     * somebody is ticked, the result only after an action; their balloons are
     * skipped otherwise.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'target' => '[data-guide="filters"]',
                'title' => __('Find parents'),
                'body' => __('Search for a name, mobile or Parent ID, or pick a Class and then a Section. Set Login to No login to see who has none yet. Clear filters shows everyone again.'),
            ],
            [
                'target' => '[data-guide="tick"]',
                'title' => __('Change many at once'),
                'body' => __('Select the parents you want. Buttons then show up to Turn login on, Turn login off, Make logins or Reset password for all of them. Each one asks you first.'),
            ],
            [
                'target' => '[data-guide="bulk-bar"]',
                'title' => __('What each button does'),
                'body' => __('Turn login on lets them sign in again. Turn login off signs them out at once. Make logins gives a login to those who have none. Reset password sets the password to :password. Unselect all clears what you selected.', ['password' => DefaultPassword::value()]),
            ],
            [
                'target' => '[data-guide="result"]',
                'title' => __('What was done'),
                'body' => __('After an action, this note says how many parents were changed, and who was skipped and why. Close hides it.'),
            ],
            [
                'target' => '[data-guide="row-open"]',
                'title' => __('One parent at a time'),
                'body' => __('Press Open to see one parent\'s login. Press Give login if they do not have one yet.'),
            ],
            [
                'target' => '[data-guide="export"]',
                'title' => __('Get the list in Excel'),
                'body' => __('Export to Excel saves everyone in this list, selected or not, with how they sign in.'),
            ],
            [
                'target' => '[data-guide="back"]',
                'title' => __('Back to parents'),
                'body' => __('Back to parents opens the list of families again.'),
            ],
        ];
    }

    /**
     * The walk-through of the box that asks before a bulk action runs.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function confirmGuideSteps(): array
    {
        return [
            [
                'title' => __('Read what will happen'),
                'body' => __('The box says how many parents this changes and what happens to them. Nothing is done yet.'),
            ],
            [
                'title' => __('Do it, or cancel'),
                'body' => __('Press the coloured button to do it for everyone selected. Cancel closes the box and changes nothing.'),
            ],
            [
                'title' => __('After it is done'),
                'body' => __('A note at the top of the list says how many were done. Parents who could not be changed are skipped and listed with the reason.'),
            ],
        ];
    }
}
