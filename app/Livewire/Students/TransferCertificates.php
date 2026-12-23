<?php

namespace App\Livewire\Students;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeDemand;
use App\Models\FeeTcAdjustment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\TransferCertificate;
use App\Services\DocumentNumberService;
use App\Services\TransferCertificateService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Printing\TcFormats;
use App\Support\Text\Words;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Transfer certificates (M14-02, M14-03): find a pupil, prepare their TC -
 * every item already filled from the record, the subjects included - correct
 * what needs correcting, issue it, print it. And the register of every TC
 * the school has made, with the drafts still open.
 *
 * Holds what is on the form and nothing else; every rule is
 * TransferCertificateService's, which the API and the print route share.
 */
class TransferCertificates extends Component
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

    /**
     * The column the register is sorted by, one of SORTS. By number, newest
     * first: a draft has no number yet - it takes the next one - so the
     * drafts, the work still open, come first.
     */
    #[Url]
    public string $sort = 'number';

    #[Url]
    public string $dir = 'desc';

    // ------------------------------------------------------ finding a pupil

    public string $find = '';

    public ?int $findClass = null;

    public ?int $findSection = null;

    // ---------------------------------------------------------------- the TC

    /** The TC open in the side panel. */
    #[Url(as: 'tc')]
    public ?int $tcId = null;

    /** Arriving from a student's record: prepare (or open) theirs. */
    #[Url(as: 'student')]
    public ?int $studentId = null;

    /** @var array<string, mixed> the form: every item of the layout, and `pen` */
    public array $values = [];

    /** The subject about to be added to the list. */
    public string $newSubject = '';

    public bool $confirmingIssue = false;

    public string $overrideReason = '';

    public ?int $cancellingId = null;

    public string $cancelReason = '';

    public bool $confirmingDiscard = false;

    public function mount(TransferCertificateService $tcs): void
    {
        abort_unless(auth()->user()?->can('students.tc'), 403);

        if ($this->status !== '' && ! in_array($this->status, TransferCertificate::STATUSES, true)) {
            $this->status = '';
        }

        if ($this->studentId) {
            $this->openForStudent($this->studentId, $tcs);
        } elseif ($this->tcId) {
            $this->open($this->tcId);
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

    /** A new class brings its own sections. */
    public function updatedFindClass(): void
    {
        $this->findSection = null;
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

    public function clearFilters(): void
    {
        $this->reset(['search', 'status', 'class', 'section']);
        $this->resetPage();
    }

    // ============================================================ actions

    /** Prepare a pupil's TC - or open the one already being prepared. */
    #[Can('students.tc:add')]
    public function prepare(int $studentId, TransferCertificateService $tcs): void
    {
        $student = $this->studentInScope($studentId);

        if ($student === null) {
            $this->toastError(__('That student was not found.'));

            return;
        }

        try {
            $tc = $tcs->prepare($student, auth()->user());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->open($tc->id);
    }

    /** Open a TC in the side panel. */
    public function open(int $id): void
    {
        $tc = app(TransferCertificateService::class)->visibleTo(auth()->user())->find($id);

        if ($tc === null) {
            $this->tcId = null;

            return;
        }

        $this->tcId = $tc->id;
        $this->studentId = null;
        $this->values = $tc->data['values'] ?? [];
        $this->reset(['newSubject', 'confirmingIssue', 'overrideReason', 'confirmingDiscard']);
        $this->resetValidation();
    }

    public function close(): void
    {
        $this->reset(['tcId', 'studentId', 'values', 'newSubject', 'confirmingIssue', 'overrideReason', 'confirmingDiscard']);
        $this->resetValidation();
    }

    #[Can('students.tc:edit')]
    public function save(TransferCertificateService $tcs): void
    {
        $tc = $this->current();

        if ($tc === null) {
            return;
        }

        if ($this->attempt(fn () => $tcs->saveDraft($tc, $this->values))) {
            $this->values = $tc->fresh()->data['values'];
            $this->toast(__('Draft saved. The TC is not issued until you press Issue TC.'));
        }
    }

    /** Fill the draft again from the record; what the office typed stays. */
    #[Can('students.tc:edit')]
    public function refill(TransferCertificateService $tcs): void
    {
        $tc = $this->current();

        if ($tc && $this->attempt(fn () => $tcs->refill($tc))) {
            $this->values = $tc->fresh()->data['values'];
            $this->toast(__('Filled again from the student’s record.'));
        }
    }

    public function removeSubject(int $index): void
    {
        $subjects = array_values((array) ($this->values['subjects'] ?? []));
        unset($subjects[$index]);
        $this->values['subjects'] = array_values($subjects);
    }

    public function addSubject(): void
    {
        $name = trim($this->newSubject);

        if ($name === '') {
            return;
        }

        $subjects = array_values((array) ($this->values['subjects'] ?? []));

        if (! in_array(mb_strtolower($name), array_map('mb_strtolower', $subjects), true)) {
            $subjects[] = $name;
        }

        $this->values['subjects'] = $subjects;
        $this->newSubject = '';
    }

    /** Move a subject up the list - the order the certificate prints. */
    public function moveSubject(int $index, int $by): void
    {
        $subjects = array_values((array) ($this->values['subjects'] ?? []));
        $to = $index + $by;

        if (! isset($subjects[$index], $subjects[$to])) {
            return;
        }

        [$subjects[$index], $subjects[$to]] = [$subjects[$to], $subjects[$index]];
        $this->values['subjects'] = $subjects;
    }

    /** Ask before issuing: it numbers the TC and takes the pupil off the roll. */
    #[Can('students.tc:edit')]
    public function confirmIssue(TransferCertificateService $tcs): void
    {
        $tc = $this->current();

        if ($tc === null) {
            return;
        }

        // Checked before the dialog, so the office is not asked to confirm
        // something that is then refused.
        if (! $this->attempt(fn () => $tcs->normalise($tc->format, $this->values, forIssue: true))) {
            return;
        }

        $this->confirmingIssue = true;
    }

    #[Can('students.tc:edit')]
    public function issue(TransferCertificateService $tcs): void
    {
        $tc = $this->current();

        if ($tc === null) {
            return;
        }

        // Kept first, so a refusal (fees due) does not cost the corrections.
        if (! $this->attempt(fn () => $tcs->saveDraft($tc, $this->values))) {
            $this->confirmingIssue = false;

            return;
        }

        $issued = $this->attempt(fn () => $tcs->issue($tc, $this->values, auth()->user(), $this->overrideReason ?: null));

        if (! $issued) {
            // A dues refusal keeps the dialog, where the amount and the way
            // to collect it are shown.
            return;
        }

        $this->confirmingIssue = false;
        $this->overrideReason = '';
        $this->values = $issued->data['values'];
        $this->toast(__('TC :number issued to :name. Print it from here.', ['number' => $issued->number, 'name' => $issued->student?->fullName()]));
    }

    #[Can('students.tc:delete')]
    public function discard(TransferCertificateService $tcs): void
    {
        $tc = $this->current();

        if ($tc && $this->attempt(function () use ($tcs, $tc) {
            $tcs->discard($tc);

            return true;
        })) {
            $this->close();
            $this->toast(__('Draft deleted.'));
        }
    }

    #[Can('students.tc:delete')]
    public function confirmCancel(int $id): void
    {
        $this->cancellingId = $id;
        $this->cancelReason = '';
        $this->resetValidation('cancelReason');
    }

    #[Can('students.tc:delete')]
    public function cancelTc(TransferCertificateService $tcs): void
    {
        $tc = $this->cancellingId ? $tcs->visibleTo(auth()->user())->find($this->cancellingId) : null;

        if ($tc === null) {
            $this->cancellingId = null;

            return;
        }

        if ($this->attempt(fn () => $tcs->cancel($tc, $this->cancelReason, auth()->user()))) {
            $this->cancellingId = null;
            $this->cancelReason = '';
            $this->toast(__('TC :number cancelled. :name is back on the class list.', ['number' => $tc->number, 'name' => $tc->student?->fullName()]));
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $tcs = app(TransferCertificateService::class);
        $options = app(ClassSectionOptions::class);
        $tc = $this->current();
        $student = $tc?->student;

        return view('livewire.students.transfer-certificates', [
            'register' => $register = $this->register(),
            // Where each student's fees stand (owner, 2026-11-19): closed on
            // TC, still due, or paid - with a link to look closer.
            'feeState' => Gate::allows('fees.dues')
                ? $this->feeState(collect($register->items())->pluck('student_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all())
                : [],
            'counts' => $this->counts(),
            'classes' => $options->classes(),
            'findClasses' => $options->classes(),
            'sections' => $options->sections($this->class),
            'findSections' => $options->sections($this->findClass),
            'matches' => $this->matches($tcs),
            'tc' => $tc,
            'student' => $student,
            'items' => $tc ? $tcs->itemsOf($tc->format) : [],
            'layout' => $tc ? TcFormats::get($tc->format) : null,
            'subjectChoices' => $tc && $tc->isDraft()
                ? array_values(array_diff($tcs->subjectChoices($tc), (array) ($this->values['subjects'] ?? [])))
                : [],
            'dobWords' => $this->dobWords(),
            // Only a draft has anything standing in its way.
            'dues' => $tc?->isDraft() && $student ? $tcs->duesFor($student) : 0.0,
            'nextNumber' => $tc?->isDraft() ? TransferCertificateService::formatNumber(app(DocumentNumberService::class)->peek(DocumentNumberService::TC)) : null,
            'cancelling' => $this->cancellingId ? $tcs->visibleTo(auth()->user())->with('student')->find($this->cancellingId) : null,
            'money' => fn (float $v) => Money::rupees($v),
            'guides' => $this->guides(),
        ]);
    }

    // ============================================================ internals

    /**
     * The "Show me how" walk-throughs: the page's, the side panel's (a draft,
     * or an issued TC) and each confirm box's. A step whose thing is not on
     * screen is skipped by x-guide; a step about a button the role does not
     * have is left out here.
     *
     * @return array<string, list<array{target?: string, title: string, body: string}>>
     */
    private function guides(): array
    {
        $add = Gate::allows('students.tc:add');
        $edit = Gate::allows('students.tc:edit');
        $delete = Gate::allows('students.tc:delete');

        return [
            'page' => [
                ['title' => __('Transfer certificates'), 'body' => __('A student who leaves the school gets a TC. On this page you make it, check it, issue it and print it.')],
                ['target' => '[data-guide="tc-counts"]', 'title' => __('The three boxes'), 'body' => __('Drafts, Issued and Cancelled count the TCs. Press a box to see only those TCs in the list below.')],
                ...($add ? [
                    ['target' => '[data-guide="tc-find"]', 'title' => __('Find the student'), 'body' => __('Type the name or admission number, or pick the Class and Section. The students show up below.')],
                    ['target' => '[data-guide="tc-match"]', 'title' => __('Make TC'), 'body' => __('Make TC fills in a new draft from the student’s record and opens it. Open draft opens one that is already started. A TC number opens the issued TC.')],
                ] : []),
                ['target' => '[data-guide="tc-filters"]', 'title' => __('Search the list'), 'body' => __('Search by TC number, name or admission number. Status, Class and Section make the list shorter. Clear shows every TC again.')],
                ['target' => '[data-guide="tc-register"]', 'title' => __('The TC register'), 'body' => __('Every TC made is listed here. Click a row to open it in a side panel. Click a column name to sort the list.')],
                ['target' => '[data-guide="tc-row-actions"]', 'title' => __('The row menu'), 'body' => __('Open or View opens the TC. Preview shows a draft as it will print. Print opens an issued TC to print it again.')],
                ...($delete ? [
                    ['target' => '[data-guide="tc-row-actions"]', 'title' => __('Cancel a TC'), 'body' => __('Cancel TC in the menu cancels an issued TC that has a mistake. You are asked for a reason first.')],
                ] : []),
            ],
            'draft' => [
                ['target' => '[data-guide="tc-d-number"]', 'title' => __('A draft TC'), 'body' => __('This TC is a draft. It gets the number shown here only when you issue it.')],
                ['target' => '[data-guide="tc-d-dues"]', 'title' => __('Fees still due'), 'body' => __('The student still owes fees. Press Collect fees to take the payment first.')],
                ['target' => '[data-guide="tc-d-items"]', 'title' => __('Check every item'), 'body' => __('Each numbered item prints on the TC. It is filled in from the record. Read each one and fix what is wrong. Press a suggestion under an item to fill it in.')],
                ...($edit ? [
                    ['target' => '[data-guide="tc-d-subjects"]', 'title' => __('Subjects'), 'body' => __('Press ↑ to move a subject up and × to take it off. Type a subject in Add a subject and press Add.')],
                    ['target' => '[data-guide="tc-d-save"]', 'title' => __('Save draft'), 'body' => __('Save draft keeps what you typed without issuing. “Not saved yet” shows while there are changes.')],
                    ['target' => '[data-guide="tc-d-refill"]', 'title' => __('Fill again from record'), 'body' => __('Fills every item again from the student’s record, after the record is corrected. You are asked first.')],
                ] : []),
                ['target' => '[data-guide="tc-d-preview"]', 'title' => __('Preview'), 'body' => __('Opens the TC in a new tab as it will print, marked as a draft. Nothing is issued.')],
                ...($edit ? [
                    ['target' => '[data-guide="tc-d-issue"]', 'title' => __('Issue TC'), 'body' => __('When everything is right, press Issue TC. You are asked once more. Then it gets its number and can never be changed.')],
                ] : []),
                ...($delete ? [
                    ['target' => '[data-guide="tc-d-delete"]', 'title' => __('Delete draft'), 'body' => __('Deletes this draft. It never had a number, so nothing is lost.')],
                ] : []),
            ],
            'issued' => [
                ['target' => '[data-guide="tc-v-number"]', 'title' => __('An issued TC'), 'body' => __('This TC has its number and is locked. It cannot be changed.')],
                ['target' => '[data-guide="tc-v-cancelled"]', 'title' => __('Cancelled'), 'body' => __('This TC was cancelled. It shows when, by whom and why.')],
                ['target' => '[data-guide="tc-v-printed"]', 'title' => __('As printed'), 'body' => __('Every item exactly as it was printed on the TC.')],
                ['target' => '[data-guide="tc-v-print"]', 'title' => __('Print'), 'body' => __('Opens the TC in a new tab to print it again. Every print is counted in the register.')],
                ...($delete ? [
                    ['target' => '[data-guide="tc-v-cancel"]', 'title' => __('Cancel TC'), 'body' => __('Use this when the TC has a mistake. You are asked for a reason. After that, make a new TC for the student.')],
                ] : []),
            ],
            'issue' => [
                ['title' => __('Issue the TC'), 'body' => __('The TC gets the number shown. The student is marked Transferred and taken off the class list.')],
                ['target' => '[data-guide="tc-i-dues"]', 'title' => __('Fees still due'), 'body' => __('Fees are still due. Write why you are issuing the TC before they are paid, or collect the fees first.')],
                ['title' => __('Once issued'), 'body' => __('An issued TC can never be changed. If it has a mistake, cancel it and make a new one.')],
                ['title' => __('Issue or go back'), 'body' => __('Press Issue TC to issue it. Press Cancel to go back to the draft. Nothing changes.')],
            ],
            'discard' => [
                ['title' => __('Delete the draft'), 'body' => __('The draft TC of this student is deleted.')],
                ['title' => __('Nothing is lost'), 'body' => __('The draft never had a number, so no number is missing from the register. You can make a new TC for the student at any time.')],
                ['title' => __('Delete or keep'), 'body' => __('Press Delete draft to delete it. Press Cancel to keep it.')],
            ],
            'cancel' => [
                ['title' => __('Cancel the TC'), 'body' => __('The TC is marked cancelled and cannot be printed again. Its number is never given to another TC.')],
                ['target' => '[data-guide="tc-c-reason"]', 'title' => __('Reason'), 'body' => __('Write why the TC is cancelled, like “wrong date of birth”. It is saved with the TC.')],
                ['title' => __('The student comes back'), 'body' => __('The student goes back on the class list. To give a correct TC, make a new one.')],
                ['title' => __('Cancel TC or go back'), 'body' => __('Press Cancel TC to cancel it. Press Cancel to close this box. Nothing changes.')],
            ],
        ];
    }

    private function current(): ?TransferCertificate
    {
        return $this->tcId
            ? app(TransferCertificateService::class)->visibleTo(auth()->user())->with(['student', 'schoolClass', 'section'])->find($this->tcId)
            : null;
    }

    /**
     * Arriving with ?student=: their live TC if they have one, else a new
     * draft for somebody who may prepare one.
     */
    private function openForStudent(int $studentId, TransferCertificateService $tcs): void
    {
        $student = $this->studentInScope($studentId);

        if ($student === null) {
            $this->studentId = null;

            return;
        }

        $live = $tcs->liveFor($student);

        if ($live) {
            $this->open($live->id);

            return;
        }

        if (auth()->user()?->can('students.tc:add')) {
            $this->prepare($student->id, $tcs);

            return;
        }

        $this->studentId = null;
        $this->find = $student->admission_no;
    }

    /** A student this person may see (TeachingScope), removed ones included. */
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
        // Each try starts clean: an error from the last one is not this one's.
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

    private function dobWords(): ?string
    {
        $dob = (string) ($this->values['dob'] ?? '');

        if ($dob === '') {
            return null;
        }

        $day = rescue(fn () => Carbon::createFromFormat('!Y-m-d', $dob), null, false);

        return $day ? Words::date($day) : null;
    }

    /**
     * Per student this session: what was closed on TC (adjustments not
     * undone) and what is still owed (open bill lines with a balance, as Fee
     * dues reads the ledger). One query each for the page.
     *
     * @param  list<int>  $ids
     * @return array<int, array{tc: float, due: float}>
     */
    private function feeState(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $sessionId = app(SchoolContext::class)->sessionId();

        $tc = FeeTcAdjustment::query()
            ->where('academic_session_id', $sessionId)
            ->whereIn('student_id', $ids)
            ->standing()
            ->toBase()
            ->groupBy('student_id')
            ->selectRaw('student_id, SUM(adjusted_fee + adjusted_fine) AS amount')
            ->pluck('amount', 'student_id');

        $balances = DB::table('fee_ledger_entries')
            ->select('fee_demand_id', DB::raw('SUM(amount) AS balance'))
            ->whereNotNull('fee_demand_id')
            ->groupBy('fee_demand_id');

        $due = DB::table('fee_demands as d')
            ->joinSub($balances, 'b', 'b.fee_demand_id', '=', 'd.id')
            ->where('d.academic_session_id', $sessionId)
            ->whereIn('d.student_id', $ids)
            ->where('d.status', FeeDemand::OPEN)
            ->where('b.balance', '>', 0.004)
            ->groupBy('d.student_id')
            ->selectRaw('d.student_id, SUM(b.balance) AS amount')
            ->pluck('amount', 'student_id');

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['tc' => Money::paise((float) ($tc[$id] ?? 0)), 'due' => Money::paise((float) ($due[$id] ?? 0))];
        }

        return $out;
    }

    private function register(): LengthAwarePaginator
    {
        $term = trim($this->search);

        return app(TransferCertificateService::class)->visibleTo(auth()->user())
            // The snapshot and the letterhead are large; the register reads neither.
            ->select(['id', 'student_id', 'school_class_id', 'section_id', 'number', 'serial', 'status', 'issue_date', 'issued_at', 'cancelled_at', 'cancel_reason', 'reprint_count', 'first_printed_at', 'dues_override_reason', 'created_at'])
            ->with(['student', 'schoolClass', 'section'])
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
     * last either way, and the number breaks every tie - drafts, which have
     * none yet, as the newest.
     *
     * @param  Builder<TransferCertificate>  $query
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
            ->whereColumn('students.id', 'transfer_certificates.student_id')
            ->limit(1);

        match ($sort) {
            'student' => $blankLast($student('first_name'))->orderBy($student('last_name'), $dir),
            // Class order, not A to Z; then the section.
            'class' => $blankLast(SchoolClass::withTrashed()->select('sequence')->whereColumn('school_classes.id', 'transfer_certificates.school_class_id')->limit(1))
                ->orderBy(Section::withTrashed()->select('name')->whereColumn('sections.id', 'transfer_certificates.section_id')->limit(1), $dir),
            'issued' => $query->orderByRaw('transfer_certificates.issue_date IS NULL')->orderBy('transfer_certificates.issue_date', $dir),
            // Draft, issued, cancelled - the order a TC lives through.
            'status' => $query->orderByRaw("FIELD(transfer_certificates.status, 'DRAFT', 'ISSUED', 'CANCELLED') {$dir}"),
            default => null,
        };

        $numberDir = $sort === 'number' ? $dir : 'desc';

        $query->orderByRaw("CASE transfer_certificates.status WHEN 'DRAFT' THEN 1 ELSE 0 END {$numberDir}")
            ->orderBy('transfer_certificates.serial', $numberDir)
            ->orderBy('transfer_certificates.id', $numberDir);
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $counts = app(TransferCertificateService::class)->visibleTo(auth()->user())
            ->selectRaw('status, count(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status');

        return collect(TransferCertificate::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all();
    }

    /**
     * Pupils matching what was typed, or the class chosen - with the TC each
     * already has, so nobody prepares a second.
     *
     * @return Collection<int, Student>
     */
    private function matches(TransferCertificateService $tcs): Collection
    {
        $typed = mb_strlen(trim($this->find)) >= 2;

        if (! $typed && ! $this->findClass) {
            return collect();
        }

        $sessionId = app(SchoolContext::class)->sessionId();

        // Only pupils enrolled in the session picked in the top bar: the
        // certificate is made in that session, and the register shows no
        // other (owner, 2026-12-06).
        $students = app(TeachingScope::class)->onStudents(Student::query(), auth()->user())
            ->when($typed, fn ($q) => $q->search($this->find))
            ->whereHas('enrollments', fn ($e) => $e
                ->where('academic_session_id', $sessionId)
                ->when($this->findClass, fn ($e) => $e->where('school_class_id', $this->findClass)
                    ->when($this->findSection, fn ($e) => $e->where('section_id', $this->findSection))))
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])
            ->orderBy('first_name')
            ->limit($typed ? 12 : 60)
            ->get();

        $live = TransferCertificate::query()
            ->live()
            ->whereIn('student_id', $students->pluck('id'))
            ->get(['id', 'student_id', 'status', 'number'])
            ->keyBy('student_id');

        return $students->each(fn (Student $s) => $s->setRelation('liveTc', $live->get($s->id)));
    }
}
