<?php

namespace App\Livewire\Students;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Students\Concerns\FiltersClassAndSection;
use App\Models\Student;
use App\Services\IncompleteDataService;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Students\MissingFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Students -> Photographs: a class-section's students in register order,
 * each with their own photograph and their father's and mother's beside it.
 * Any of the three is added, changed or removed where it stands - the file
 * saves the moment it is picked, no Save button.
 *
 * A parent's photograph is the family's: changed for one child, it is
 * changed for every brother and sister, and the toast says so.
 *
 * Thin (ADR-002): who is on the list is IncompleteDataService::roll (this
 * session's roll, TeachingScope); the writing is StudentService's, the same
 * paths as the student form and the Parents page.
 */
class Photographs extends Component
{
    use FiltersClassAndSection, InteractsWithToasts, WithFileUploads, WithPagination;

    /** Whose photograph a cell holds. */
    private const WHO = ['student', 'father', 'mother'];

    #[Url]
    public ?int $class = null;

    /** A section of the chosen class; none until a class is picked. */
    #[Url]
    public ?int $section = null;

    #[Url]
    public string $search = '';

    /** `missing`: only students with a photograph still to add - theirs or a recorded parent's. */
    #[Url]
    public string $show = 'all';

    /** @var array<int|string, array<string, mixed>> files chosen: student id => student|father|mother => file */
    public array $photos = [];

    public function mount(): void
    {
        abort_unless(Gate::allows('students.photos'), 403);
        abort_if(IncompleteData::isParent(), 403);

        $this->keepFiltersInScope();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['class', 'section', 'search', 'show'], true)) {
            $this->photos = [];
            $this->resetErrorBag();
            $this->resetPage();
        }
    }

    /** A photograph picked in a cell: stored straight away. */
    public function updatedPhotos(mixed $file, string $key): void
    {
        [$studentId, $who] = array_pad(explode('.', $key, 2), 2, '');
        $studentId = (int) $studentId;
        $errorKey = "photos.{$studentId}.{$who}";

        if (! in_array($who, self::WHO, true) || $this->denies('students.photos:edit') || $this->readOnly()) {
            unset($this->photos[$studentId]);

            return;
        }

        // Somebody on this list, or nobody: never a student outside it.
        $student = $this->student($studentId);
        $this->resetErrorBag($errorKey);

        $valid = Validator::make(['photo' => $file], ['photo' => ['required', 'image', 'max:4096']], [
            'photo.image' => __('The photograph must be a picture file: JPG, PNG or WebP.'),
            'photo.max' => __('The photograph must be under 4 MB.'),
        ]);

        if ($valid->fails()) {
            $this->addError($errorKey, $valid->errors()->first('photo'));

            return;
        }

        try {
            if ($who === 'student') {
                app(IncompleteDataService::class)->attachPhoto($student, $file, auth()->id());
            } else {
                app(StudentService::class)->setParentPhoto($student->family, strtoupper($who), $file);
            }
        } catch (DomainRefusal $e) {
            $this->addError($errorKey, $e->getMessage());

            return;
        }

        unset($this->photos[$studentId][$who]);
        $this->toast($this->savedMessage($student, $who));
    }

    /** Take one photograph off. The file stays in storage; only the link goes. */
    #[Can('students.photos:edit')]
    public function remove(int $studentId, string $who, StudentService $students): void
    {
        if (! in_array($who, self::WHO, true) || $this->readOnly()) {
            return;
        }

        $student = $this->student($studentId);

        try {
            if ($who === 'student') {
                if ($student->photo) {
                    $students->removeDocument($student->photo);
                }
            } else {
                $students->removeParentPhoto($student->family, strtoupper($who));
            }
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__('Photograph removed.'));
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'search', 'show', 'photos']);
        $this->resetPage();
    }

    /** Read-only without Edit, and in a closed session. */
    public function readOnly(): bool
    {
        return ! Gate::allows('students.photos:edit')
            || (bool) app(SchoolContext::class)->session()?->isClosed();
    }

    private function savedMessage(Student $student, string $who): string
    {
        if ($who === 'student') {
            return __('Photograph saved for :name.', ['name' => $student->fullName()]);
        }

        $children = Student::query()->where('family_id', $student->family_id)->count();
        $parent = $who === 'father' ? __('Father') : __('Mother');

        return trans_choice(
            '{1}:parent\'s photograph saved for :name.|[2,*]:parent\'s photograph saved — all :count children of the family have it.',
            $children,
            ['parent' => $parent, 'name' => $student->fullName(), 'count' => $children],
        );
    }

    /** One student of this list - never one outside what this person may see. */
    private function student(int $id): Student
    {
        return $this->query()->where('students.id', $id)->with('family')->firstOrFail();
    }

    /**
     * This session's roll as this person may see it, in the order of the
     * class register: class, section, roll number, then name.
     *
     * @return Builder<Student>
     */
    private function query(): Builder
    {
        return app(IncompleteDataService::class)
            ->roll(auth()->user(), $this->class, $this->section)
            ->search($this->search)
            ->when($this->show === 'missing', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where(fn (Builder $s) => MissingFields::whereBlank($s, 'photo'))
                ->orWhereHas('father', fn (Builder $g) => $g->whereNull('photo_path'))
                ->orWhereHas('mother', fn (Builder $g) => $g->whereNull('photo_path'))))
            ->select('students.*');
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $students = $this->query()
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'father', 'mother', 'photo'])
            ->orderBy('enrollments.school_class_id')
            ->orderBy('enrollments.section_id')
            // Roll numbers are text ("12", "12A"): by length first, so 9
            // comes before 10; no roll number sinks to the end of the section.
            ->orderByRaw('enrollments.roll_no IS NULL, LENGTH(enrollments.roll_no), enrollments.roll_no')
            ->orderBy('students.first_name')
            ->orderBy('students.last_name')
            ->paginate(30);

        // How many children each family on the page has: a parent's
        // photograph shared by brothers and sisters says so. One query.
        $children = Student::query()
            ->whereIn('family_id', $students->pluck('family_id')->filter()->unique())
            ->toBase()
            ->selectRaw('family_id, count(*) as n')
            ->groupBy('family_id')
            ->pluck('n', 'family_id')
            ->map(fn ($n) => (int) $n)
            ->all();

        return view('livewire.students.photographs', [
            'students' => $students,
            'children' => $children,
            'classes' => $this->classOptions(),
            'sections' => $this->sectionOptions(),
            'readOnly' => $this->readOnly(),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The "Show me how" walk-through. The two photograph balloons point at
     * the first row, so they are skipped while the list is empty.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'target' => '[data-guide="filters"]',
                'title' => __('Pick a class'),
                'body' => __('Choose a Class, then a Section. The students show in roll number order, with their father and mother beside them. Clear shows everyone again.'),
            ],
            [
                'target' => '[data-guide="show-missing"]',
                'title' => __('See who has no photograph'),
                'body' => __('Set Show to No photograph to list only the students and parents who still need one.'),
            ],
            [
                'target' => '[data-guide="search"]',
                'title' => __('Find a student'),
                'body' => __('Type a name or an admission number to find one student quickly.'),
            ],
            [
                'target' => '[data-guide="add-photo"]',
                'title' => $this->readOnly() ? __('Who has a photograph') : __('Add a photograph'),
                'body' => $this->readOnly()
                    ? __('Under each face it says Recorded or Missing. Only someone given Edit on Photographs can add one.')
                    : __('Press Add under a face and pick a picture file. It saves at once. Change puts a new picture in its place, and Remove takes it off after asking you.'),
            ],
            [
                'target' => '[data-guide="parent-photo"]',
                'title' => __("Parents' photographs"),
                'body' => __("A father's or mother's photograph is saved once for the family. Brothers and sisters all show the same one."),
            ],
        ];
    }
}
