<?php

namespace App\Livewire\Library;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Library\Library;
use App\Models\Library\LibraryMember;
use App\Models\Staff;
use App\Models\Student;
use App\Services\Library\LibraryMembershipService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\LibraryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Members (LIBRARY_PLAN.md §6; L-12): who may borrow from the library the
 * switcher has chosen.
 *
 * The list shows members only, blocked ones included, with the books they
 * hold (owner, 2026-12-31). With the library's auto_membership on every
 * student of its classes is a member already and the page says so; with it
 * off, "Add member" opens a drawer of the students - or, on the Staff tab,
 * the staff - who are not members yet, to search, select - one, some or all of the filtered list - and add.
 *
 * Staff have a tab of their own when staff borrow here. Block (with a
 * reason, shown at the counter) and unblock go through the app's own
 * dialog. Every action re-reads the library from LibraryScope, so a
 * librarian never touches the other library's members.
 */
class Members extends Component
{
    use InteractsWithToasts, WithPagination;

    public const TAB_STUDENTS = 'students';

    public const TAB_STAFF = 'staff';

    /** The drawer's own page number. */
    private const ADD_PAGE = 'add';

    #[Url]
    public string $tab = self::TAB_STUDENTS;

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** The "Add member" drawer, with its own filters. */
    public bool $adding = false;

    public string $addSearch = '';

    public ?int $addClass = null;

    public ?int $addSection = null;

    /** People selected in the drawer, kept across its pages. @var list<int> */
    public array $selected = [];

    /** The person whose block is being confirmed: "student:12" / "staff:4". */
    public ?string $blocking = null;

    public string $blockReason = '';

    public function mount(): void
    {
        abort_unless(Gate::allows('library.members'), 403);

        if (! in_array($this->tab, [self::TAB_STUDENTS, self::TAB_STAFF], true)) {
            $this->tab = self::TAB_STUDENTS;
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'class', 'section', 'tab'], true)) {
            $this->resetPage();
        }

        // A new filter is a new list: nobody hidden stays selected.
        if (in_array($property, ['addSearch', 'addClass', 'addSection'], true)) {
            $this->resetPage(self::ADD_PAGE);
            $this->selected = [];
        }
    }

    /** A new class always starts with no section chosen. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function updatedAddClass(): void
    {
        $this->addSection = null;
    }

    public function showTab(string $tab): void
    {
        $this->tab = $tab === self::TAB_STAFF ? self::TAB_STAFF : self::TAB_STUDENTS;
        $this->search = '';
        $this->closeAdd();
        $this->resetPage();
    }

    public function openAdd(): void
    {
        $library = $this->library();

        if ($this->denies('library.members:add') || $library === null || ! $this->addsByHand($library)) {
            return;
        }

        // Start from the class already being looked at.
        $this->addClass = $this->class;
        $this->addSection = $this->section;
        $this->addSearch = '';
        $this->selected = [];
        $this->resetPage(self::ADD_PAGE);
        $this->adding = true;
    }

    public function closeAdd(): void
    {
        $this->adding = false;
        $this->selected = [];
    }

    public function toggleSelected(int $id): void
    {
        $this->selected = in_array($id, $this->selected, true)
            ? array_values(array_diff($this->selected, [$id]))
            : [...$this->selected, $id];
    }

    /** Everybody in the filtered list, every page of it - or nobody. */
    public function toggleAll(LibraryMembershipService $membership): void
    {
        $library = $this->library();

        if ($library === null) {
            return;
        }

        $ids = $this->toAdd($library, $membership)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->selected = array_diff($ids, $this->selected) === [] ? [] : $ids;
    }

    /** Make the selected people members. The drawer stays open for more. */
    #[Can('library.members:add')]
    public function addSelected(LibraryMembershipService $membership): void
    {
        $this->add($this->selected, $membership);
    }

    /** One person, from their row's own button. */
    #[Can('library.members:add')]
    public function addOne(int $id, LibraryMembershipService $membership): void
    {
        $this->add([$id], $membership);
    }

    /** @param  list<int>  $ids */
    private function add(array $ids, LibraryMembershipService $membership): void
    {
        $library = $this->library();

        if ($library === null || ! $this->addsByHand($library)) {
            return;
        }

        if ($ids === []) {
            $this->toastInfo(__('First select who to add.'));

            return;
        }

        $isStaff = $this->tab === self::TAB_STAFF;
        // Only people this library may add, whatever ids were sent.
        $people = $isStaff
            ? $membership->staffToAdd($library)->whereKey($ids)->get()
            : $membership->studentsToAdd($library)->whereKey($ids)->with('currentEnrollment')->get();

        try {
            $made = $isStaff ? $membership->enrolStaff($library, $people) : $membership->enrol($library, $people);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->selected = array_values(array_diff($this->selected, $ids));
        $this->resetPage(self::ADD_PAGE);

        match (true) {
            $made === 1 && count($ids) === 1 => $this->toast(__(':name is now a member of :library.', ['name' => $people->first()->fullName(), 'library' => $library->name])),
            $made > 0 && $isStaff => $this->toast(trans_choice('{1}1 staff member is now a member of :library.|[2,*]:count staff are now members of :library.', $made, ['count' => $made, 'library' => $library->name])),
            $made > 0 => $this->toast(trans_choice('{1}1 student is now a member of :library.|[2,*]:count students are now members of :library.', $made, ['count' => $made, 'library' => $library->name])),
            default => $this->toastInfo(__('They are already members.')),
        };
    }

    /** Whether the tab on show has people to add: no where they are members by themselves. */
    private function addsByHand(Library $library): bool
    {
        return ! $library->auto_membership && ($this->tab !== self::TAB_STAFF || $library->staff_allowed);
    }

    /**
     * The drawer's filtered list: the tab's people who are not members yet.
     *
     * @return Builder<Student>|Builder<Staff>
     */
    private function toAdd(Library $library, LibraryMembershipService $membership): Builder
    {
        return $this->tab === self::TAB_STAFF
            ? $membership->staffToAdd($library, $this->addSearch)
            : $membership->studentsToAdd($library, $this->addClass, $this->addSection, $this->addSearch);
    }

    public function confirmBlock(string $who): void
    {
        if ($this->denies('library.members:edit')) {
            return;
        }

        $this->blocking = $this->person($who) ? $who : null;
        $this->blockReason = '';
        $this->resetValidation();
    }

    public function cancelBlock(): void
    {
        $this->blocking = null;
        $this->blockReason = '';
        $this->resetValidation();
    }

    #[Can('library.members:edit')]
    public function block(LibraryMembershipService $membership): void
    {
        $library = $this->library();
        $person = $this->blocking ? $this->person($this->blocking) : null;

        if ($library === null || $person === null) {
            $this->cancelBlock();

            return;
        }

        $this->validate(
            ['blockReason' => ['required', 'string', 'max:255']],
            ['blockReason.required' => __('Write the reason. It is shown at the Counter.')],
        );

        try {
            $member = $membership->memberFor($library, $person);
            $membership->block($member, $this->blockReason);
        } catch (DomainRefusal $refusal) {
            $this->addError('blockReason', $refusal->getMessage());

            return;
        }

        $this->cancelBlock();
        $this->toast(__(':name is stopped from taking books. The Counter will not give them any book.', ['name' => $person->fullName()]));
    }

    #[Can('library.members:edit')]
    public function unblock(int $memberId, LibraryMembershipService $membership): void
    {
        $library = $this->library();
        $member = $library ? LibraryMember::query()->where('library_id', $library->id)->find($memberId) : null;

        if ($member === null) {
            return;
        }

        $membership->unblock($member);
        $this->toast(__(':name can take books again.', ['name' => $member->name()]));
    }

    #[Layout('components.layouts.app')]
    public function render(LibraryMembershipService $membership)
    {
        $library = $this->library();
        $staffTab = $library !== null && ($library->staff_allowed || $library->members()->whereNotNull('staff_id')->exists());

        if (! $staffTab && $this->tab === self::TAB_STAFF) {
            $this->tab = self::TAB_STUDENTS;
        }

        $people = null;
        $standings = [];
        $toAdd = null;

        if ($library !== null) {
            $people = $this->tab === self::TAB_STAFF
                ? $membership->staffMembers($library, $this->search)->with('photo')->paginate(20)
                : $membership->studentMembers($library, $this->class, $this->section, $this->search)
                    ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'photo'])
                    ->paginate(20);

            $standings = $membership->standings($library, $people->getCollection());

            if ($this->adding) {
                $toAdd = $this->toAdd($library, $membership)
                    ->with($this->tab === self::TAB_STAFF ? ['photo'] : ['currentEnrollment.schoolClass', 'currentEnrollment.section', 'photo', 'father'])
                    ->paginate(20, pageName: self::ADD_PAGE);
            }
        }

        return view('livewire.library.members', [
            'library' => $library,
            'staffTab' => $staffTab,
            'canAdd' => $library !== null && $this->addsByHand($library) && Gate::allows('library.members:add'),
            'people' => $people,
            'standings' => $standings,
            'toAdd' => $toAdd,
            'addSections' => $this->sectionOptions($this->addClass),
            'classes' => $library ? $this->classOptions($library) : [],
            'sections' => $this->sectionOptions($this->class),
            'blockingPerson' => $this->blocking ? $this->person($this->blocking) : null,
        ]);
    }

    private function library(): ?Library
    {
        return app(LibraryScope::class)->current();
    }

    /** A student or member of staff this library lists, from "student:12". */
    private function person(string $who): Student|Staff|null
    {
        $library = $this->library();

        if ($library === null || ! str_contains($who, ':')) {
            return null;
        }

        [$type, $id] = explode(':', $who, 2);
        $membership = app(LibraryMembershipService::class);

        return match ($type) {
            'student' => $membership->studentRoster($library)->find((int) $id),
            'staff' => $membership->staffRoster($library)->find((int) $id),
            default => null,
        };
    }

    /** @return array<int, string> the classes this library serves, in school order */
    private function classOptions(Library $library): array
    {
        return array_intersect_key(
            app(ClassSectionOptions::class)->classes(),
            array_flip($library->classes()->pluck('school_classes.id')->all()),
        );
    }

    /** @return array<int, string> the sections the chosen class runs */
    private function sectionOptions(?int $class): array
    {
        $library = $this->library();

        if (! $class || $library === null || ! $library->classes()->whereKey($class)->exists()) {
            return [];
        }

        return app(ClassSectionOptions::class)->sections($class);
    }
}
