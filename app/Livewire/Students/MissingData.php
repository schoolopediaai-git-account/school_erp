<?php

namespace App\Livewire\Students;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Students\Concerns\FiltersClassAndSection;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Services\IncompleteDataService;
use App\Services\StudentExportService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Students\MissingFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Incomplete data, one detail at a time: the students of a class who lack
 * it, each with an input for that detail and nothing else. A cell saves the
 * moment it changes - one student, one detail, no Save button - and the row
 * turns green.
 *
 * A filled row stays where it is until the page is opened again ($kept), so
 * nothing moves under the clerk while they work down the list.
 *
 * Thin (ADR-002): the rules are the admission form's (MissingFields::rules,
 * from StudentRequest), the writing StudentService's through
 * IncompleteDataService.
 */
class MissingData extends Component
{
    use FiltersClassAndSection, InteractsWithToasts, WithFileUploads, WithPagination;

    /** The columns a heading can sort the list by (sorted()). */
    private const SORTS = ['name', 'admission', 'class', 'roll'];

    #[Url]
    public string $field = 'blood_group';

    #[Url]
    public ?int $class = null;

    /** A section of the chosen class; none until a class is picked. */
    #[Url]
    public ?int $section = null;

    #[Url]
    public string $search = '';

    /**
     * The column the list is sorted by, one of SORTS: class, section and
     * roll number by default - the order of the class register.
     */
    #[Url]
    public string $sort = 'class';

    #[Url]
    public string $dir = 'asc';

    /**
     * What is typed in each row: student id => part => value. Parts are
     * `value`, or `address` and `pin` for the address.
     *
     * @var array<int|string, array<string, ?string>>
     */
    public array $values = [];

    /** @var array<int|string, mixed> photographs chosen, by student id */
    public array $photos = [];

    /** @var list<int> students filled on this visit: they stay on the list */
    public array $kept = [];

    public function mount(): void
    {
        abort_unless(Gate::allows('students.incomplete'), 403);
        abort_if(IncompleteData::isParent(), 403);

        if (! MissingFields::exists($this->field)) {
            $this->field = MissingFields::keys()[0];
        }

        $this->keepFiltersInScope();
    }

    public function updated(string $property): void
    {
        // Another detail, class or search is another list: start it again,
        // with nothing typed and nothing kept from the one before.
        if (in_array($property, ['field', 'class', 'section', 'search'], true)) {
            if ($property === 'field' && ! MissingFields::exists($this->field)) {
                $this->field = MissingFields::keys()[0];
            }

            $this->reset(['values', 'photos', 'kept']);
            $this->resetErrorBag();
            $this->resetPage();
        }
    }

    /**
     * A cell changed: save that one part of that one student. Text saves on
     * blur, a list or a date as it is picked.
     */
    public function updatedValues(mixed $value, string $key): void
    {
        // Called from here, not from the browser, so #[Can] on save() is
        // not consulted: the same check, by hand.
        if ($this->denies('students.incomplete:edit')) {
            return;
        }

        [$studentId, $part] = array_pad(explode('.', $key, 2), 2, 'value');
        $this->save((int) $studentId, $part);
    }

    /** A photograph chosen in a row: stored straight away. */
    public function updatedPhotos(mixed $file, string $key): void
    {
        $studentId = (int) $key;
        $errorKey = "photos.{$studentId}";

        if ($this->denies('students.incomplete:edit') || $this->readOnly()) {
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
            app(IncompleteDataService::class)->attachPhoto($student, $file, auth()->id());
        } catch (DomainRefusal $e) {
            $this->addError($errorKey, $e->getMessage());

            return;
        }

        unset($this->photos[$studentId]);
        $this->keep($studentId);
        $this->toast(__('Photograph saved for :name.', ['name' => $student->fullName()]));
    }

    #[Can('students.incomplete:edit')]
    public function save(int $studentId, string $part = 'value'): void
    {
        $spec = MissingFields::get($this->field);
        $errorKey = "values.{$studentId}.{$part}";

        if (! isset($spec['parts'][$part]) || $this->readOnly()) {
            return;
        }

        // Somebody on this list, or nobody: never a student outside it.
        $student = $this->student($studentId);
        $this->resetErrorBag($errorKey);
        $value = trim((string) ($this->values[$studentId][$part] ?? ''));

        $valid = Validator::make(
            ['v' => $value],
            ['v' => MissingFields::rules($this->field, $part)],
            MissingFields::messages($this->field, $part, 'v'),
            ['v' => mb_strtolower($part === 'pin' ? __('PIN code') : $spec['label'])],
        );

        if ($valid->fails()) {
            $this->addError($errorKey, $valid->errors()->first('v'));

            return;
        }

        try {
            app(IncompleteDataService::class)->fill($student, $this->field, $part, $value, auth()->id());
        } catch (DomainRefusal $e) {
            $this->addError($errorKey, $e->getMessage());

            return;
        }

        // Aadhaar is not left on the page once it is stored (DPDP, 8.9): the
        // row shows it masked from here on.
        if ($this->field === 'aadhaar') {
            unset($this->values[$studentId]);
        }

        $this->keep($studentId);
        $this->toast(__(':detail saved for :name.', ['detail' => $spec['label'], 'name' => $student->fullName()]));
    }

    /**
     * The students on this list - every page, not only this one - as the
     * register's Excel workbook (StudentExportService).
     */
    public function export(StudentExportService $export): StreamedResponse
    {
        abort_unless(Gate::allows('students.export'), 403);

        return $export->download(
            $this->sorted(),
            'missing-'.str_replace('_', '-', $this->field).'-'.now()->format('Y-m-d').'.xlsx',
        );
    }

    /**
     * A heading clicked: sort by it, or turn the direction round when it is
     * already the one in use. What is typed, and the rows filled on this
     * visit ($kept), stay: a sort only changes the order.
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

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'search', 'values', 'photos', 'kept']);
        $this->resetPage();
    }

    /** Read-only without Edit, and in a closed session. */
    public function readOnly(): bool
    {
        return ! Gate::allows('students.incomplete:edit')
            || (bool) app(SchoolContext::class)->session()?->isClosed();
    }

    private function keep(int $studentId): void
    {
        if (! in_array($studentId, $this->kept, true)) {
            $this->kept[] = $studentId;
        }
    }

    /** One student of this list - never one outside what this person may see. */
    private function student(int $id): Student
    {
        return $this->query()->where('students.id', $id)->firstOrFail();
    }

    /** @return Builder<Student> */
    private function query(): Builder
    {
        return app(IncompleteDataService::class)
            ->missing($this->field, auth()->user(), $this->class, $this->section, $this->search, $this->kept);
    }

    /**
     * The list in the order the headings ask for. The roll is joined in
     * (IncompleteDataService::roll), so enrolment columns are read directly;
     * class order is the school's, not A to Z; roll numbers as numbers; a
     * blank goes last either way; the name breaks every tie.
     *
     * @return Builder<Student>
     */
    private function sorted(): Builder
    {
        $query = $this->query()->reorder();
        $dir = $this->dir === 'desc' ? 'desc' : 'asc';
        $roll = "cast(nullif(enrollments.roll_no, '') as unsigned)";

        $byRoll = fn (Builder $query): Builder => $query
            ->orderByRaw("({$roll}) IS NULL")
            ->orderByRaw("{$roll} {$dir}")
            ->orderBy('enrollments.roll_no', $dir);

        match (in_array($this->sort, self::SORTS, true) ? $this->sort : 'class') {
            'admission' => $query->orderBy('students.admission_no', $dir),
            'class' => $byRoll($query
                ->orderBy(SchoolClass::withTrashed()->select('sequence')->whereColumn('school_classes.id', 'enrollments.school_class_id')->limit(1), $dir)
                ->orderBy(Section::withTrashed()->select('name')->whereColumn('sections.id', 'enrollments.section_id')->limit(1), $dir)),
            'roll' => $byRoll($query),
            default => null,
        };

        $nameDir = $this->sort === 'name' ? $dir : 'asc';

        return $query->orderBy('students.first_name', $nameDir)
            ->orderBy('students.last_name', $nameDir)
            ->orderBy('students.id');
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $spec = MissingFields::get($this->field);
        $students = $this->sorted()->paginate(50);

        // What each row's inputs start with: what the record already holds
        // (half an address, say), never over what the clerk has typed.
        foreach ($students as $student) {
            if ($this->field === 'aadhaar' || $spec['editor'] === 'photo') {
                continue;
            }

            foreach (MissingFields::current($student, $this->field) as $part => $value) {
                if (! array_key_exists($part, $this->values[$student->id] ?? [])) {
                    $this->values[$student->id][$part] = $value;
                }
            }
        }

        return view('livewire.students.missing-data', [
            'spec' => $spec,
            'students' => $students,
            'fields' => MissingFields::options(),
            'classes' => $this->classOptions(),
            'sections' => $this->sectionOptions(),
            'options' => match (true) {
                isset($spec['choices']) => $spec['choices'],
                // Only the boards this school offers, as on the form.
                $this->field === 'board' => app(SchoolContext::class)->school()?->offeredBoards() ?? [],
                isset($spec['lookup']) => app(LookupCatalogue::class)->options($spec['lookup']),
                default => [],
            },
            'readOnly' => $this->readOnly(),
            'teachesOnly' => ! app(TeachingScope::class)->seesEverything(auth()->user()),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The walk-through balloons. Each names a real thing on the page
     * (`data-guide`); one that is not on screen - the list while nobody is
     * missing the detail, Export without students.export - is skipped.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            ['target' => '[data-guide="detail"]', 'title' => __('Pick a detail'), 'body' => __('Choose the detail you want to fill, like Blood group. The list shows only the students who do not have it yet.')],
            ['target' => '[data-guide="filters"]', 'title' => __('Class and section'), 'body' => __('Pick a class, then a section, to work on one class at a time. Clear puts the filters back.')],
            ['target' => '[data-guide="search"]', 'title' => __('Find a student'), 'body' => __('Type a name or an admission number to find one student.')],
            $this->readOnly()
                ? ['target' => '[data-guide="missing-table"]', 'title' => __('Read only'), 'body' => __('You can read this list but not fill it in. That needs Edit on Incomplete data, and a session that is not closed.')]
                : ['target' => '[data-guide="missing-table"]', 'title' => __('Fill it in'), 'body' => __('Type or pick the detail in the last column. It saves by itself when you move to the next one - there is no Save button. A saved row turns green and stays until you open the page again.')],
            ['target' => '[data-guide="nothing-missing"]', 'title' => __('Nothing missing'), 'body' => __('Everyone on this list has this detail. Pick another detail, or go back to all details.')],
            ['target' => '[data-guide="sort"]', 'title' => __('Sort the list'), 'body' => __('Tap a heading like Student or Roll no to sort by it. Tap it again to turn the order round.')],
            ['target' => '[data-guide="export"]', 'title' => __('Export to Excel'), 'body' => __('Downloads everyone on this list, from every page, as an Excel sheet.')],
            ['target' => '[data-guide="all-details"]', 'title' => __('All details'), 'body' => __('Goes back to the page that counts every missing detail.')],
        ];
    }
}
