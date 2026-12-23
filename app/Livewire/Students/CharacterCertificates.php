<?php

namespace App\Livewire\Students;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\CharacterCertificate;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Services\CharacterCertificateService;
use App\Services\DocumentNumberService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Printing\CharacterCertificateLayout;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Character certificates (M14-04), kept simple (owner, 2026-12-12): pick the
 * Class and Section, press Issue beside a student, check the wording and the
 * preview, issue it, print it. An issued one can be changed with Edit and
 * keeps its number. Below, the register of every certificate, to search later.
 *
 * Holds what is on the form and nothing else; every rule is
 * CharacterCertificateService's, which the print routes share.
 */
class CharacterCertificates extends Component
{
    use InteractsWithToasts, WithPagination;

    // ------------------------------------------------------------ the register

    /** The columns a heading can sort the register by (register()). */
    private const SORTS = ['number', 'student', 'class', 'issued', 'status'];

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = '';

    #[Url]
    public ?int $class = null;

    /** A section of the chosen class; none until a class is picked. */
    #[Url]
    public ?int $section = null;

    /** The column the register is sorted by, one of SORTS. Newest number first. */
    #[Url]
    public string $sort = 'number';

    #[Url]
    public string $dir = 'desc';

    // ------------------------------------------------------ finding a student

    public ?int $findClass = null;

    public ?int $findSection = null;

    // --------------------------------------------------------------- issuing

    /** The student whose certificate is being issued, in the side panel. */
    #[Url(as: 'student')]
    public ?int $studentId = null;

    public string $conduct = '';

    public string $remarks = '';

    /** The wording with its {tokens}, for this certificate only. */
    public string $body = '';

    /** Y-m-d; from their TC when they have one. */
    public string $leavingDate = '';

    /** Y-m-d; today unless typed. */
    public string $issueDate = '';

    public bool $confirmingIssue = false;

    /** The open certificate is being changed. */
    public bool $editing = false;

    public bool $confirmingEdit = false;

    /** An issued certificate open in the side panel. */
    #[Url(as: 'certificate')]
    public ?int $certificateId = null;

    public ?int $cancellingId = null;

    public string $cancelReason = '';

    public function mount(CharacterCertificateService $certificates): void
    {
        abort_unless(auth()->user()?->can('students.character') && ! $certificates->isParent(auth()->user()), 403);

        if ($this->status !== '' && ! in_array($this->status, CharacterCertificate::STATUSES, true)) {
            $this->status = '';
        }

        if ($this->studentId) {
            $this->openForStudent($this->studentId, $certificates);
        } elseif ($this->certificateId) {
            $this->open($this->certificateId);
        }
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'status', 'class', 'section'], true)) {
            $this->resetPage();
        }
    }

    /** A new class always starts with no section picked. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function updatedFindClass(): void
    {
        $this->findSection = null;
    }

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
        $this->reset(['search', 'status', 'class', 'section']);
        $this->resetPage();
    }

    // ============================================================ one student

    /** Open the issue form for a student: their date of leaving from their TC, the school's closing line. */
    #[Can('students.character:add')]
    public function start(int $studentId, CharacterCertificateService $certificates): void
    {
        $student = $this->studentInScope($studentId);

        if ($student === null) {
            $this->toastError(__('That student was not found.'));

            return;
        }

        $live = $certificates->liveFor($student, $certificates->enrollmentFor($student)?->academic_session_id);

        if ($live) {
            $this->open($live->id);

            return;
        }

        $this->reset(['certificateId', 'confirmingIssue', 'editing', 'confirmingEdit']);
        $this->resetValidation();
        $this->studentId = $student->id;
        // Not filled in for them: conduct is a judgement somebody makes.
        $this->conduct = '';
        $template = $certificates->template();
        $this->body = $template['body'];
        $this->remarks = $template['closing'];
        $this->leavingDate = (string) $certificates->leavingDateFor($student);
        $this->issueDate = today()->toDateString();
    }

    /** Ask before issuing: it takes the next number, and cannot be changed after. */
    #[Can('students.character:add')]
    public function confirmIssue(): void
    {
        $this->resetValidation();

        if ($this->conduct === '') {
            $this->addError('conduct', __('Pick the student’s conduct.'));

            return;
        }

        $this->confirmingIssue = true;
    }

    #[Can('students.character:add')]
    public function issue(CharacterCertificateService $certificates): void
    {
        $student = $this->studentId ? $this->studentInScope($this->studentId) : null;

        if ($student === null) {
            $this->confirmingIssue = false;

            return;
        }

        $issued = $this->attempt(fn () => $certificates->issue($student, $this->form(), auth()->user()));

        $this->confirmingIssue = false;

        if (! $issued) {
            return;
        }

        $this->open($issued->id);
        $this->toast(__('Certificate :number issued to :name. Print it from here.', ['number' => $issued->number, 'name' => $student->fullName()]));
    }

    /** Open an issued certificate in the side panel. */
    public function open(int $id): void
    {
        $certificate = app(CharacterCertificateService::class)->visibleTo(auth()->user())->find($id);

        $this->reset(['studentId', 'conduct', 'remarks', 'body', 'leavingDate', 'issueDate', 'confirmingIssue', 'editing', 'confirmingEdit']);
        $this->certificateId = $certificate?->id;
        $this->resetValidation();
    }

    public function close(): void
    {
        $this->reset(['studentId', 'certificateId', 'conduct', 'remarks', 'body', 'leavingDate', 'issueDate', 'confirmingIssue', 'editing', 'confirmingEdit']);
        $this->resetValidation();
    }

    /** Put the usual last line back after changing it for this one certificate. */
    public function resetRemarks(CharacterCertificateService $certificates): void
    {
        $this->remarks = $certificates->template()['closing'];
    }

    /** Put the usual wording back after changing it for this one certificate. */
    public function resetBody(CharacterCertificateService $certificates): void
    {
        $this->body = $certificates->template()['body'];
    }

    // ============================================================ changing one

    /** Open the edit form on the certificate in the side panel, filled from it. */
    #[Can('students.character:edit')]
    public function startEdit(CharacterCertificateService $certificates): void
    {
        $certificate = $this->openCertificate($certificates);

        if ($certificate === null || $certificate->isCancelled()) {
            return;
        }

        $form = $certificates->formFor($certificate);
        $this->conduct = $form['conduct'];
        $this->remarks = $form['remarks'];
        $this->body = $form['body'];
        $this->leavingDate = $form['leaving_date'];
        $this->issueDate = $form['issue_date'];
        $this->editing = true;
        $this->resetValidation();
    }

    public function cancelEdit(): void
    {
        $this->reset(['conduct', 'remarks', 'body', 'leavingDate', 'issueDate', 'editing', 'confirmingEdit']);
        $this->resetValidation();
    }

    #[Can('students.character:edit')]
    public function confirmEdit(): void
    {
        $this->resetValidation();

        if ($this->conduct === '') {
            $this->addError('conduct', __('Pick the student’s conduct.'));

            return;
        }

        if (trim($this->body) === '') {
            $this->addError('body', __('Write the certificate’s wording. Press “Use the usual wording” to start again.'));

            return;
        }

        $this->confirmingEdit = true;
    }

    #[Can('students.character:edit')]
    public function saveEdit(CharacterCertificateService $certificates): void
    {
        $this->confirmingEdit = false;
        $certificate = $this->openCertificate($certificates);

        if ($certificate === null) {
            return;
        }

        $saved = $this->attempt(fn () => $certificates->edit($certificate, $this->form(), auth()->user()));

        if (! $saved) {
            return;
        }

        $this->cancelEdit();
        $this->toast(__('Certificate :number changed. It keeps its number. Print it again to give the new copy.', ['number' => $saved->number]));
    }

    #[Can('students.character:delete')]
    public function confirmCancel(int $id): void
    {
        $this->cancellingId = $id;
        $this->cancelReason = '';
        $this->resetValidation('cancelReason');
    }

    #[Can('students.character:delete')]
    public function cancelCertificate(CharacterCertificateService $certificates): void
    {
        $certificate = $this->cancellingId ? $certificates->visibleTo(auth()->user())->find($this->cancellingId) : null;

        if ($certificate === null) {
            $this->cancellingId = null;

            return;
        }

        if ($this->attempt(fn () => $certificates->cancel($certificate, $this->cancelReason, auth()->user()))) {
            $this->cancellingId = null;
            $this->cancelReason = '';
            $this->toast(__('Certificate :number cancelled. Its number is not used again. You can issue :name a new one.', ['number' => $certificate->number, 'name' => $certificate->student?->fullName()]));
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $certificates = app(CharacterCertificateService::class);
        $user = auth()->user();
        $student = $this->studentId ? $this->studentInScope($this->studentId) : null;
        $open = $this->certificateId
            ? $certificates->visibleTo($user)->with(['student', 'schoolClass', 'section', 'issuedBy', 'editedBy', 'cancelledBy'])->find($this->certificateId)
            : null;
        $nextNumber = CharacterCertificateService::formatNumber(app(DocumentNumberService::class)->peek(DocumentNumberService::CHARACTER));
        $options = app(ClassSectionOptions::class);

        return view('livewire.students.character-certificates', [
            'register' => $this->register(),
            'counts' => $this->counts(),
            'classes' => $options->classes(),
            // The classes still running - a teacher, only those they teach.
            'activeClasses' => $options->classes($user),
            'sections' => $options->sections($this->class),
            'findSections' => $options->sections($this->findClass),
            'conducts' => $certificates->conducts(),
            'matches' => $this->matches(),
            'student' => $student,
            'preview' => $student ? $this->preview($certificates, $student, $nextNumber) : null,
            'open' => $open,
            'editPreview' => $open && $this->editing ? $certificates->editPreview($open, $this->form()) : null,
            'nextNumber' => $nextNumber,
            'tokens' => CharacterCertificateLayout::tokens(),
            'cancelling' => $this->cancellingId ? $certificates->visibleTo($user)->with('student')->find($this->cancellingId) : null,
            'guides' => $this->guides(),
        ]);
    }

    // ============================================================ internals

    /**
     * The "Show me how" walk-throughs: the page's, the side panel's (a new
     * certificate, an issued one, or one being changed) and each confirm
     * box's. A step whose thing is not on screen is skipped by x-guide; a step
     * about a button the role does not have is left out here.
     *
     * @return array<string, list<array{target?: string, title: string, body: string}>>
     */
    private function guides(): array
    {
        $add = Gate::allows('students.character:add');
        $edit = Gate::allows('students.character:edit');
        $delete = Gate::allows('students.character:delete');

        return [
            'page' => [
                ['title' => __('Character certificates'), 'body' => __('A character certificate says how a student behaved in school. On this page you issue it, change it and print it.')],
                ['target' => '[data-guide="cc-counts"]', 'title' => __('The three boxes'), 'body' => __('They count the certificates of this session, all issued ones and cancelled ones. Press Issued or Cancelled to see only those below.')],
                ...($add ? [
                    ['target' => '[data-guide="cc-find"]', 'title' => __('Pick the class'), 'body' => __('Pick the Class, and a Section if you want. The students show up below.')],
                    ['target' => '[data-guide="cc-match"]', 'title' => __('Issue to a student'), 'body' => __('Press Issue to open a side panel and make the certificate. A number like Certificate 0001 opens the one already issued.')],
                ] : []),
                ['target' => '[data-guide="cc-filters"]', 'title' => __('Search the list'), 'body' => __('Search by number, name or admission number. Status, Class and Section make the list shorter. Clear shows everything again.')],
                ['target' => '[data-guide="cc-register"]', 'title' => __('The register'), 'body' => __('Every certificate issued is saved here. Click a row to open it. Click a column name to sort the list.')],
                ['target' => '[data-guide="cc-row-actions"]', 'title' => __('The row menu'), 'body' => __('View opens the certificate. Print or Print again opens it in a new tab to print.')],
                ...($delete ? [
                    ['target' => '[data-guide="cc-row-actions"]', 'title' => __('Cancel a certificate'), 'body' => __('Cancel certificate in the menu cancels one that should not stand. You are asked for a reason first.')],
                ] : []),
            ],
            'new' => [
                ['target' => '[data-guide="cc-n-number"]', 'title' => __('A new certificate'), 'body' => __('It gets the number shown here when you issue it.')],
                ['target' => '[data-guide="cc-n-fields"]', 'title' => __('Conduct and dates'), 'body' => __('Pick the Conduct, how the student behaved. Date of leaving comes from the TC if there is one. Leave it empty for a student still in the school. Date of issue is today unless you change it.')],
                ['target' => '[data-guide="cc-n-body"]', 'title' => __('Wording'), 'body' => __('Change the words for this certificate only. Words in { } fill in by themselves. Press Use the usual wording to start again.')],
                ['target' => '[data-guide="cc-n-remarks"]', 'title' => __('Last line'), 'body' => __('Change the last line for this certificate only. Press Use the usual line to bring back the usual one.')],
                ['target' => '[data-guide="cc-n-preview"]', 'title' => __('Check the preview'), 'body' => __('This is exactly what will print. Read it before you issue it.')],
                ['target' => '[data-guide="cc-n-issue"]', 'title' => __('Issue certificate'), 'body' => __('Press Issue certificate. You are asked once more. Then it gets its number and is saved in the list.')],
                ['target' => '[data-guide="cc-n-close"]', 'title' => __('Cancel'), 'body' => __('Closes the panel without issuing. Nothing is saved.')],
            ],
            'issued' => [
                ['target' => '[data-guide="cc-v-number"]', 'title' => __('An issued certificate'), 'body' => __('This certificate has its number. The number never changes.')],
                ['target' => '[data-guide="cc-v-cancelled"]', 'title' => __('Cancelled'), 'body' => __('This certificate was cancelled. It shows when, by whom and why.')],
                ['target' => '[data-guide="cc-v-printed"]', 'title' => __('As printed'), 'body' => __('The words exactly as they print on the certificate.')],
                ['target' => '[data-guide="cc-v-details"]', 'title' => __('Details'), 'body' => __('The class, who issued it and when, who last changed it, and how many times it was printed.')],
                ['target' => '[data-guide="cc-v-print"]', 'title' => __('Print'), 'body' => __('Opens the certificate in a new tab to print. Every print is counted.')],
                ...($edit ? [
                    ['target' => '[data-guide="cc-v-edit"]', 'title' => __('Edit'), 'body' => __('Change the wording, conduct, dates or last line. The number stays the same.')],
                ] : []),
                ...($delete ? [
                    ['target' => '[data-guide="cc-v-cancel"]', 'title' => __('Cancel certificate'), 'body' => __('Use this when the certificate should not stand at all. You are asked for a reason.')],
                ] : []),
            ],
            'edit' => [
                ['target' => '[data-guide="cc-n-fields"]', 'title' => __('Change the certificate'), 'body' => __('Change the Conduct, the Date of leaving or the Date of issue.')],
                ['target' => '[data-guide="cc-n-body"]', 'title' => __('Wording'), 'body' => __('Change the words. Words in { } fill in by themselves. Press Use the usual wording to start again.')],
                ['target' => '[data-guide="cc-n-remarks"]', 'title' => __('Last line'), 'body' => __('Change the last line of this certificate.')],
                ['target' => '[data-guide="cc-n-preview"]', 'title' => __('Check the preview'), 'body' => __('This is what will print after you save. The number stays the same.')],
                ['target' => '[data-guide="cc-e-save"]', 'title' => __('Save changes'), 'body' => __('Press Save changes. You are asked once more. Then print it again to give the new copy.')],
                ['target' => '[data-guide="cc-e-cancel"]', 'title' => __('Cancel'), 'body' => __('Goes back to the certificate without changing anything.')],
            ],
            'confirm' => [
                ['title' => __('Issue the certificate'), 'body' => __('The certificate gets the number shown and is saved exactly as the preview shows.')],
                ['title' => __('Once issued'), 'body' => __('It is saved in the list below. You can change it later with Edit. The number stays the same.')],
                ['title' => __('Issue or go back'), 'body' => __('Press Issue certificate to issue it. Press Cancel to go back to the panel. Nothing changes.')],
            ],
            'confirm-edit' => [
                ['title' => __('Save the changes'), 'body' => __('The certificate is saved exactly as the preview shows. It keeps its number.')],
                ['title' => __('Copies already given'), 'body' => __('A copy printed before does not change. Print it again to give the new copy.')],
                ['title' => __('Save or go back'), 'body' => __('Press Save changes to save. Press Cancel to go back to the form. Nothing changes.')],
            ],
            'cancel' => [
                ['title' => __('Cancel the certificate'), 'body' => __('It is marked cancelled and cannot be printed again. Its number is never given to another certificate.')],
                ['target' => '[data-guide="cc-c-reason"]', 'title' => __('Reason'), 'body' => __('Write why it is cancelled, like “issued to the wrong student”. It is saved with the certificate.')],
                ['title' => __('Then'), 'body' => __('You can issue a new certificate to the student.')],
                ['title' => __('Cancel it or go back'), 'body' => __('Press Cancel certificate to cancel it. Press Cancel to close this box. Nothing changes.')],
            ],
        ];
    }

    /**
     * The certificate as it will print, from the school's template and what
     * is on the form - nothing saved, nothing numbered.
     *
     * @return array<string, mixed>|null
     */
    private function preview(CharacterCertificateService $certificates, Student $student, string $nextNumber): ?array
    {
        $day = fn (string $v) => rescue(fn () => Carbon::createFromFormat('!Y-m-d', $v)?->toDateString(), null, false);
        $values = $certificates->valuesFor($student, [
            'conduct' => $this->conduct,
            'leaving_date' => $day($this->leavingDate),
            'issue_date' => $day($this->issueDate) ?? today()->toDateString(),
        ]);

        $design = $certificates->template();

        if (trim($this->body) !== '') {
            $design['body'] = $this->body;
        }

        return $certificates->preview($design, $values, $this->remarks, $student, $nextNumber);
    }

    /** @return array{conduct: string, remarks: string, body: string, leaving_date: string, issue_date: string} */
    private function form(): array
    {
        return [
            'conduct' => $this->conduct,
            'remarks' => $this->remarks,
            'body' => $this->body,
            'leaving_date' => $this->leavingDate,
            'issue_date' => $this->issueDate,
        ];
    }

    /** The certificate open in the side panel, if this person may see it. */
    private function openCertificate(CharacterCertificateService $certificates): ?CharacterCertificate
    {
        return $this->certificateId ? $certificates->visibleTo(auth()->user())->find($this->certificateId) : null;
    }

    /** Arriving with ?student=: their standing certificate if they have one, else the issue form. */
    private function openForStudent(int $studentId, CharacterCertificateService $certificates): void
    {
        $student = $this->studentInScope($studentId);

        if ($student === null) {
            $this->studentId = null;

            return;
        }

        $live = $certificates->liveFor($student, $certificates->enrollmentFor($student)?->academic_session_id);

        if ($live) {
            $this->open($live->id);

            return;
        }

        if (auth()->user()?->can('students.character:add')) {
            $this->start($student->id, $certificates);

            return;
        }

        $this->studentId = null;
    }

    /** A student this person may see (TeachingScope). */
    private function studentInScope(int $id): ?Student
    {
        $student = Student::query()->find($id);

        if ($student === null || ! app(TeachingScope::class)->allowsStudent(auth()->user(), $student)) {
            return null;
        }

        return $student;
    }

    /** Run a service call; a refusal lands on its field or in a toast. */
    private function attempt(callable $call): mixed
    {
        $this->resetValidation();

        try {
            return $call();
        } catch (DomainRefusal $refusal) {
            if ($refusal->field) {
                $this->addError($refusal->field, $refusal->getMessage());
            } else {
                $this->toastError($refusal->getMessage());
            }

            return null;
        }
    }

    private function register(): LengthAwarePaginator
    {
        $term = trim($this->search);

        return app(CharacterCertificateService::class)->visibleTo(auth()->user())
            // The snapshot, the images and the letterhead are large; the register reads none.
            ->select(['id', 'student_id', 'school_class_id', 'section_id', 'academic_session_id', 'number', 'serial', 'status', 'conduct_id', 'issue_date', 'issued_at', 'cancelled_at', 'cancel_reason', 'reprint_count', 'first_printed_at', 'created_at'])
            ->with(['student', 'schoolClass', 'section', 'academicSession'])
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->when($this->class, fn ($q) => $q->where('school_class_id', $this->class)
                ->when($this->section, fn ($q) => $q->where('section_id', $this->section)))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('number', 'like', '%'.$term.'%')
                ->orWhereHas('student', fn ($s) => $s->withTrashed()->search($term))))
            ->tap(fn (Builder $query) => $this->sorted($query))
            ->paginate(25);
    }

    /**
     * The register in the order the headings ask for. Student and class are
     * read through subqueries, so the filters are untouched; a blank goes
     * last either way, and the number breaks every tie.
     *
     * @param  Builder<CharacterCertificate>  $query
     */
    private function sorted(Builder $query): void
    {
        $dir = $this->dir === 'desc' ? 'desc' : 'asc';
        $sort = in_array($this->sort, self::SORTS, true) ? $this->sort : 'number';

        $blankLast = fn ($sub): Builder => $query
            ->orderByRaw('('.$sub->toSql().') IS NULL', $sub->getBindings())
            ->orderBy($sub, $dir);

        $student = fn (string $column) => Student::withTrashed()
            ->select($column)
            ->whereColumn('students.id', 'character_certificates.student_id')
            ->limit(1);

        match ($sort) {
            'student' => $blankLast($student('first_name'))->orderBy($student('last_name'), $dir),
            // Class order, not A to Z; then the section.
            'class' => $blankLast(SchoolClass::withTrashed()->select('sequence')->whereColumn('school_classes.id', 'character_certificates.school_class_id')->limit(1))
                ->orderBy(Section::withTrashed()->select('name')->whereColumn('sections.id', 'character_certificates.section_id')->limit(1), $dir),
            'issued' => $query->orderBy('character_certificates.issue_date', $dir),
            'status' => $query->orderByRaw("FIELD(character_certificates.status, 'ISSUED', 'CANCELLED') {$dir}"),
            default => null,
        };

        $numberDir = $sort === 'number' ? $dir : 'desc';

        $query->orderBy('character_certificates.serial', $numberDir)
            ->orderBy('character_certificates.id', $numberDir);
    }

    /** @return array{ISSUED: int, CANCELLED: int, session: int} */
    private function counts(): array
    {
        $visible = app(CharacterCertificateService::class)->visibleTo(auth()->user());

        $counts = (clone $visible)
            ->selectRaw('status, count(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status');

        return [
            'ISSUED' => (int) ($counts['ISSUED'] ?? 0),
            'CANCELLED' => (int) ($counts['CANCELLED'] ?? 0),
            'session' => (clone $visible)->live()->count(),
        ];
    }

    /**
     * The students of the class (and section) picked - with the certificate
     * each already has this session, so nobody issues a second.
     *
     * @return Collection<int, Student>
     */
    private function matches(): Collection
    {
        if (! $this->findClass) {
            return collect();
        }

        $sessionId = app(SchoolContext::class)->sessionId();

        // Only pupils enrolled in the session picked in the top bar: the
        // certificate is made in that session, and the register shows no
        // other (owner, 2026-12-06).
        $students = app(TeachingScope::class)->onStudents(Student::query(), auth()->user())
            ->whereHas('enrollments', fn ($e) => $e
                ->where('academic_session_id', $sessionId)
                ->where('school_class_id', $this->findClass)
                ->when($this->findSection, fn ($e) => $e->where('section_id', $this->findSection)))
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        $live = CharacterCertificate::query()
            ->live()
            ->where('academic_session_id', $sessionId)
            ->whereIn('student_id', $students->pluck('id'))
            ->get(['id', 'student_id', 'number'])
            ->keyBy('student_id');

        return $students->each(fn (Student $s) => $s->setRelation('liveCertificate', $live->get($s->id)));
    }
}
