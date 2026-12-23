<?php

namespace App\Livewire\Library;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Library\Library;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Services\Library\LibraryOverdueService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\LibraryScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Late books (LIBRARY_PLAN.md §8, L-14): every book of the current library
 * past its return date, who has it and the number to ring - yellow once it
 * is past due, red from the library's alert days. From here the librarian
 * reminds the parents (one, the ticked ones or the whole list), downloads
 * the list to Excel or prints it for the class teacher.
 *
 * A class teacher opens the same page read only, at library.class-late
 * (`library.class-late`) (LIBRARY_PLAN.md §12): the late books of the
 * students of the sections they are class teacher of (TeachingScope), in the
 * libraries that lend to those classes (LibraryScope::forClasses) - no
 * reminders, no ticks, no library switcher beyond those libraries. Excel and
 * Print stay: they are reading too.
 *
 * Thin (ADR-002): the list, the bands and the reminders are
 * LibraryOverdueService's; this holds the filters and the dialog.
 */
class OverdueBooks extends Component
{
    use InteractsWithToasts, WithPagination;

    public const PER_PAGE = 25;

    #[Url]
    public string $band = LibraryOverdueService::BAND_PAST;

    #[Url]
    public string $class = '';

    #[Url]
    public string $section = '';

    #[Url(as: 'q')]
    public string $search = '';

    /** Ticked rows, by issue id. */
    /** @var list<int> */
    public array $selected = [];

    /**
     * The reminder waiting for the confirm dialog: 'one' (with $remindId),
     * 'selected' or 'all'. Null when no dialog is open.
     */
    public ?string $remindMode = null;

    public ?int $remindId = null;

    /** A class teacher's view: their classes only, nothing to change. */
    #[Locked]
    public bool $readOnly = false;

    /** The library a class teacher is reading, when their classes are in two. */
    public ?int $readLibraryId = null;

    public function mount(): void
    {
        // The class teacher's address is read only for anybody who opens it,
        // and so is this page for anybody without the librarian's list.
        $this->readOnly = request()->routeIs('library.class-late') || Gate::denies('library.overdue');
        abort_unless(Gate::allows($this->readOnly ? 'library.class-late' : 'library.overdue'), 403);

        if ($this->readOnly) {
            $this->readLibraryId = (int) request()->query('library', 0) ?: null;
            $this->band = in_array($this->band, LibraryOverdueService::BANDS, true) ? $this->band : LibraryOverdueService::BAND_PAST;

            return;
        }

        // The dashboard's red figure and the morning notification open the
        // list of one library: work in it, if this login may.
        $asked = (int) request()->query('library', 0);
        $scope = app(LibraryScope::class);

        if ($asked > 0 && ($library = $scope->libraries()->firstWhere('id', $asked)) !== null) {
            $scope->choose($library);
        }

        if (! in_array($this->band, LibraryOverdueService::BANDS, true)) {
            $this->band = LibraryOverdueService::BAND_PAST;
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['band', 'class', 'section', 'search', 'readLibraryId'], true)) {
            $this->resetPage();
            $this->selected = [];
        }
    }

    public function updatedClass(): void
    {
        $this->section = '';
    }

    public function updatedReadLibraryId(): void
    {
        $this->class = '';
        $this->section = '';
    }

    public function clearFilters(): void
    {
        $this->reset('class', 'section', 'search');
        $this->band = LibraryOverdueService::BAND_PAST;
        $this->selected = [];
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->class !== '' || $this->section !== '' || $this->search !== '' || $this->band !== LibraryOverdueService::BAND_PAST;
    }

    /**
     * The heading's tick box: tick every row of this page, or untick them
     * when they all are.
     *
     * @param  list<int|string>  $ids
     */
    public function togglePage(array $ids): void
    {
        $ids = array_map('intval', $ids);
        $chosen = array_map('intval', $this->selected);

        $this->selected = array_diff($ids, $chosen) === []
            ? array_values(array_diff($chosen, $ids))
            : array_values(array_unique([...$chosen, ...$ids]));
    }

    /** Ask before reminding: one book, the ticked ones, or the whole list. */
    #[Can('library.overdue:edit')]
    public function askRemind(string $mode, ?int $id = null): void
    {
        // The class teacher's page sends nothing, whoever holds it.
        if ($this->readOnly || ! in_array($mode, ['one', 'selected', 'all'], true)) {
            return;
        }

        if ($mode === 'selected' && $this->selected === []) {
            $this->toastInfo(__('First tick the books you want to remind the parents about.'));

            return;
        }

        $this->remindMode = $mode;
        $this->remindId = $mode === 'one' ? $id : null;
    }

    public function cancelRemind(): void
    {
        $this->remindMode = null;
        $this->remindId = null;
    }

    #[Can('library.overdue:edit')]
    public function remind(LibraryOverdueService $overdue): void
    {
        $library = $this->library();

        if ($library === null || $this->remindMode === null || $this->readOnly) {
            $this->cancelRemind();

            return;
        }

        $issues = $this->remindQuery($library)->get();
        $result = $overdue->remind($library, $issues);

        $this->cancelRemind();
        $this->selected = [];

        $parts = array_filter([
            $result['sent'] > 0 ? trans_choice('{1}Reminder sent for 1 book.|[2,*]Reminders sent for :count books.', $result['sent'], ['count' => $result['sent']]) : null,
            $result['already'] > 0 ? trans_choice('{1}1 book was already reminded today, so it was skipped.|[2,*]:count books were already reminded today, so they were skipped.', $result['already'], ['count' => $result['already']]) : null,
            $result['unreachable'] > 0 ? trans_choice('{1}1 parent has no app login. Please phone them.|[2,*]:count parents have no app login. Please phone them.', $result['unreachable'], ['count' => $result['unreachable']]) : null,
        ]);

        $message = $parts === [] ? __('Nothing was sent. These books are not late any more.') : implode(' ', $parts);

        $result['sent'] > 0 ? $this->toast($message) : $this->toastInfo($message);
    }

    /** The whole list as the filters leave it, as an Excel workbook. */
    public function export(LibraryOverdueService $overdue): ?StreamedResponse
    {
        abort_unless(Gate::allows($this->readOnly ? 'library.class-late' : 'library.overdue'), 403);
        $library = $this->library();

        if ($library === null) {
            return null;
        }

        $rows = (function () use ($overdue, $library) {
            foreach ($this->listQuery($library)->lazy(200) as $issue) {
                $row = $this->row($overdue, $library, $issue);
                yield [
                    $row['name'], $row['member_id'], $row['class'], $row['book'], $row['accession_no'],
                    $row['issued_on'], $row['due_on'], $row['days'], $row['band_label'], $row['phone'],
                ];
            }
        })();

        return Sheet::download(
            'late-books-'.str($library->code)->slug().'-'.today()->format('Y-m-d').'.xlsx',
            __('Late books'),
            [__('Name'), __('Member ID'), __('Class'), __('Book'), __('Book number'), __('Given on'), __('Return by'), __('Days late'), __('Status'), __('Phone')],
            $rows,
            letterhead: true,
        );
    }

    /** The list as the filters leave it, as a PDF to print for the class teacher. */
    public function printList(LibraryOverdueService $overdue): ?StreamedResponse
    {
        abort_unless(Gate::allows($this->readOnly ? 'library.class-late' : 'library.overdue'), 403);
        $library = $this->library();

        if ($library === null) {
            return null;
        }

        $rows = $this->listQuery($library)->get()->map(fn (LibraryIssue $i) => $this->row($overdue, $library, $i))->all();
        $school = app(SchoolContext::class)->school();

        $pdf = Pdf::loadView('pdf.library.late-books', [
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            'library' => $library,
            'rows' => $rows,
            'filters' => $this->filterLine($library),
            'on' => today(),
        ])->setPaper('a4', 'landscape');

        // Opens as a printable page first: paper, orientation, then Print or PDF.
        $this->redirect($pdf->printLater('late-books-'.str($library->code)->slug().'-'.today()->format('Y-m-d').'.pdf'));

        return null;
    }

    private function library(): ?Library
    {
        if ($this->readOnly) {
            $libraries = $this->readableLibraries();

            return $libraries->firstWhere('id', (int) $this->readLibraryId) ?? $libraries->first();
        }

        return app(LibraryScope::class)->current();
    }

    /**
     * A class teacher's libraries: those that lend to the classes they are
     * class teacher of.
     *
     * @return Collection<int, Library>
     */
    private function readableLibraries(): Collection
    {
        return app(LibraryScope::class)->forClasses($this->ownClassIds());
    }

    /** @return list<int> the classes a class teacher reads */
    private function ownClassIds(): array
    {
        return app(TeachingScope::class)->classTeacherSections(auth()->user())->pluck('class')->unique()->values()->all();
    }

    /** @return Builder<LibraryIssue> */
    private function listQuery(Library $library): Builder
    {
        $query = app(LibraryOverdueService::class)->lateList($library, [
            'band' => $this->band,
            'class' => $this->classAllowed($library) ? $this->class : '',
            'section' => $this->section,
            'search' => $this->search,
        ]);

        // A class teacher: the students of their own sections only - never
        // staff, never another class, whatever the filters say.
        if ($this->readOnly) {
            $students = app(TeachingScope::class)->classTeacherStudentIds(auth()->user());
            $query->whereHas('member', fn (Builder $m) => $m
                ->where('member_type', LibraryMember::TYPE_STUDENT)
                ->whereIn('student_id', $students));
        }

        return $query;
    }

    /** @return Builder<LibraryIssue> what the open dialog will remind about */
    private function remindQuery(Library $library): Builder
    {
        $query = $this->listQuery($library);

        return match ($this->remindMode) {
            'one' => app(LibraryOverdueService::class)->overdue($library)->whereKey($this->remindId ?? 0)
                ->with(['copy.book', 'member.student', 'member.staff']),
            'selected' => app(LibraryOverdueService::class)->overdue($library)->whereKey($this->selected ?: [0])
                ->with(['copy.book', 'member.student', 'member.staff']),
            default => $query,
        };
    }

    /** A class the library lends to, so a hand-typed ?class= of another library shows nothing odd. */
    private function classAllowed(Library $library): bool
    {
        return $this->class === '' || array_key_exists((int) $this->class, $this->classOptions($library));
    }

    /** @return array<int, string> the library's classes, in class order - a class teacher's own only */
    private function classOptions(Library $library): array
    {
        $classes = array_intersect_key(
            app(ClassSectionOptions::class)->classes(),
            array_flip($library->classes()->pluck('school_classes.id')->all()),
        );

        return $this->readOnly ? array_intersect_key($classes, array_flip($this->ownClassIds())) : $classes;
    }

    /** @return array<int, string> */
    private function sectionOptions(): array
    {
        $sections = app(ClassSectionOptions::class)->sections((int) $this->class);

        if (! $this->readOnly) {
            return $sections;
        }

        // A class teacher of the whole class (no section) reads every section.
        $own = app(TeachingScope::class)->classTeacherSections(auth()->user())->where('class', (int) $this->class);

        return $own->contains(fn (array $s) => $s['section'] === null)
            ? $sections
            : array_intersect_key($sections, array_flip($own->pluck('section')->all()));
    }

    /** "30+ days late · Class VI / A" - what the printed list was filtered to. */
    private function filterLine(Library $library): string
    {
        $classes = $this->classOptions($library);
        $sections = $this->sectionOptions();

        return collect([
            $this->band === LibraryOverdueService::BAND_ALERT
                ? __('Very late (:days+ days)', ['days' => app(LibraryOverdueService::class)->alertDays($library)])
                : __('All late books'),
            $this->class !== '' ? ($classes[(int) $this->class] ?? null) : null,
            $this->section !== '' ? __('Section :name', ['name' => $sections[(int) $this->section] ?? '']) : null,
            $this->search !== '' ? __('“:term”', ['term' => $this->search]) : null,
        ])->filter()->implode(' · ');
    }

    /** @return array<string, mixed> one row as the table, the sheet and the print read it */
    private function row(LibraryOverdueService $overdue, Library $library, LibraryIssue $issue): array
    {
        $band = $overdue->band($issue, $library);

        return [
            'id' => $issue->id,
            'name' => $issue->member?->name() ?: '—',
            'member_id' => $issue->member?->memberId(),
            'is_student' => (bool) $issue->member?->isStudent(),
            // The RTE badge beside a student's name (owner, 2026-10-15).
            'rte' => (bool) ($issue->member?->isStudent() && $issue->member->student?->isRte()),
            'class' => $overdue->classOf($issue),
            'book' => $issue->copy?->book?->title ?? '—',
            'accession_no' => $issue->copy?->accession_no ?? '—',
            'issued_on' => $issue->issued_at->format('d/m/Y'),
            'due_on' => $issue->due_on->format('d/m/Y'),
            'days' => $issue->daysLate(),
            'band' => $band,
            'band_label' => $band === LibraryOverdueService::BAND_ALERT
                ? __('Very late (:days+ days)', ['days' => $overdue->alertDays($library)])
                : __('Late'),
            // A reader without the students' contact numbers does not see them here either.
            'phone' => $this->phoneHidden() ? null : $overdue->contactPhone($issue),
        ];
    }

    private function phoneHidden(): bool
    {
        return $this->readOnly && Gate::denies('students.view:contact');
    }

    #[Layout('components.layouts.app')]
    public function render(LibraryOverdueService $overdue)
    {
        $library = $this->library();
        $page = $library ? $this->listQuery($library)->paginate(self::PER_PAGE) : null;

        return view('livewire.library.overdue-books', [
            'library' => $library,
            'issues' => $page,
            'rows' => $page ? collect($page->items())->map(fn (LibraryIssue $i) => $this->row($overdue, $library, $i))->all() : [],
            'alertDays' => $library ? $overdue->alertDays($library) : 30,
            'classes' => $library ? $this->classOptions($library) : [],
            'sections' => $this->sectionOptions(),
            'canRemind' => ! $this->readOnly && Gate::allows('library.overdue:edit'),
            'readOnly' => $this->readOnly,
            'readLibraries' => $this->readOnly ? $this->readableLibraries()->pluck('name', 'id')->all() : [],
            'ownSections' => $this->readOnly ? app(TeachingScope::class)->classTeacherSections(auth()->user())->count() : 0,
            'phoneHidden' => $this->phoneHidden(),
            'remindCount' => $this->remindCount($library),
        ]);
    }

    /** How many books the open dialog will remind about. */
    private function remindCount(?Library $library): int
    {
        if ($library === null || $this->remindMode === null || $this->readOnly) {
            return 0;
        }

        return match ($this->remindMode) {
            'one' => 1,
            'selected' => count($this->selected),
            default => $this->listQuery($library)->count(),
        };
    }
}
