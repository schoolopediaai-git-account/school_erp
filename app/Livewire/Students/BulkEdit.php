<?php

namespace App\Livewire\Students;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Students\Concerns\FiltersClassAndSection;
use App\Models\Enrollment;
use App\Models\Student;
use App\Services\DistrictService;
use App\Services\StudentBulkEditService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Students -> Bulk edit (owner, 2026-12-08): pick the details to change,
 * then change them for a whole class in one grid and save once.
 *
 * Thin (ADR-002): the fields, the checking and the saving are
 * StudentBulkEditService's, which saves each row through StudentService as
 * Edit does - so every change lands in the activity log, row by row.
 *
 * Typed values stay in the browser until Save (plain wire:model), so typing
 * down a column of 50 costs no round trip. Changes are kept across pages and
 * classes until saved or undone; the confirm box names every student it saves.
 */
class BulkEdit extends Component
{
    use FiltersClassAndSection, InteractsWithToasts, WithPagination;

    /** The columns a class usually needs first. */
    private const DEFAULT_FIELDS = ['first_name', 'last_name', 'dob', 'gender', 'section_id', 'roll_no', 'father_name', 'father_mobile'];

    /** Where the columns picked last time are kept, for this user's session. */
    private const REMEMBER = 'students.bulk-edit.fields';

    /**
     * Rows a page: as many as fit a page of about PAGE_KB of HTML, between
     * MIN_ROWS and MAX_ROWS. A date box or a dropdown is several KB of
     * markup each (x-form.date, x-form.select), so with every column on a
     * page of 50 would be megabytes on every request (R-9).
     */
    private const PAGE_KB = 1000;

    private const MIN_ROWS = 10;

    private const MAX_ROWS = 50;

    /** A district belongs to a state, so a state column always brings its district. */
    private const PAIRS = ['permanent_state_code' => 'permanent_district_id', 'current_state_code' => 'current_district_id'];

    /** The status behaviour the grid lists, as the Students list opens on. */
    private const ACTIVE = 'ACTIVE';

    #[Url]
    public ?int $class = null;

    /** A section of the chosen class; none until a class is picked. */
    #[Url]
    public ?int $section = null;

    #[Url]
    public string $search = '';

    /**
     * The details shown as columns, in the URL so the clerk comes back to
     * the same set.
     *
     * @var list<string>
     */
    #[Url]
    public array $fields = self::DEFAULT_FIELDS;

    /**
     * What each row's inputs hold: student id => field => value.
     *
     * @var array<int|string, array<string, mixed>>
     */
    public array $values = [];

    /**
     * What each row held when it was loaded - what "changed" is measured
     * against. Locked: the browser may read it, never set it.
     *
     * @var array<int|string, array<string, mixed>>
     */
    #[Locked]
    public array $original = [];

    /** The "Save changes for N students?" box is open. */
    public bool $confirmingSave = false;

    /**
     * What the last save did, for the line above the grid.
     *
     * @var array{saved: int, failed: int}|null
     */
    public ?array $outcome = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('students.bulk-edit'), 403);

        $this->keepFiltersInScope();

        // Opened from the menu (no columns in the link): the ones picked last time.
        if (request()->query('fields') === null && is_array($remembered = session(self::REMEMBER))) {
            $this->fields = $remembered;
        }

        $this->fields = $this->cleanFields($this->fields);
    }

    public function updated(string $property): void
    {
        // Another class or search is another list. Rows with changes stay
        // (they are saved with the rest); untouched rows are let go, so the
        // page state does not grow with every class looked at.
        if (in_array($property, ['class', 'section', 'search'], true)) {
            $this->forgetUnchangedRows();
            $this->resetPage();
        }
    }

    /** A new class always starts with no section picked. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function updatedFields(): void
    {
        $this->showColumns($this->fields);
    }

    /** Every column on. */
    public function showAllColumns(): void
    {
        $this->showColumns(array_keys(StudentBulkEditService::fields()));
    }

    /** Every column off - but one holding an unsaved change stays. */
    public function hideAllColumns(): void
    {
        $this->showColumns([]);
    }

    public function defaultColumns(): void
    {
        $this->showColumns(self::DEFAULT_FIELDS);
    }

    /** @param  array<int|string, mixed>  $asked */
    private function showColumns(array $asked): void
    {
        $this->fields = $this->cleanFields($asked);
        session([self::REMEMBER => $this->fields]);
        $this->resetPage();

        // A hidden column's values are let go (its changes cannot be, see cleanFields).
        foreach ($this->original as $id => $row) {
            $this->original[$id] = array_intersect_key($row, array_flip($this->fields));
            $this->values[$id] = array_intersect_key($this->values[$id] ?? [], array_flip($this->fields));
        }
    }

    /**
     * A new state brings its own districts, so the district picked under the
     * old one goes (as on Edit).
     */
    public function updatedValues(mixed $value, string $key): void
    {
        [$id, $field] = array_pad(explode('.', $key, 2), 2, '');

        foreach (self::PAIRS as $state => $district) {
            if ($field === $state && array_key_exists($district, $this->values[$id] ?? [])) {
                $this->values[$id][$district] = null;
            }
        }
    }

    /** Every change typed so far is put back as it was. */
    public function undoChanges(): void
    {
        $this->values = $this->original;
        $this->outcome = null;
        $this->resetErrorBag();
    }

    public function askSave(): void
    {
        if ($this->denies('students.bulk-edit')) {
            return;
        }

        if ($this->changedRows() === []) {
            $this->toastError(__('Nothing has changed yet. Type a new value in a box first.'));

            return;
        }

        $this->confirmingSave = true;
    }

    public function cancelSave(): void
    {
        $this->confirmingSave = false;
    }

    /**
     * Save every changed row, each on its own: one row's mistake is shown in
     * its red box and never stops the others.
     */
    public function save(StudentBulkEditService $service): void
    {
        $this->confirmingSave = false;

        if ($this->denies('students.bulk-edit')) {
            return;
        }

        $saved = 0;
        $failed = 0;
        $scope = app(TeachingScope::class);

        foreach ($this->changedRows() as $id => $changed) {
            $this->resetErrorBag($this->errorKeys($id));

            // Only a student this person may see, on this session's roll.
            $student = $this->visible()->with(['currentEnrollment', 'father', 'mother'])->whereKey($id)->first();

            if (! $student) {
                $this->addError("rows.{$id}", __('This student is not on your list any more. Undo the change, or open the page again.'));
                $failed++;

                continue;
            }

            $changes = array_intersect_key($this->values[$id], array_flip($changed));

            // A teacher puts a student only in a section they teach.
            if (array_key_exists('section_id', $changes) && filled($changes['section_id'])
                && ! $scope->allowsSection(auth()->user(), (int) $student->currentEnrollment?->school_class_id, (int) $changes['section_id'])) {
                $this->addError("values.{$id}.section_id", __('You can only put a student in a section you teach.'));
                $failed++;

                continue;
            }

            try {
                $service->save($student, $changes, auth()->id());
            } catch (ValidationException $e) {
                foreach ($e->validator->errors()->toArray() as $field => $messages) {
                    $this->rowError($id, (string) $field, $messages[0]);
                }
                $failed++;

                continue;
            } catch (DomainRefusal $refusal) {
                $this->rowError($id, $refusal->field, $refusal->getMessage());
                $failed++;

                continue;
            }

            // Read again on the next render, as saved.
            unset($this->values[$id], $this->original[$id]);
            $saved++;
        }

        $this->outcome = ['saved' => $saved, 'failed' => $failed];

        if ($failed === 0) {
            $this->toast(trans_choice('{1}1 student saved.|[2,*]:count students saved.', $saved, ['count' => $saved]));
        } else {
            $this->toastError(__(':saved. :failed', [
                'saved' => trans_choice('{0}No student saved|{1}1 student saved|[2,*]:count students saved', $saved, ['count' => $saved]),
                'failed' => trans_choice('{1}1 has mistakes - fix the red boxes.|[2,*]:count have mistakes - fix the red boxes.', $failed, ['count' => $failed]),
            ]));
        }
    }

    /**
     * The rows whose values differ from what was loaded: id => the changed fields.
     *
     * $shownOnly false also counts a column just unticked (cleanFields).
     *
     * @return array<int, list<string>>
     */
    public function changedRows(bool $shownOnly = true): array
    {
        $rows = [];

        foreach ($this->values as $id => $row) {
            $changed = [];

            foreach ((array) $row as $field => $value) {
                if ((! $shownOnly || in_array($field, $this->fields, true))
                    && array_key_exists($field, $this->original[$id] ?? [])
                    && ! StudentBulkEditService::same($field, $this->original[$id][$field], $value)) {
                    $changed[] = $field;
                }
            }

            if ($changed !== []) {
                $rows[(int) $id] = $changed;
            }
        }

        return $rows;
    }

    /**
     * A mistake under the box it is about, or - for a detail not shown as a
     * column (a district the new state needs, say) - on the row, by name.
     */
    private function rowError(int $id, ?string $field, string $message): void
    {
        if ($field !== null && in_array($field, $this->fields, true)) {
            $this->addError("values.{$id}.{$field}", $message);

            return;
        }

        $label = $field !== null ? (StudentBulkEditService::fields()[$field]['label'] ?? null) : null;
        $this->addError("rows.{$id}", $label ? "{$label}: {$message}" : $message);
    }

    /** @return list<string> */
    private function errorKeys(int $id): array
    {
        return ["rows.{$id}", ...array_map(fn ($f) => "values.{$id}.{$f}", array_keys(StudentBulkEditService::fields()))];
    }

    /**
     * Known details only, once each, a state with its district - and never
     * without a column that still holds a change.
     *
     * @param  array<int|string, mixed>  $asked
     * @return list<string>
     */
    private function cleanFields(array $asked): array
    {
        $known = StudentBulkEditService::fields();
        $fields = [];

        foreach ($this->changedRows(shownOnly: false) as $changed) {
            foreach ($changed as $field) {
                $fields[] = $field;
            }
        }

        foreach ($asked as $field) {
            if (is_string($field) && isset($known[$field])) {
                $fields[] = $field;

                if (isset(self::PAIRS[$field])) {
                    $fields[] = self::PAIRS[$field];
                }
            }
        }

        // Shown in the picker's order, so columns do not jump about.
        return array_values(array_intersect(array_keys($known), $fields));
    }

    private function forgetUnchangedRows(): void
    {
        $changed = $this->changedRows();

        $this->values = array_intersect_key($this->values, $changed);
        $this->original = array_intersect_key($this->original, $changed);
    }

    /**
     * Every student this person may see on the top-bar session's roll.
     *
     * @return Builder<Student>
     */
    private function visible(): Builder
    {
        $sessionId = app(SchoolContext::class)->sessionId();

        return app(TeachingScope::class)->onStudents(Student::query(), auth()->user())
            ->whereHas('enrollments', fn ($e) => $e->where('academic_session_id', $sessionId));
    }

    /**
     * The grid's students: active ones (as the Students list opens on), of
     * the picked class and section, in register order.
     *
     * @return Builder<Student>
     */
    private function listed(): Builder
    {
        $lookups = app(LookupCatalogue::class);
        $active = isset($lookups->options('student_status')[self::ACTIVE]) ? self::ACTIVE : $lookups->firstMappedTo('student_status', self::ACTIVE);
        $sessionId = app(SchoolContext::class)->sessionId() ?? 0;

        $enrolment = fn (string $column) => Enrollment::query()
            ->selectRaw($column)
            ->whereColumn('enrollments.student_id', 'students.id')
            ->where('enrollments.academic_session_id', $sessionId)
            ->limit(1);

        return $this->visible()
            ->search($this->search)
            // A row saved before statuses became a list has only the built-in column.
            ->when($active, fn ($q) => $q->where(fn ($q) => $q->where('students.status_id', $lookups->find('student_status', (string) $active))
                ->orWhere(fn ($q) => $q->whereNull('students.status_id')->where('students.status', self::ACTIVE))))
            ->when($this->class, fn ($q) => $q->whereHas(
                'currentEnrollment',
                fn ($e) => $e->where('school_class_id', $this->class)
                    ->when($this->section, fn ($e) => $e->where('section_id', $this->section)),
            ))
            ->orderBy($enrolment('(select sequence from school_classes where school_classes.id = enrollments.school_class_id)'))
            ->orderBy($enrolment('(select name from sections where sections.id = enrollments.section_id)'))
            ->orderBy($enrolment("cast(nullif(enrollments.roll_no, '') as unsigned)"))
            ->orderBy('students.first_name')
            ->orderBy('students.last_name')
            ->orderBy('students.id');
    }

    /**
     * Load what each row on this page holds, for the columns not loaded yet -
     * never over what the clerk has typed.
     *
     * @param  Collection<int, Student>  $students
     */
    private function loadRows(Collection $students): void
    {
        $service = app(StudentBulkEditService::class);

        foreach ($students as $student) {
            $missing = array_values(array_diff($this->fields, array_keys($this->original[$student->id] ?? [])));

            if ($missing === []) {
                continue;
            }

            foreach ($service->current($student, $missing) as $field => $value) {
                $this->original[$student->id][$field] = $value;

                if (! array_key_exists($field, $this->values[$student->id] ?? [])) {
                    $this->values[$student->id][$field] = $value;
                }
            }
        }
    }

    /**
     * The dropdown lists the chosen columns need, as the Edit form builds
     * them - every one a school list, none written here. Lists that depend
     * on the row (sections by class, districts by state) are keyed by it.
     *
     * @param  Collection<int, Student>  $students
     * @return array<string, mixed>
     */
    private function lists(Collection $students): array
    {
        $catalogue = app(LookupCatalogue::class);
        $classSections = app(ClassSectionOptions::class);
        $lists = [];

        foreach ($this->fields as $field) {
            $list = StudentBulkEditService::fields()[$field]['list'] ?? null;

            if ($list === null || isset($lists[$list])) {
                continue;
            }

            $lists[$list] = match (true) {
                str_starts_with($list, 'lookup:') => $catalogue->options(substr($list, 7)),
                $list === 'boards' => app(SchoolContext::class)->school()?->offeredBoards() ?? [],
                // No LWTC here: Students -> Mark as LWTC does that.
                $list === 'statuses' => array_intersect_key($catalogue->options('student_status'), array_flip(StudentRequest::formStatuses())),
                $list === 'streams' => collect($catalogue->options('stream'))
                    ->mapWithKeys(fn ($name, $code) => [(int) $catalogue->id('stream', (string) $code) => $name])->all(),
                $list === 'classes' => $classSections->classes(),
                $list === 'emergency' => ['FATHER' => __('Father'), 'MOTHER' => __('Mother'), 'OTHER' => __('Someone else')],
                // A teacher is offered only the sections they teach.
                $list === 'sections' => $students->map(fn (Student $s) => (int) $s->currentEnrollment?->school_class_id)->unique()
                    ->mapWithKeys(fn (int $classId) => [$classId => $classSections->sections($classId, auth()->user())])->all(),
                str_starts_with($list, 'districts:') => $this->districtLists($students, substr($list, 10)),
                default => [],
            };
        }

        return $lists;
    }

    /**
     * Districts by state code, for the states the rows on this page hold.
     *
     * @param  Collection<int, Student>  $students
     * @return array<string, array<int|string, string>>
     */
    private function districtLists(Collection $students, string $which): array
    {
        $districts = app(DistrictService::class);
        $states = $students->map(fn (Student $s) => $this->rowState($s, $which))->filter()->unique();

        return $states->mapWithKeys(fn (string $code) => [$code => $districts->optionsFor($code)])->all();
    }

    /** The state a row's district list follows: the one typed, else the one saved. */
    public function rowState(Student $student, string $which): ?string
    {
        $field = "{$which}_state_code";

        return array_key_exists($field, $this->values[$student->id] ?? [])
            ? ($this->values[$student->id][$field] ?: null)
            : ($student->{$field} ?: null);
    }

    /**
     * A row's options for one dropdown, with the value it holds added when
     * that value has been taken off the list since - a select that cannot
     * show the saved value would quietly change it.
     *
     * @param  array<string, mixed>  $lists
     * @return array<int|string, string>
     */
    public function optionsFor(string $field, Student $student, array $lists): array
    {
        $list = StudentBulkEditService::fields()[$field]['list'] ?? '';
        $options = match (true) {
            $list === 'sections' => $lists['sections'][(int) $student->currentEnrollment?->school_class_id] ?? [],
            str_starts_with($list, 'districts:') => $lists[$list][$this->rowState($student, substr($list, 10))] ?? [],
            default => $lists[$list] ?? [],
        };

        $held = $this->original[$student->id][$field] ?? null;

        if ($held !== null && ! array_key_exists($held, $options)) {
            $label = str_starts_with($list, 'lookup:') ? app(LookupCatalogue::class)->labelFor(substr($list, 7), (string) $held) : null;
            $options[$held] = __(':value (not in use)', ['value' => $label ?? $held]);
        }

        return $options;
    }

    /** Students a page for the columns shown (see PAGE_KB). */
    public function rowsPerPage(): int
    {
        $catalogue = app(LookupCatalogue::class);
        $kb = 1.5; // the name cell and the row itself

        foreach ($this->fields as $field) {
            $spec = StudentBulkEditService::fields()[$field];
            $list = $spec['list'] ?? '';

            // Measured: a date box about 11 KB, a dropdown about 5.5 KB
            // plus 0.12 KB an option, any other box under 1 KB; Livewire's
            // markers add about a fifth (1.2).
            $kb += 1.2 * match ($spec['editor']) {
                'date' => 11,
                'select' => 5.5 + 0.12 * match (true) {
                    str_starts_with($list, 'lookup:') => count($catalogue->options(substr($list, 7))),
                    str_starts_with($list, 'districts:') => 40,
                    default => 10,
                },
                default => 0.8,
            };
        }

        return (int) max(self::MIN_ROWS, min(self::MAX_ROWS, floor(self::PAGE_KB / $kb)));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $students = $this->listed()
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'father', 'mother'])
            ->paginate($this->rowsPerPage());

        $this->loadRows($students->getCollection());
        $changed = $this->changedRows();

        // The names the confirm box lists: every student it will save.
        $toSave = $this->confirmingSave && $changed !== []
            ? $this->visible()->whereKey(array_keys($changed))->orderBy('first_name')->orderBy('last_name')->get()
            : collect();

        return view('livewire.students.bulk-edit', [
            'students' => $students,
            'classes' => $this->classOptions(),
            'sections' => $this->sectionOptions(),
            'catalogue' => StudentBulkEditService::fields(),
            'groups' => StudentBulkEditService::groups(),
            'lists' => $this->lists($students->getCollection()),
            'changed' => $changed,
            'toSave' => $toSave,
            'sessionClosed' => (bool) app(SchoolContext::class)->session()?->isClosed(),
            'teachesOnly' => ! app(TeachingScope::class)->seesEverything(auth()->user()),
            'guide' => $this->guideSteps(),
        ]);
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function guideSteps(): array
    {
        return [
            ['target' => '[data-guide="filters"]', 'title' => __('Pick a class'), 'body' => __('Pick a class, then a section, to change one class at a time. You can also find a student by name or admission number.')],
            ['target' => '[data-guide="fields"]', 'title' => __('Pick the columns'), 'body' => __('Press Columns and tick the details you want to change, like Date of birth or Father’s mobile. Only ticked columns show. Show all puts every column on; the page remembers your choice.')],
            ['target' => '[data-guide="grid"]', 'title' => __('Type the changes'), 'body' => __('Type the new values in the boxes. A changed row turns yellow and says Changed. Nothing is saved yet.')],
            ['target' => '[data-guide="save"]', 'title' => __('Save'), 'body' => __('Press Save changes. A box asks you first and names every student. A row with a mistake shows it in red; the other rows are still saved.')],
        ];
    }
}
