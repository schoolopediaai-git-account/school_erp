<?php

namespace App\Livewire;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Lookup;
use App\Models\LwtcStudent;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\LwtcService;
use App\Services\RollNumberService;
use App\Services\StudentErasureService;
use App\Services\StudentExportService;
use App\Services\StudentService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Forms\PrefixedRules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Student register. Thin (ADR-002): filters, an action, render().
 *
 * Filters live in the URL so back-button, refresh and a shared link all land on
 * the same list a clerk was looking at.
 *
 * A teacher sees only the classes they teach (TeachingScope) - the list, the
 * class filter, the side panel and the export alike.
 */
class StudentList extends Component
{
    use InteractsWithToasts, WithPagination;

    /**
     * The slices the office asks for by name. Not a school list: each one is a
     * query written below, so a new one is code, not a row in Settings.
     */
    private const LISTS = ['RTE', 'SIBLINGS', 'CONCESSION'];

    /** The columns a heading can sort the register by (orderFor()). */
    private const SORTS = ['admission', 'name', 'class', 'board', 'roll', 'father', 'status'];

    /**
     * The status behaviour of a student who left without a TC. They are not
     * on the register by default: only when Status asks for an LWTC value.
     */
    private const LWTC = 'LWTC';

    /** The status behaviour the register shows when it opens. */
    private const ACTIVE = 'ACTIVE';

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    /** A section of the chosen class; none until a class is picked. */
    #[Url]
    public ?int $section = null;

    /**
     * A stream (Science, Commerce, Arts...) by its id in Settings -> Lists -
     * the id enrollments.stream_id holds, so the filter is a plain key match.
     */
    #[Url]
    public ?int $stream = null;

    /**
     * A student_status code. The register opens on Active students only;
     * "All" (an empty value) shows every status but LWTC.
     */
    #[Url]
    public string $status = self::ACTIVE;

    /** RTE, SIBLINGS or CONCESSION - a slice of the register (see LISTS). */
    #[Url]
    public string $list = '';

    #[Url]
    public int $perPage = 15;

    /** The column the register is sorted by, one of SORTS. */
    #[Url]
    public string $sort = 'admission';

    #[Url]
    public string $dir = 'asc';

    /** The "Renumber rolls" dialog is open for the chosen class and section. */
    public bool $renumbering = false;

    /** Student pending deletion - the confirm dialog needs to name them. */
    public ?int $confirmingId = null;

    /**
     * The student open in the side panel. In the URL, so refresh keeps it
     * open and a clerk can send a colleague straight to one record.
     */
    #[Url(as: 'student')]
    public ?int $viewingId = null;

    /**
     * Students ticked to be erased for good - this page's, or every one the
     * filters leave. Cleared when a filter changes, so nobody erases a
     * student they can no longer see on the list.
     *
     * @var list<int|string>
     */
    public array $selected = [];

    /**
     * The "Erase for good" dialog: one student (their id) or 'selected'.
     * Null when it is shut.
     */
    public int|string|null $erasing = null;

    /**
     * The super admin's tick in the erase dialog: "I understand every linked
     * record goes too". Erase with linked records stays off until it is on.
     */
    public bool $eraseLinksConfirmed = false;

    /**
     * The student open in the Quick edit panel - the row's own details
     * (number, name, birth date, RTE, class, board, roll, father and mother) without
     * the full form. Not in the URL: an edit half made is not a link to send.
     */
    public ?int $quickEditingId = null;

    /**
     * What the Quick edit panel holds, keyed as StudentService::quickUpdate()
     * takes it.
     *
     * @var array<string, mixed>
     */
    public array $quick = [];

    /**
     * The "Mark as LWTC" box: one student (their id) or 'selected' for the
     * ticked ones. Null when it is shut.
     */
    public int|string|null $markingLwtc = null;

    /**
     * What the LWTC box holds: the day they are marked and a note.
     *
     * @var array{marked_on: ?string, note: ?string}
     */
    public array $lwtc = ['marked_on' => null, 'note' => null];

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        // A school that renamed the Active code still opens on its Active value.
        if ($this->status === self::ACTIVE) {
            $this->status = $this->defaultStatus();
        }
    }

    /** The Status value the register opens on: the one that works as Active. */
    private function defaultStatus(): string
    {
        $lookups = app(LookupCatalogue::class);

        if (isset($lookups->options('student_status')[self::ACTIVE])) {
            return self::ACTIVE;
        }

        $code = $lookups->firstMappedTo('student_status', self::ACTIVE);

        return $code !== null && isset($lookups->options('student_status')[$code]) ? $code : '';
    }

    public function updated(string $property): void
    {
        // Any filter change starts the list again, or page 4 of a 2-page result
        // shows an empty screen that looks like a bug.
        if (in_array($property, ['search', 'class', 'section', 'stream', 'status', 'list', 'perPage'], true)) {
            $this->resetPage();
            $this->selected = [];
        }
    }

    /** A new class always starts with no section picked. */
    public function updatedClass(): void
    {
        $this->section = null;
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

    public function view(int $id): void
    {
        $this->viewingId = $id;
    }

    public function closeView(): void
    {
        $this->viewingId = null;
    }

    /**
     * Open Quick edit for one row. Somebody given Quick edit only, never a
     * parent, and only a student this person can see - one outside a
     * teacher's classes is simply not found.
     */
    #[Can('students.view:quick-edit')]
    public function openQuickEdit(int $id): void
    {
        abort_unless($this->canQuickEdit(), 403);

        $student = $this->visible()->with(['currentEnrollment', 'father', 'mother'])->findOrFail($id);
        $enrollment = $student->currentEnrollment;

        $this->resetErrorBag();
        $this->viewingId = null;
        $this->quickEditingId = $student->id;
        $this->quick = [
            'admission_no' => $student->admission_no,
            'first_name' => $student->first_name,
            'middle_name' => $student->middle_name,
            'last_name' => $student->last_name,
            'dob' => $student->dob?->toDateString(),
            'is_rte' => (bool) $student->is_rte,
            'board_code' => $student->board_code,
            'school_class_id' => $enrollment?->school_class_id,
            'section_id' => $enrollment?->section_id,
            'roll_no' => $enrollment?->roll_no,
            'father_name' => $student->father?->name,
            'father_mobile' => $student->father?->mobile,
            'mother_name' => $student->mother?->name,
            'mother_mobile' => $student->mother?->mobile,
        ];
    }

    public function closeQuickEdit(): void
    {
        $this->quickEditingId = null;
        $this->quick = [];
        $this->resetErrorBag();
    }

    /** A new class always starts with no section picked. */
    public function updatedQuick(mixed $value, ?string $key = null): void
    {
        if ($key === 'school_class_id') {
            $this->quick['section_id'] = null;
        }
    }

    /**
     * Save the panel: the FormRequest's quick rules on screen first, then
     * StudentService::quickUpdate(), which checks again and refuses what it
     * must (a number another student holds, a section the class does not run).
     */
    #[Can('students.view:quick-edit')]
    public function saveQuickEdit(StudentService $students): void
    {
        abort_unless($this->canQuickEdit() && $this->quickEditingId !== null, 403);

        $student = $this->visible()->findOrFail($this->quickEditingId);

        // Rules, messages and names are the FormRequest's (one source, two
        // surfaces); the panel binds them under "quick.".
        $rules = collect(StudentRequest::quickRules($student, 'quick.'))
            ->mapWithKeys(fn ($rule, $field) => [str_starts_with((string) $field, 'quick.') ? $field : 'quick.'.$field => $rule])
            ->all();

        $this->validate(
            $rules,
            PrefixedRules::messages(StudentRequest::messagesFor() + StudentRequest::admissionNoMessages(), 'quick.'),
            PrefixedRules::attributes(
                array_fill_keys(StudentRequest::QUICK_FIELDS, []),
                StudentRequest::attributeNames() + ['admission_no' => __('admission number'), 'father_name' => __("father's name"), 'mother_name' => __("mother's name")],
                'quick.',
            ),
        );

        // A teacher moves a student only into a class they teach.
        $classId = (int) ($this->quick['school_class_id'] ?? 0);
        $sectionId = ($this->quick['section_id'] ?? null) ? (int) $this->quick['section_id'] : null;

        if ($classId && ! app(TeachingScope::class)->allowsSection(auth()->user(), $classId, $sectionId)) {
            $this->addError('quick.school_class_id', __('You can only put a student in a class you teach.'));

            return;
        }

        $data = array_intersect_key($this->quick, array_flip(StudentRequest::QUICK_FIELDS));
        $data['is_rte'] = (bool) ($data['is_rte'] ?? false);
        $data['school_class_id'] = $classId ?: null;
        $data['section_id'] = $sectionId;

        try {
            $student = $students->quickUpdate($student, $data, auth()->id());
        } catch (ValidationException $e) {
            // The service's keys carry no prefix.
            foreach ($e->validator->errors()->toArray() as $field => $messages) {
                $this->addError('quick.'.$field, $messages[0]);
            }

            return;
        } catch (DomainRefusal $refusal) {
            if ($refusal->field !== null && in_array($refusal->field, StudentRequest::QUICK_FIELDS, true)) {
                $this->addError('quick.'.$refusal->field, $refusal->getMessage());
            } else {
                $this->toastError($refusal->getMessage());
            }

            return;
        }

        $this->closeQuickEdit();
        $this->toast(__('Saved :name.', ['name' => $student->fullName()]));
    }

    /** Quick edit is its own tick (Settings -> Permissions, Login access), never a parent's. */
    public function canQuickEdit(): bool
    {
        return ! $this->isParent() && Gate::allows('students.view:quick-edit');
    }

    /**
     * The boards the school offers (School details), plus the one this
     * student is on when it is not among them - as on the full form, so a
     * select that cannot show the saved value never quietly changes it.
     *
     * @return array<string, string>
     */
    private function quickBoardOptions(Student $student): array
    {
        $school = app(SchoolContext::class)->school();
        $options = $school?->offeredBoards() ?? [];
        $saved = $student->board_code;

        if ($saved && ! isset($options[$saved]) && ($label = app(LookupCatalogue::class)->labelFor('board', $saved))) {
            $options[$saved] = in_array($saved, $school?->offeredBoardCodes() ?? [], true)
                ? __(':value (not in use)', ['value' => $label])
                : __(':value (not given any more)', ['value' => $label]);
        }

        return $options;
    }

    public function confirmDelete(int $id): void
    {
        // Deleting from inside the panel: the panel goes, the dialog stays.
        $this->viewingId = null;
        $this->confirmingId = $id;
    }

    public function cancelDelete(): void
    {
        $this->confirmingId = null;
    }

    #[Can('students.view:delete')]
    public function delete(StudentService $students): void
    {
        // A parent reads their children's records; they do not remove them.
        abort_if($this->isParent(), 403);

        $student = $this->visible()->findOrFail($this->confirmingId);
        $name = $student->fullName();

        $students->delete($student);

        $this->confirmingId = null;
        $this->toast(__(':name has been removed from the student list.', ['name' => $name]));
    }

    /**
     * The heading's tick box: tick every student on this page, or untick them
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

    /** Every student the filters leave, on every page. */
    public function selectAllMatching(): void
    {
        if ($this->canTick()) {
            $this->selected = $this->filtered()->pluck('students.id')->all();
        }
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    /** Open the dialog for one student, or for the ticked ones. */
    public function askErase(?int $id = null): void
    {
        if (! $this->canErase() || ($id === null && $this->selected === [])) {
            return;
        }

        $this->viewingId = null;
        $this->erasing = $id ?? 'selected';
        $this->eraseLinksConfirmed = false;
    }

    public function cancelErase(): void
    {
        $this->erasing = null;
        $this->eraseLinksConfirmed = false;
    }

    /**
     * The super admin's way: every student in the dialog goes, and with the
     * ones that are held, every record linked to them - fees, receipts and
     * their Accounts entries, attendance, marks and the rest.
     */
    #[Can('students.erase')]
    public function eraseWithLinks(StudentErasureService $eraser): void
    {
        abort_unless($this->canErase() && $this->canEraseWithLinks(), 403);

        if (! $this->eraseLinksConfirmed) {
            $this->toastError(__('Tick the box to say you understand, then press Erase with linked records.'));

            return;
        }

        $students = $this->erasingQuery()?->get() ?? collect();
        $held = $eraser->blockers($students->modelKeys());
        $erased = 0;
        $refused = [];

        foreach ($students as $student) {
            try {
                isset($held[$student->id]) ? $eraser->eraseWithLinks($student, auth()->user()) : $eraser->erase($student);
                $erased++;
            } catch (DomainRefusal $e) {
                $refused[] = $student->fullName().': '.$e->getMessage();
            }
        }

        $this->selected = array_values(array_diff(array_map('intval', $this->selected), $this->erasingIds()));
        $this->erasing = null;
        $this->eraseLinksConfirmed = false;
        $this->resetPage();

        if ($erased > 0) {
            $this->toast(trans_choice('{1}1 student erased forever, with all linked records.|[2,*]:count students erased forever, with all linked records.', $erased, ['count' => $erased]));
        }

        if ($refused !== []) {
            $this->toastError(count($refused) === 1 ? $refused[0] : trans_choice('{1}1 student could not be erased.|[2,*]:count students could not be erased.', count($refused), ['count' => count($refused)]));
        }
    }

    /** Whether this person may erase students together with every linked record: the super admin only. */
    public function canEraseWithLinks(): bool
    {
        return app(StudentErasureService::class)->mayEraseWithLinks(auth()->user());
    }

    /**
     * Erase for good every student in the dialog that nothing else holds;
     * the rest are left as they are and named in the dialog beforehand.
     */
    #[Can('students.erase')]
    public function erase(StudentErasureService $eraser): void
    {
        abort_unless($this->canErase(), 403);

        $erased = 0;
        $refused = [];

        foreach ($this->erasingQuery()?->get() ?? [] as $student) {
            try {
                $eraser->erase($student);
                $erased++;
            } catch (DomainRefusal $e) {
                $refused[] = $e->getMessage();
            }
        }

        $this->selected = array_values(array_diff(array_map('intval', $this->selected), $this->erasingIds()));
        $this->erasing = null;
        $this->resetPage();

        if ($erased > 0) {
            $this->toast(trans_choice('{1}1 student erased forever.|[2,*]:count students erased forever.', $erased, ['count' => $erased]));
        }

        if ($refused !== []) {
            $this->toastError(count($refused) === 1 ? $refused[0] : trans_choice('{1}1 student could not be erased.|[2,*]:count students could not be erased.', count($refused), ['count' => count($refused)]));
        }
    }

    /** Whether rows carry a tick box: for erasing, or for marking LWTC. */
    public function canTick(): bool
    {
        return $this->canErase() || $this->canMarkLwtc();
    }

    /**
     * Whether this person may mark students LWTC (left without a TC):
     * Settings -> Permissions gives `students.lwtc`; never a parent.
     */
    public function canMarkLwtc(): bool
    {
        return ! $this->isParent() && Gate::allows('students.lwtc');
    }

    /** Open the LWTC box for one student, or for the ticked ones. */
    public function askLwtc(?int $id = null): void
    {
        if (! $this->canMarkLwtc() || ($id === null && $this->selected === [])) {
            return;
        }

        $this->resetErrorBag();
        $this->viewingId = null;
        $this->markingLwtc = $id ?? 'selected';
        $this->lwtc = ['marked_on' => now()->toDateString(), 'note' => null];
    }

    public function cancelLwtc(): void
    {
        $this->markingLwtc = null;
        $this->lwtc = ['marked_on' => null, 'note' => null];
        $this->resetErrorBag();
    }

    /**
     * Mark the students in the box LWTC (LwtcService::mark). They leave this
     * list and go to Fees -> LWTC students. Only those this person can see,
     * and not those already LWTC.
     */
    #[Can('students.lwtc')]
    public function markLwtc(LwtcService $service): void
    {
        abort_unless($this->canMarkLwtc() && $this->markingLwtc !== null, 403);

        $this->validate(self::lwtcRules(), [
            'lwtc.marked_on.before_or_equal' => __('The date cannot be after today.'),
        ], [
            'lwtc.marked_on' => __('date marked'),
            'lwtc.note' => __('note'),
        ]);

        $ids = $this->lwtcQuery()?->pluck('students.id')->map(fn ($id) => (int) $id)->all() ?? [];

        if ($ids === []) {
            $this->cancelLwtc();
            $this->toastError(__('No student here can be marked LWTC. They may be LWTC already.'));

            return;
        }

        $note = trim((string) ($this->lwtc['note'] ?? ''));

        try {
            $count = $service->mark($ids, (string) $this->lwtc['marked_on'], $note === '' ? null : $note, (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->selected = array_values(array_diff(array_map('intval', $this->selected), $this->lwtcIds()));
        $this->cancelLwtc();
        $this->resetPage();

        $this->toast(trans_choice('{0}No student was marked LWTC.|{1}1 student marked LWTC. Find them on Student fees → LWTC students.|[2,*]:count students marked LWTC. Find them on Student fees → LWTC students.', $count, ['count' => $count]));
    }

    /**
     * The LWTC box's rules: a date that has come (today by default) and an
     * optional short note.
     *
     * @return array<string, list<string>>
     */
    public static function lwtcRules(): array
    {
        return [
            'lwtc.marked_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'lwtc.note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return list<int> the students the LWTC box is about */
    private function lwtcIds(): array
    {
        return match (true) {
            $this->markingLwtc === null => [],
            $this->markingLwtc === 'selected' => array_values(array_unique(array_map('intval', $this->selected))),
            default => [(int) $this->markingLwtc],
        };
    }

    /** @return Builder<Student>|null those of them this person can see that can be marked */
    private function lwtcQuery(): ?Builder
    {
        $ids = $this->lwtcIds();

        // Not those LWTC already, nor one who left with a TC (LwtcService skips them).
        return $ids === [] ? null : $this->notLwtc($this->visible()->whereKey($ids))
            ->where(fn ($q) => $q->whereNull('students.status')->orWhere('students.status', '!=', 'TRANSFERRED'))
            ->orderBy('first_name')->orderBy('last_name');
    }

    /**
     * Who the LWTC box names: the first few by name, and how many in all.
     *
     * @return array{students: Collection<int, Student>, count: int, already: int}|null
     */
    private function lwtcPlan(): ?array
    {
        if (! $this->canMarkLwtc() || ! $query = $this->lwtcQuery()) {
            return null;
        }

        $count = (clone $query)->count();

        return [
            'students' => $query->limit(8)->get(),
            'count' => $count,
            // Ticked but LWTC already (or out of sight): left as they are.
            'already' => max(0, count($this->lwtcIds()) - $count),
        ];
    }

    /**
     * @param  Builder<Student>  $query
     * @return Builder<Student> without the students marked LWTC
     */
    private function notLwtc(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('students.status')->orWhere('students.status', '!=', self::LWTC));
    }

    /** The LWTC student "Make active again" is asking about. */
    public ?int $reactivatingLwtc = null;

    /** Ask before making an LWTC student active again (the row menu). */
    public function askReactivateLwtc(int $id): void
    {
        if (! $this->canMarkLwtc()) {
            return;
        }

        $student = $this->visible()->whereKey($id)->first();

        if ($student === null || $student->status !== self::LWTC) {
            return;
        }

        $this->reactivatingLwtc = $student->id;
    }

    public function cancelReactivateLwtc(): void
    {
        $this->reactivatingLwtc = null;
    }

    /**
     * Make an LWTC student active again - a mistake, or the child came back
     * (owner 2026-11-12). The same as Make active again on Fees -> LWTC
     * students: the status they had comes back, the due and the receipts
     * stay there under Made active again.
     */
    #[Can('students.lwtc')]
    public function reactivateLwtc(LwtcService $service): void
    {
        abort_unless($this->canMarkLwtc(), 403);

        $student = $this->reactivatingLwtc ? $this->visible()->whereKey($this->reactivatingLwtc)->first() : null;
        $this->reactivatingLwtc = null;

        if ($student === null || $student->status !== self::LWTC) {
            return;
        }

        // A student made LWTC before the list followed the status has no row yet.
        $row = LwtcStudent::query()->where('student_id', $student->id)->first();

        if ($row === null || ! $row->isOpen()) {
            $service->follow($student);
            $row = LwtcStudent::query()->where('student_id', $student->id)->first();
        }

        try {
            $service->reactivate($row, (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->toastError(__($refusal->getMessage()));

            return;
        }

        $this->toast(__(':name is active again and is back on the Students list.', ['name' => $student->fullName()]));
    }

    /** Show the LWTC students: pick the (first) status that works as LWTC. */
    public function showLwtc(): void
    {
        if ($code = $this->lwtcStatusCode()) {
            $this->status = $code;
            $this->selected = [];
            $this->resetPage();
        }
    }

    /** The Status value that works as LWTC (Settings -> Lists), if any. */
    private function lwtcStatusCode(): ?string
    {
        $code = app(LookupCatalogue::class)->firstMappedTo('student_status', self::LWTC);

        // Only one the Status filter offers, or picking it would show nothing.
        return $code !== null && isset(app(LookupCatalogue::class)->options('student_status')[$code]) ? $code : null;
    }

    /** Whether this person may erase students for good: the admin. */
    public function canErase(): bool
    {
        return ! $this->isParent() && Gate::allows('students.erase');
    }

    /** @return list<int> the students the erase dialog is about */
    private function erasingIds(): array
    {
        return match (true) {
            $this->erasing === null => [],
            $this->erasing === 'selected' => array_values(array_unique(array_map('intval', $this->selected))),
            default => [(int) $this->erasing],
        };
    }

    /** @return Builder<Student>|null those of them this person can see */
    private function erasingQuery(): ?Builder
    {
        $ids = $this->erasingIds();

        return $ids === [] ? null : $this->visible()->whereKey($ids)->orderBy('first_name')->orderBy('last_name');
    }

    public function confirmRenumber(): void
    {
        $this->renumbering = $this->canRenumber();
    }

    public function cancelRenumber(): void
    {
        $this->renumbering = false;
    }

    /**
     * Roll numbers 1..n for the chosen section, in name order - closes the
     * gaps a TC leaves mid-session (RollNumberService).
     */
    #[Can('students.view:edit')]
    public function renumber(RollNumberService $rolls): void
    {
        $this->renumbering = false;
        abort_unless($this->canRenumber(), 403);

        try {
            $count = $rolls->renumber($this->class, $this->section);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(trans_choice('{0}No students to number.|{1}1 student given a roll number.|[2,*]:count students given roll numbers 1 to :count, in name order.', $count, ['count' => $count]));
    }

    /**
     * One section at a time: a class that runs sections needs one picked,
     * since each section counts from 1. Staff who may edit students only,
     * and a teacher only for a section they teach.
     */
    public function canRenumber(): bool
    {
        if (! $this->class || $this->isParent() || ! Gate::allows('students.view:edit')) {
            return false;
        }

        $sections = SchoolClass::query()->with('sections')->find($this->class)?->sections->where('pivot.is_active', true);

        if ($sections === null || ($this->section === null && $sections->isNotEmpty())) {
            return false;
        }

        if ($this->section !== null && ! $sections->contains('id', $this->section)) {
            return false;
        }

        return app(TeachingScope::class)->allowsSection(auth()->user(), $this->class, $this->section);
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'class', 'section', 'stream', 'list']);
        $this->status = $this->defaultStatus();
        $this->resetPage();
    }

    /**
     * The Stream dropdown: id => name, active values in the list's order.
     *
     * @return array<int, string>
     */
    private function streamOptions(): array
    {
        $lookups = app(LookupCatalogue::class);
        $options = [];

        foreach ($lookups->options('stream') as $code => $name) {
            $options[$lookups->id('stream', (string) $code)] = $name;
        }

        return $options;
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->class !== null || $this->stream !== null || $this->status !== $this->defaultStatus() || $this->list !== '';
    }

    /**
     * The students on screen - every page of them, not only this one - as an
     * Excel workbook with their parents (StudentExportService).
     */
    public function export(StudentExportService $export): StreamedResponse
    {
        abort_unless(Gate::allows('students.export'), 403);

        return $export->download($this->sorted(), 'students-'.now()->format('Y-m-d').'.xlsx');
    }

    private function isParent(): bool
    {
        return app(ParentScope::class)->isParent(auth()->user()) && ! app(TeachingScope::class)->seesEverything(auth()->user());
    }

    /**
     * Every student this person may see, in the session picked in the top
     * bar only: a student with no enrolment in that session is not on its
     * register, for the office as much as for a teacher (owner, 2026-12-06).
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
     * Students on one Status value. A row saved before statuses became a list
     * has no status_id yet; its built-in status column still says what it is.
     *
     * @param  Builder<Student>  $query
     * @return Builder<Student>
     */
    private function withStatus(Builder $query, string $code): Builder
    {
        $lookups = app(LookupCatalogue::class);
        $behaviour = $lookups->mapsTo('student_status', $code);

        return $query->where(fn ($q) => $q->where('students.status_id', $lookups->find('student_status', $code))
            ->when($behaviour !== null, fn ($q) => $q->orWhere(
                fn ($q) => $q->whereNull('students.status_id')->where('students.status', $behaviour),
            )));
    }

    /**
     * The register as the filters leave it. With no Status picked, students
     * marked LWTC are left out: they have their own list (Fees -> LWTC
     * students) and are found here only by picking LWTC under Status.
     * `$lwtcOnly` asks for just those left out, to say how many there are.
     *
     * @return Builder<Student>
     */
    private function filtered(bool $lwtcOnly = false): Builder
    {
        return $this->visible()
            ->search($this->search)
            ->when($this->status !== '', fn ($q) => $this->withStatus($q, $this->status))
            ->when($this->status === '' && ! $lwtcOnly, fn ($q) => $this->notLwtc($q))
            ->when($this->status === '' && $lwtcOnly, fn ($q) => $q->where('students.status', self::LWTC))
            ->when($this->class, fn ($q) => $q->whereHas(
                'currentEnrollment',
                fn ($e) => $e->where('school_class_id', $this->class)
                    ->when($this->section, fn ($e) => $e->where('section_id', $this->section)),
            ))
            ->when($this->stream, fn ($q) => $q->whereHas(
                'currentEnrollment',
                fn ($e) => $e->where('stream_id', $this->stream),
            ))
            ->when(in_array($this->list, self::LISTS, true), fn ($q) => $this->onList($q));
    }

    /**
     * The register in the order the headings ask for. Class, roll and father
     * are read through subqueries rather than joins, so the filters above -
     * whereHas and all - are untouched. Blank values go last either way, and
     * the name breaks every tie, so a page never reshuffles between loads.
     *
     * @return Builder<Student>
     */
    private function sorted(): Builder
    {
        $query = $this->filtered();
        $dir = $this->dir === 'desc' ? 'desc' : 'asc';
        $sessionId = app(SchoolContext::class)->sessionId() ?? 0;

        $enrolment = fn (string $column) => Enrollment::query()
            ->selectRaw($column)
            ->whereColumn('enrollments.student_id', 'students.id')
            ->where('enrollments.academic_session_id', $sessionId)
            ->limit(1);

        $blankLast = fn (Builder $query, $sub): Builder => $query
            ->orderByRaw('('.$sub->toSql().') IS NULL', $sub->getBindings())
            ->orderBy($sub, $dir);

        match (in_array($this->sort, self::SORTS, true) ? $this->sort : 'admission') {
            // The letters first, then the number as a number: 999 before 1000.
            'admission' => $query
                ->orderByRaw("regexp_replace(students.admission_no, '[0-9]+$', '') {$dir}")
                ->orderByRaw("cast(regexp_substr(students.admission_no, '[0-9]+$') as unsigned) {$dir}")
                ->orderBy('students.admission_no', $dir),
            // Class order, then section, then roll within it.
            'class' => $blankLast(
                $blankLast($query, $enrolment('(select sequence from school_classes where school_classes.id = enrollments.school_class_id)'))
                    ->orderBy($enrolment('(select name from sections where sections.id = enrollments.section_id)'), $dir),
                $enrolment("cast(nullif(enrollments.roll_no, '') as unsigned)"),
            ),
            // Numbers as numbers: 2 before 10.
            'roll' => $blankLast($query, $enrolment("cast(nullif(enrollments.roll_no, '') as unsigned)")),
            'father' => $blankLast($query, Guardian::query()
                ->select('name')
                ->whereColumn('guardians.family_id', 'students.family_id')
                ->where('relationship_id', app(LookupCatalogue::class)->id('relationship', 'FATHER'))
                ->limit(1)),
            // In the order the board list keeps its values (Settings -> Lists).
            'board' => $blankLast($query, Lookup::query()->select('sort_order')->whereColumn('lookups.id', 'students.board_id')->limit(1)),
            // In the order the school keeps its statuses, not A to Z.
            'status' => $query->orderBy(Lookup::query()->select('sort_order')->whereColumn('lookups.id', 'students.status_id')->limit(1), $dir),
            default => null,
        };

        // The name last, so it orders the name sort and breaks every other tie.
        $nameDir = $this->sort === 'name' ? $dir : 'asc';

        return $query->orderBy('students.first_name', $nameDir)
            ->orderBy('students.last_name', $nameDir)
            ->orderBy('students.id');
    }

    /**
     * RTE: admitted under the RTE quota (School details) - ticked on the form, or given RTE as
     * the fee concession, which is the same child said another way. Siblings: a brother or sister is on
     * the register too - the family has another student. Concession: one noted
     * on the admission form, or one the fee module has granted and approved
     * this session.
     *
     * @param  Builder<Student>  $query
     */
    private function onList(Builder $query): void
    {
        match ($this->list) {
            'RTE' => $query->where(fn ($q) => $q
                ->where('is_rte', true)
                ->when(
                    app(LookupCatalogue::class)->find('concession_type', 'RTE'),
                    fn ($q, $rte) => $q->orWhere('concession_type_id', $rte),
                )),
            'SIBLINGS' => $query->whereNotNull('family_id')->whereExists(
                fn ($other) => $other->selectRaw('1')->from('students as sibling')
                    ->whereColumn('sibling.family_id', 'students.family_id')
                    ->whereColumn('sibling.id', '!=', 'students.id')
                    ->whereNull('sibling.deleted_at'),
            ),
            'CONCESSION' => $query->where(fn ($q) => $q
                ->whereNotNull('concession_type_id')
                ->orWhereHas('feeConcessionGrants', fn ($g) => $g->live())),
        };
    }

    /**
     * The erase dialog's two lists: who will go, and who stays and why.
     *
     * @return array{erase: Collection<int, Student>, keep: Collection<int, array{student: Student, held: list<string>, rows: list<array{label: string, table: string, count: int}>}>}|null
     */
    private function erasingPlan(): ?array
    {
        if (! $this->canErase() || ! $query = $this->erasingQuery()) {
            return null;
        }

        $students = $query->get();
        $rows = app(StudentErasureService::class)->holdings($students->modelKeys());

        return [
            'erase' => $students->reject(fn (Student $s) => isset($rows[$s->id]))->values(),
            'keep' => $students->filter(fn (Student $s) => isset($rows[$s->id]))
                ->map(fn (Student $s) => [
                    'student' => $s,
                    'held' => array_values(array_unique(array_column($rows[$s->id], 'label'))),
                    'rows' => $rows[$s->id],
                ])->values(),
        ];
    }

    /**
     * The "Show me how" walk-through, in the order a first-time clerk works.
     *
     * Each balloon names a real thing on the page (`data-guide`). A balloon
     * about a button this person is not given is left out, so the guide never
     * talks about something they cannot press; one whose thing is just not on
     * screen now - the row menu on an empty list - is skipped by the guide.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $isParent = $this->isParent();
        $canAdd = ! $isParent && Gate::allows('students.view:add');
        $canEdit = Gate::allows('students.view:edit');

        // What else the row menu holds for this person, one sentence each.
        $more = array_filter([
            ! $isParent && Gate::allows('students.tc') ? __('Transfer certificate opens the student\'s TC to print.') : null,
            ! $isParent && Gate::allows('students.character') ? __('Character certificate opens the certificate for this session.') : null,
            $this->canMarkLwtc() ? __('Mark as LWTC is for a student who left without a TC. They move to Student fees → LWTC students.') : null,
            ! $isParent && Gate::allows('students.view:delete') ? __('Delete takes the student off the list after asking you. The record is kept and can be brought back.') : null,
        ]);

        return array_values(array_filter([
            [
                'target' => '[data-guide="filters"]',
                'title' => __('Pick a class'),
                'body' => __('Choose a Class, then a Section, to see only those students. The list opens on Active students; pick All under Status to see every student. Clear brings back the Active list.'),
            ],
            [
                'target' => '[data-guide="search"]',
                'title' => __('Find a student'),
                'body' => __('Type a name or an admission number here. The list changes as you type.'),
            ],
            [
                'target' => '[data-guide="row-actions"]',
                'title' => __('Open a student'),
                'body' => match (true) {
                    $this->canQuickEdit() && $canEdit => __('Click a row to see the whole record on the side. Actions has View, Quick edit for a few details, and Edit for the full form.'),
                    $this->canQuickEdit() => __('Click a row to see the whole record on the side. Actions has View, and Quick edit for a few details.'),
                    $canEdit => __('Click a row to see the whole record on the side. Actions has View, and Edit for the full form.'),
                    default => __('Click a row, or View under Actions, to see the whole record on the side.'),
                },
            ],
            $more !== [] ? [
                'target' => '[data-guide="row-actions"]',
                'title' => __('More in Actions'),
                'body' => implode(' ', $more),
            ] : null,
            // Only once a class and its section are picked, as the button is.
            $this->canRenumber() ? [
                'target' => '[data-guide="renumber"]',
                'title' => __('Redo roll numbers'),
                'body' => __('Redo roll numbers gives the students of this section numbers 1, 2, 3 by name. You see the new list before anything is saved.'),
            ] : null,
            // One balloon for the tick boxes, whatever they are for here.
            $this->canErase() ? [
                'target' => '[data-guide="tick"]',
                'title' => __('Erase for good'),
                'body' => $this->canMarkLwtc()
                    ? __('Select students, then press Erase selected forever. A box shows who will be erased and who must stay. This cannot be undone. Mark selected as LWTC moves those who left without a TC to Student fees → LWTC students.')
                    : __('Select students, then press Erase selected forever. A box shows who will be erased and who must stay. This cannot be undone.'),
            ] : null,
            ! $this->canErase() && $this->canMarkLwtc() ? [
                'target' => '[data-guide="tick"]',
                'title' => __('Mark many as LWTC'),
                'body' => __('Select the students who left without a TC, then press Mark selected as LWTC. They leave this list and go to Student fees → LWTC students.'),
            ] : null,
            ! $isParent && Gate::allows('students.incomplete') ? [
                'target' => '[data-guide="incomplete"]',
                'title' => __('What is still missing'),
                'body' => __('Incomplete data counts, class by class, the students whose record still lacks a detail.'),
            ] : null,
            $canAdd ? [
                'target' => '[data-guide="new-admission"]',
                'title' => __('Add a new student'),
                'body' => __('Press New admission and fill in the form. The student then shows in this list.'),
            ] : null,
            $canAdd && $canEdit && app(TeachingScope::class)->seesEverything(auth()->user()) ? [
                'target' => '[data-guide="import"]',
                'title' => __('Add many at once'),
                'body' => __('Import reads an Excel sheet. It adds new students and changes the ones already here.'),
            ] : null,
            Gate::allows('students.export') ? [
                'target' => '[data-guide="export"]',
                'title' => __('Get the list in Excel'),
                'body' => __('Export to Excel saves every student in this list, with their parents, as a sheet.'),
            ] : null,
        ]));
    }

    /**
     * The walk-through of the side panel that shows one student. Only the
     * buttons this person has are explained.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function viewGuideSteps(): array
    {
        $isParent = $this->isParent();

        return array_values(array_filter([
            [
                'title' => __('One student\'s record'),
                'body' => __('Everything about the student is here: school, personal details, parents, address and documents. You can only read it here.'),
            ],
            [
                'target' => '[data-guide="drawer-parents"]',
                'title' => __('Parents'),
                'body' => __('Press a mobile number to call it, or an email to write to it. A brother or sister below opens in this same panel.'),
            ],
            [
                'target' => '[data-guide="drawer-documents"]',
                'title' => __('Documents'),
                'body' => __('Press a document to open it in a new tab.'),
            ],
            Gate::allows('students.view:edit') ? [
                'target' => '[data-guide="drawer-edit"]',
                'title' => __('Change the record'),
                'body' => __('Edit record opens the full form. Your changes count once you save there.'),
            ] : null,
            ! $isParent && Gate::allows('students.tc') ? [
                'target' => '[data-guide="drawer-tc"]',
                'title' => __('Transfer certificate'),
                'body' => __('Opens the student\'s TC to print. If there is none yet, one is made from this record.'),
            ] : null,
            ! $isParent && Gate::allows('students.character') ? [
                'target' => '[data-guide="drawer-character"]',
                'title' => __('Character certificate'),
                'body' => __('Opens this session\'s character certificate, or the form to give one.'),
            ] : null,
            ! $isParent && Gate::allows('students.view:delete') ? [
                'target' => '[data-guide="drawer-remove"]',
                'title' => __('Remove student'),
                'body' => __('Takes the student off the list. It asks you first. The record is kept, not erased, and can be brought back.'),
            ] : null,
        ]));
    }

    /**
     * The walk-through of the Quick edit panel.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function quickEditGuideSteps(): array
    {
        return array_values(array_filter([
            [
                'target' => '[data-guide="quick-student"]',
                'title' => __('Name and number'),
                'body' => __('Change the admission number only to fix a mistake. Write the name just as it is on the birth certificate.'),
            ],
            [
                'target' => '[data-guide="quick-class"]',
                'title' => __('Class, section and roll'),
                'body' => __('Pick the class first; its sections then show. Picking a new class clears the section.'),
            ],
            [
                'target' => '[data-guide="quick-parents"]',
                'title' => __('Parents'),
                'body' => __('A change here changes the parent for every brother and sister too.'),
            ],
            [
                'target' => '[data-guide="quick-save"]',
                'title' => __('Save or cancel'),
                'body' => __('Save keeps the changes and closes the panel. Pressing Enter in a box does the same. Cancel closes it and changes nothing.'),
            ],
            Gate::allows('students.view:edit') ? [
                'target' => '[data-guide="quick-full"]',
                'title' => __('Everything else'),
                'body' => __('Open full form shows every detail of the student.'),
            ] : null,
        ]));
    }

    /**
     * The walk-through of the box that asks before a student is removed.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function removeGuideSteps(): array
    {
        return [
            [
                'title' => __('Remove a student'),
                'body' => __('This takes the student off the list. Nothing is erased: a TC or a fee receipt may need the record years from now.'),
            ],
            [
                'target' => '[data-guide="remove-confirm"]',
                'title' => __('Remove student'),
                'body' => __('Press Remove student to take them off the list. The record can be brought back later.'),
            ],
            [
                'target' => '[data-guide="remove-cancel"]',
                'title' => __('Changed your mind?'),
                'body' => __('Cancel closes this box and changes nothing.'),
            ],
        ];
    }

    /**
     * The walk-through of the box that shows new roll numbers before saving.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function renumberGuideSteps(): array
    {
        return [
            [
                'title' => __('New roll numbers'),
                'body' => __('The students of this section get numbers 1, 2, 3 by first name, then surname. Students who have left keep their old number.'),
            ],
            [
                'target' => '[data-guide="renumber-list"]',
                'title' => __('Check the new order'),
                'body' => __('New is the number they get, Now is the number they have. A number that changes is shown in a different colour.'),
            ],
            [
                'target' => '[data-guide="renumber-save"]',
                'title' => __('Save or cancel'),
                'body' => __('Save new numbers puts them in place. Cancel keeps the numbers as they are.'),
            ],
        ];
    }

    /**
     * The walk-through of the box that asks before students are erased.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function eraseGuideSteps(): array
    {
        return [
            [
                'title' => __('Erase forever'),
                'body' => __('Erasing deletes the record, its documents and its photograph for good. It cannot be undone.'),
            ],
            [
                'target' => '[data-guide="erase-keep"]',
                'title' => __('Who must stay'),
                'body' => __('A student linked to other records, like fees or marks, cannot be erased. Use Remove for them instead.'),
            ],
            [
                'target' => '[data-guide="erase-confirm"]',
                'title' => __('Erase or cancel'),
                'body' => __('Press Erase forever only if you are sure. Cancel closes this box and erases nothing.'),
            ],
        ];
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        // find(), not findOrFail(): a student removed meanwhile just shuts the panel.
        $quickEditing = $this->quickEditingId && $this->canQuickEdit()
            ? $this->visible()->find($this->quickEditingId)
            : null;

        $options = app(ClassSectionOptions::class);

        $students = $this->sorted()
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'currentEnrollment.stream', 'father', 'photo'])
            ->paginate($this->perPage);

        return view('livewire.student-list', [
            'students' => $students,
            'guide' => $this->guideSteps(),
            // The panels' and boxes' own walk-throughs, only while one is open.
            'viewGuide' => $this->viewingId ? $this->viewGuideSteps() : [],
            'quickGuide' => $quickEditing ? $this->quickEditGuideSteps() : [],
            'removeGuide' => $this->confirmingId ? $this->removeGuideSteps() : [],
            'renumberGuide' => $this->renumbering ? $this->renumberGuideSteps() : [],
            'eraseGuide' => $this->eraseGuideSteps(),
            // A teacher picks only the classes and sections they teach.
            'classes' => $options->classes(auth()->user()),
            'sections' => $options->sections($this->class, auth()->user()),
            'teachesOnly' => ! app(TeachingScope::class)->seesEverything(auth()->user()),
            'isParent' => $this->isParent(),
            'statuses' => app(LookupCatalogue::class)->options('student_status'),
            'streams' => $this->streamOptions(),
            'lists' => [
                'RTE' => __('RTE students'),
                'SIBLINGS' => __('Students with brothers or sisters'),
                'CONCESSION' => __('Students with a fee discount'),
            ],
            'renumberOrder' => $this->renumbering && $this->canRenumber()
                ? app(RollNumberService::class)->inNameOrder($this->class, $this->section)
                : null,
            'canErase' => $this->canErase(),
            'canEraseWithLinks' => $this->canErase() && $this->canEraseWithLinks(),
            'canTick' => $this->canTick(),
            'canMarkLwtc' => $this->canMarkLwtc(),
            'lwtcPlan' => $this->lwtcPlan(),
            'reactivateStudent' => $this->reactivatingLwtc && $this->canMarkLwtc() ? $this->visible()->find($this->reactivatingLwtc) : null,
            // Students left off this view because they are LWTC, so the
            // count never hides that they exist (picking LWTC shows them).
            'hiddenLwtc' => $this->status === '' ? $this->filtered(true)->count() : 0,
            'lwtcStatus' => $this->lwtcStatusCode(),
            'lwtcListUrl' => Route::has('fees.lwtc') && Gate::allows('students.lwtc') ? route('fees.lwtc') : null,
            'canQuickEdit' => $this->canQuickEdit(),
            'quickEditing' => $quickEditing,
            'quickSections' => $quickEditing ? $options->sections((int) ($this->quick['school_class_id'] ?? 0), auth()->user()) : [],
            'quickBoards' => $quickEditing ? $this->quickBoardOptions($quickEditing) : [],
            'erasePlan' => $this->erasingPlan(),
            'confirming' => $this->confirmingId ? $this->visible()->find($this->confirmingId) : null,
            // find(), not findOrFail(): a stale ?student= in a bookmark for a
            // removed record just leaves the panel closed.
            'viewing' => $this->viewingId
                ? $this->visible()->with([
                    'currentEnrollment.schoolClass', 'currentEnrollment.section', 'guardians', 'documents', 'photo', 'family',
                    'familyMembers.currentEnrollment.schoolClass', 'familyMembers.currentEnrollment.section', 'familyMembers.photo',
                ])
                    ->find($this->viewingId)
                : null,
        ]);
    }
}
