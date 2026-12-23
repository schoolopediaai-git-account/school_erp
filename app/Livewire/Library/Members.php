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
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Members (LIBRARY_PLAN.md §6; L-12): who may borrow from the library the
 * switcher has chosen.
 *
 * Students of the library's classes are listed with where they stand -
 * member, not a member, blocked - and the books they hold. With the
 * library's auto_membership on (the default) every one of them is a member
 * already and the page says so; with it off, a class (and section) is
 * picked, everybody not yet a member comes ticked, and "Make members" makes
 * them - unticking the few who should not be. The ticks are kept as the
 * ones taken OFF, so "everybody" survives paging through a class of sixty.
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

    #[Url]
    public string $tab = self::TAB_STUDENTS;

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** Students taken off the "Make members" ticks (all are ticked otherwise). @var list<int> */
    public array $unticked = [];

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
            $this->unticked = [];
        }
    }

    /** A new class always starts with no section chosen. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function showTab(string $tab): void
    {
        $this->tab = $tab === self::TAB_STAFF ? self::TAB_STAFF : self::TAB_STUDENTS;
        $this->search = '';
        $this->resetPage();
    }

    public function toggleTick(int $studentId): void
    {
        $this->unticked = in_array($studentId, $this->unticked, true)
            ? array_values(array_diff($this->unticked, [$studentId]))
            : [...$this->unticked, $studentId];
    }

    /**
     * Make every ticked student of the chosen class (and section) a member.
     * Only on a library that does not make them members by itself.
     */
    #[Can('library.members:add')]
    public function enrolTicked(LibraryMembershipService $membership): void
    {
        $library = $this->library();

        if ($library === null || $library->auto_membership || ! $this->class) {
            return;
        }

        $students = $membership->studentRoster($library, $this->class, $this->section, $this->search)
            ->whereNotIn('id', $this->unticked ?: [0])
            ->with('currentEnrollment')
            ->get();

        try {
            $made = $membership->enrol($library, $students);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        // The unticked stay unticked: leaving somebody out was a decision,
        // and a second press must not quietly undo it.
        $made > 0
            ? $this->toast(trans_choice('{1}1 student is now a member of :library.|[2,*]:count students are now members of :library.', $made, ['count' => $made, 'library' => $library->name]))
            : $this->toastInfo(__('Everyone ticked was already a member.'));
    }

    /** Make one student a member - the row's own button. */
    #[Can('library.members:add')]
    public function enrolOne(int $studentId, LibraryMembershipService $membership): void
    {
        $library = $this->library();
        $student = $library ? $membership->studentRoster($library)->find($studentId) : null;

        if ($library === null || $student === null) {
            return;
        }

        try {
            $membership->memberFor($library, $student);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__(':name is now a member of :library.', ['name' => $student->fullName(), 'library' => $library->name]));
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
        $toEnrol = 0;

        if ($library !== null) {
            $people = $this->tab === self::TAB_STAFF
                ? $membership->staffRoster($library, $this->search)->with('photo')->paginate(20)
                : $membership->studentRoster($library, $this->class, $this->section, $this->search)
                    ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'photo'])
                    ->paginate(20);

            $standings = $membership->standings($library, $people->getCollection());

            // How many "Make members" would make: not members yet, still ticked.
            if ($this->tab === self::TAB_STUDENTS && ! $library->auto_membership && $this->class) {
                $roster = $membership->studentRoster($library, $this->class, $this->section, $this->search)->with('currentEnrollment')->get();
                $toEnrol = collect($membership->standings($library, $roster))
                    ->filter(fn ($s, $id) => $s['standing'] === LibraryMembershipService::STANDING_NOT_MEMBER && ! in_array($id, $this->unticked, true))
                    ->count();
            }
        }

        return view('livewire.library.members', [
            'library' => $library,
            'staffTab' => $staffTab,
            'people' => $people,
            'standings' => $standings,
            'toEnrol' => $toEnrol,
            'classes' => $library ? $this->classOptions($library) : [],
            'sections' => $this->sectionOptions(),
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
    private function sectionOptions(): array
    {
        $library = $this->library();

        if (! $this->class || $library === null || ! $library->classes()->whereKey($this->class)->exists()) {
            return [];
        }

        return app(ClassSectionOptions::class)->sections($this->class);
    }
}
