<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\ExamCardController;
use App\Http\Controllers\ExamSheetController;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ReportLayout;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Services\ExamService;
use App\Services\ExamSheetService;
use App\Services\MarkDistributionService;
use App\Services\MarkRegisterService;
use App\Services\ReportLayoutService;
use App\Services\RolloverService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\SplitPages;
use App\Support\Context\SchoolContext;
use App\Support\Context\SessionDates;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Examination → Exam reports (docs/reference/sophia-exam-reports.md): the old
 * ERP's exam reports on one page. Pick a report, give it only the criteria it
 * needs, and open the PDF or Excel the report controllers build.
 *
 * Three tabs: Reports; Report notes (promoted to, remark, height, weight - what
 * the cards and sheets print beside the marks); Rules (divisions, pass mark,
 * ranks, rounding). Report cards print from the class's report layout
 * (Report layouts, a screen of its own).
 *
 * Thin by ADR-002: every figure and every rule is ExamSheetService's. This
 * screen only offers choices that make sense and builds the report's address.
 */
class ExamReports extends Component
{
    use InteractsWithToasts;

    public const EDIT = 'exams.reports:edit';

    public const TABS = ['reports', 'notes', 'rules'];

    /**
     * Each report is a page of its own in the sidebar (owner, 2026-09-30:
     * "exam reports ke under submenu"): route page => [tab, report]. The
     * three toolsheets share one page and are picked on it.
     */
    public const PAGES = [
        'all-class' => ['reports', 'all-class'],
        'marksheet' => ['reports', 'marksheet'],
        'ia-9-10' => ['reports', 'ia-9-10'],
        'combine' => ['reports', 'combine'],
        'cards' => ['reports', 'cards'],
        'udise' => ['reports', 'udise'],
        'toolsheets' => ['reports', 'ts-subject'],
        'tabulation' => ['reports', 'tabulation'],
        'notes' => ['notes', null],
        'rules' => ['rules', null],
    ];

    /** Which sidebar page this is - the route decides, never the browser. */
    #[Locked]
    public string $page = 'all-class';

    #[Locked]
    public string $tab = 'reports';

    /** A key of reports(). On the toolsheets page, one of the three. */
    public ?string $report = null;

    /** @var list<int> in the order they print - the session's */
    #[Url(as: 'exams')]
    public array $examIds = [];

    #[Url(as: 'class')]
    public ?int $classId = null;

    /** 0: every section (or a class not split into sections). */
    #[Url(as: 'section')]
    public ?int $sectionId = null;

    #[Url(as: 'stream')]
    public ?int $streamId = null;

    #[Url]
    public string $students = 'active';

    // ---- a report's own options (not in the address: they are one-offs) ----

    public string $perPage = '2';

    /** A part of the marks distribution; 0 is the grades (MarkRegisterService::GRADES). */
    public ?int $partId = null;

    public bool $blank = false;

    public bool $filled = false;

    /** Report cards: print the layout's picture under the values, for plain paper. */
    public bool $background = false;

    /** Report cards: print the school's letterhead in the layout's room at the top. */
    public bool $letterhead = false;

    /** Y-m-d, from x-form.date. */
    public string $resultDate = '';

    public string $reopenDate = '';

    public ?int $subjectId = null;

    /** Toolsheet — theory and practical: the subjects ticked; none is every one. */
    public array $subjectIds = [];

    /** Toolsheet by category: the subject kind's id (lookups), never its code. */
    public ?int $kindId = null;

    // ---- report notes ----

    /** @var list<array{id: int, roll: string, name: string, adm: string, section: string, rte: bool}> */
    public array $noteRows = [];

    /** @var array<int|string, array{promoted_to: string, remark: string, height_cm: string, weight_kg: string}> */
    public array $notes = [];

    public string $promoteTo = '';

    // ---- rules ----

    /** @var array<string, mixed> */
    public array $rules = [];

    /** @var array<string, mixed> what this request already looked up */
    private array $memo = [];

    public function mount(string $page = 'all-class'): void
    {
        abort_unless(array_key_exists($page, self::PAGES), 404);
        abort_unless(Gate::allows(SplitPages::examPage($page)), 403);

        $this->page = $page;
        [$this->tab, $this->report] = self::PAGES[$page];
        abort_if($this->tab === 'rules' && ! Gate::allows(self::EDIT), 403);

        // Today, or the session's last day once the picked session is over.
        $this->resultDate = SessionDates::defaultDay()->toDateString();
        $this->settle();
        $this->wholeYear();
        $this->loadNotes();
        $this->background = (bool) $this->cardLayout()?->print_background;
        $this->letterhead = (bool) $this->cardLayout()?->print_letterhead;

        if (Gate::allows(self::EDIT)) {
            $this->loadRules();
        }
    }

    /**
     * The reports, grouped as the old ERP's menu had them. `exams`: one, two
     * (up to two terms) or many; `classes`: which classes make sense; `options`:
     * what else the report asks for.
     *
     * @return array<string, array{group: string, title: string, old: string, what: string, exams: string, classes: string, options: list<string>, file: string, route: string, kind: string}>
     */
    public static function reports(): array
    {
        return [
            'all-class' => [
                'group' => 'sheets', 'title' => __('Consolidated — all class'), 'old' => 'CON. All Class',
                'what' => __('One exam for a section: every part of every subject, the total and grade, with each student’s particulars. The sheet checked before cards are printed.'),
                'exams' => 'one', 'classes' => 'all', 'options' => ['per_page'], 'file' => 'pdf', 'route' => 'exams.reports.sheet', 'kind' => 'all-class',
            ],
            'marksheet' => [
                'group' => 'sheets', 'title' => __('All marksheet'), 'old' => 'All Marksheet',
                'what' => __('One part of an exam for a section, every subject across — or blank, for teachers to write marks on by hand.'),
                'exams' => 'one', 'classes' => 'all', 'options' => ['part', 'blank'], 'file' => 'pdf', 'route' => 'exams.reports.sheet', 'kind' => 'marksheet',
            ],
            'ia-9-10' => [
                'group' => 'sheets', 'title' => __('Consolidated — IA and exam'), 'old' => 'CON. 9-10 CBSE (20)',
                'what' => __('One line a student: for each subject the internal assessment beside the written paper — what goes into the Board’s IA upload.'),
                'exams' => 'one', 'classes' => 'split', 'options' => [], 'file' => 'pdf', 'route' => 'exams.reports.sheet', 'kind' => 'ia-9-10',
            ],
            'tabulation' => [
                'group' => 'sheets', 'title' => __('Students tabulation'), 'old' => 'Students Tabulation Report',
                'what' => __('One part of an exam for a section: every student’s mark in each subject, and the subjects they are weak in — a mark at or below a third of the maximum — with the weak marks subject by subject.'),
                'exams' => 'one', 'classes' => 'all', 'options' => ['part', 'subject'], 'file' => 'either', 'route' => 'exams.reports.print', 'kind' => 'tabulation',
            ],
            'combine' => [
                'group' => 'sheets', 'title' => __('Consolidated — exams combined'), 'old' => 'CON. Combine 11-12',
                'what' => __('Two or more exams side by side, theory and practical, with the grand total, percentage, division and rank.'),
                'exams' => 'many', 'classes' => 'all', 'options' => [], 'file' => 'pdf', 'route' => 'exams.reports.sheet', 'kind' => 'combine',
            ],
            // Printed from the report layout of the class (Report layouts):
            // Exam 1, 2, 3 are the layout's exam slots, in the order picked.
            'cards' => [
                'group' => 'cards', 'title' => __('Report cards'), 'old' => 'Report Card 1 & 2 / 3 to 5 / 6 to 8 / 9 to 12',
                'what' => __('Each student’s card, printed from the report layout set for the class — your school’s own card, with every value where you placed it.'),
                'exams' => 'slots', 'classes' => 'all', 'options' => ['dates', 'background'], 'file' => 'pdf', 'route' => 'exams.reports.card', 'kind' => '',
            ],
            'udise' => [
                'group' => 'udise', 'title' => __('UDISE+ exam report'), 'old' => 'UDISE Exam Report',
                'what' => __('One line a student with the exam total and percentage, and the counts UDISE+ asks for — appeared and passed by gender and category.'),
                'exams' => 'many', 'classes' => 'all', 'options' => [], 'file' => 'either', 'route' => 'exams.reports.udise', 'kind' => '',
            ],
            'ts-subject' => [
                'group' => 'toolsheets', 'title' => __('Toolsheet — subject-wise'), 'old' => 'Subject Wise',
                'what' => __('An Excel sheet a subject for teachers: students down, the exam’s parts across with their maximum.'),
                'exams' => 'one', 'classes' => 'all', 'options' => ['subject', 'filled'], 'file' => 'either', 'route' => 'exams.reports.toolsheet', 'kind' => 'subject',
            ],
            'ts-grade' => [
                'group' => 'toolsheets', 'title' => __('Toolsheet — grades'), 'old' => 'Grade Wise TS / Co-Scholastic (3 to 8)',
                'what' => __('An Excel sheet of the graded subjects — co-scholastic, life skills, attitudes.'),
                'exams' => 'one', 'classes' => 'all', 'options' => ['filled'], 'file' => 'either', 'route' => 'exams.reports.toolsheet', 'kind' => 'grade',
            ],
            'ts-domain' => [
                'group' => 'toolsheets', 'title' => __('Toolsheet — skills by category'), 'old' => 'Co-Scholastic (1 to 2)',
                'what' => __('An Excel sheet of one category of graded skills — the reading, writing and speaking grades of the junior classes, say.'),
                'exams' => 'one', 'classes' => 'all', 'options' => ['kind', 'filled'], 'file' => 'either', 'route' => 'exams.reports.toolsheet', 'kind' => 'domain',
            ],
            'ts-year-marks' => [
                'group' => 'toolsheets', 'title' => __('Toolsheet — whole year, marks'), 'old' => 'TS Subject 1-8 (CBSE NEW)',
                'what' => __('A page a marked subject: students down, every part of every exam ticked across under its exam, blank boxes to write the marks in. Totals and signatures at the foot.'),
                'exams' => 'many', 'classes' => 'all', 'options' => [], 'file' => 'either', 'route' => 'exams.reports.print', 'kind' => 'year-marks',
            ],
            'ts-year-grades' => [
                'group' => 'toolsheets', 'title' => __('Toolsheet — whole year, grades'), 'old' => 'TS Grade 1-8 (CBSE NEW)',
                'what' => __('The same page for each graded subject — co-scholastic, life skills, attitudes — to write the grades in.'),
                'exams' => 'many', 'classes' => 'all', 'options' => [], 'file' => 'either', 'route' => 'exams.reports.print', 'kind' => 'year-grades',
            ],
            'ts-theory-practical' => [
                'group' => 'toolsheets', 'title' => __('Toolsheet — theory and practical'), 'old' => 'Class 9 Subject Wise',
                'what' => __('A page an exam and subject: students down, then Theory (50), Practical (50) and Grand Total (100) to write in.'),
                'exams' => 'many', 'classes' => 'all', 'options' => ['subjects'], 'file' => 'either', 'route' => 'exams.reports.print', 'kind' => 'theory-practical',
            ],
            // Classes whose exam brings a part in from earlier tests (IX-X All: PT).
            'ts-filled-pt' => [
                'group' => 'toolsheets', 'title' => __('Toolsheet — tests and parts, filled'), 'old' => 'CON. TOOLSHEET 9-10 (FILLED)',
                'what' => __('A page a subject with the marks already in: each periodic test’s mark and its share, the best two together, the PT, then the exam’s other parts, the total and the grade.'),
                'exams' => 'one', 'classes' => 'carried', 'options' => ['subjects'], 'file' => 'either', 'route' => 'exams.reports.print', 'kind' => 'filled-pt',
            ],
        ];
    }

    /** @return array<string, string> group key => heading */
    public static function groups(): array
    {
        return [
            'sheets' => __('Class sheets'),
            'cards' => __('Report cards'),
            'udise' => __('UDISE+'),
            'toolsheets' => __('Toolsheets'),
        ];
    }

    // ============================================================ criteria

    /** The reports this page can switch between: the toolsheets page's three, or just its own. */
    public function choices(): array
    {
        return $this->page === 'toolsheets'
            ? ['ts-subject', 'ts-grade', 'ts-domain', 'ts-year-marks', 'ts-year-grades', 'ts-theory-practical', 'ts-filled-pt']
            : array_filter([$this->report]);
    }

    public function pick(string $report): void
    {
        if (! array_key_exists($report, self::reports()) || ! in_array($report, $this->choices(), true)) {
            return;
        }

        $this->report = $report;
        $this->reset(['partId', 'blank', 'filled', 'subjectId', 'subjectIds', 'kindId']);
        $this->resetErrorBag();
        $this->settle();
        $this->wholeYear();
    }

    /**
     * The year toolsheets start with every exam ticked - the old ones took the
     * whole year (owner, 2026-12-04). Untick what is not wanted.
     */
    private function wholeYear(): void
    {
        if (in_array($this->report, self::WHOLE_YEAR, true) && $this->examIds === []) {
            $this->examIds = array_map('intval', array_keys($this->examOptions()));
            $this->settle();
        }
    }

    /** The reports that open with every exam of the session ticked. */
    private const WHOLE_YEAR = ['ts-year-marks', 'ts-year-grades', 'ts-theory-practical'];

    /** Toolsheet — theory and practical: tick or untick a subject. */
    public function toggleSubject(int $id): void
    {
        if (! array_key_exists($id, $this->subjectOptions())) {
            return;
        }

        $this->subjectIds = in_array($id, $this->subjectIds, true)
            ? array_values(array_diff($this->subjectIds, [$id]))
            : [...$this->subjectIds, $id];
    }

    /** A single-exam report's dropdown. */
    public function pickExam(mixed $id): void
    {
        $this->examIds = is_numeric($id) ? [(int) $id] : [];
        $this->afterExams();
    }

    /**
     * Report cards: exam slot $slot (0-based) set to an exam, or cleared. An
     * exam already in another slot leaves it; the slots close up, so Exam 1
     * is never empty.
     */
    public function setSlot(int $slot, mixed $id): void
    {
        if ($slot < 0 || $slot > 2) {
            return;
        }

        $slots = array_pad($this->examIds, 3, null);
        $id = is_numeric($id) && (int) $id > 0 ? (int) $id : null;

        if ($id !== null) {
            $slots = array_map(fn ($x) => $x === $id ? null : $x, $slots);
        }

        $slots[$slot] = $id;
        $this->examIds = array_values(array_filter($slots));
        $this->afterExams();
    }

    /** A many-exam report's tick box. */
    public function toggleExam(int $id): void
    {
        $adding = ! in_array($id, $this->examIds, true);

        if ($adding && ($this->meta()['exams'] ?? null) === 'two' && count($this->examIds) >= 2) {
            $this->toastInfo(__('This card takes up to two exams — untick one first.'));

            return;
        }

        $this->examIds = ! $adding
            ? array_values(array_diff($this->examIds, [$id]))
            : [...$this->examIds, $id];
        $this->afterExams();
    }

    public function updatedClassId(): void
    {
        $this->reset(['sectionId', 'streamId', 'partId', 'subjectId', 'subjectIds', 'kindId']);
        // The exams follow the class: those it does not sit drop out.
        $this->settle();
        $this->wholeYear();
        $this->loadNotes();
        // What the layout's paper wants; the office can still change it.
        $this->background = (bool) $this->cardLayout()?->print_background;
        $this->letterhead = (bool) $this->cardLayout()?->print_letterhead;
    }

    public function updatedSectionId(): void
    {
        $this->settle();
        $this->loadNotes();
    }

    public function updatedStreamId(): void
    {
        $this->settle();
        $this->loadNotes();
    }

    public function updatedStudents(): void
    {
        if (! in_array($this->students, ExamSheetService::STUDENTS, true)) {
            $this->students = 'active';
        }
    }

    // =============================================================== notes

    /**
     * Save one student's notes. The student must be on the list shown - an id
     * sent from the browser for somebody else is refused.
     */
    #[Can(self::EDIT)]
    public function saveNote(int $studentId, ExamSheetService $engine): void
    {
        $row = collect($this->noteRows)->firstWhere('id', $studentId);
        $student = $row ? Student::find($studentId) : null;

        if (! $student) {
            $this->toastError(__('That student is not on this list any more. Pick the class again.'));

            return;
        }

        $this->resetErrorBag("notes.{$studentId}");

        try {
            $note = $engine->saveNote($student, (int) app(SchoolContext::class)->sessionId(), $this->notes[$studentId] ?? [], auth()->user());
        } catch (DomainRefusal $e) {
            $e->field ? $this->addError("notes.{$studentId}.{$e->field}", $e->getMessage()) : $this->toastError($e->getMessage());

            return;
        }

        $this->notes[$studentId] = $this->noteValues($note->toArray());
        $this->toast(__('Saved for :name.', ['name' => $row['name']]));
    }

    /**
     * "Promoted to" for every student of the list whose box is still empty -
     * typed ones are kept.
     */
    #[Can(self::EDIT)]
    public function fillPromoted(ExamSheetService $engine): void
    {
        $text = trim($this->promoteTo);

        if ($text === '') {
            $this->addError('promoteTo', __('Type what to fill in — the class they go up to.'));

            return;
        }

        $this->resetErrorBag();
        $saved = 0;
        $sessionId = (int) app(SchoolContext::class)->sessionId();
        $students = Student::query()->whereIn('id', collect($this->noteRows)->pluck('id'))->get()->keyBy('id');

        foreach ($this->noteRows as $row) {
            if (trim((string) ($this->notes[$row['id']]['promoted_to'] ?? '')) !== '' || ! $students->has($row['id'])) {
                continue;
            }

            try {
                $engine->saveNote($students[$row['id']], $sessionId, ['promoted_to' => $text], auth()->user());
            } catch (DomainRefusal $e) {
                $e->field ? $this->addError('promoteTo', $e->getMessage()) : $this->toastError($e->getMessage());

                return;
            }

            $this->notes[$row['id']]['promoted_to'] = $text;
            $saved++;
        }

        $saved > 0
            ? $this->toast(trans_choice('{1}Filled for 1 student.|[2,*]Filled for :count students.', $saved, ['count' => $saved]))
            : $this->toastInfo(__('Every student already has a promoted to — nothing changed.'));
    }

    // =============================================================== rules

    public function addDivision(): void
    {
        $this->rules['divisions'][] = ['label' => '', 'min' => ''];
    }

    public function removeDivision(int $i): void
    {
        unset($this->rules['divisions'][$i]);
        $this->rules['divisions'] = array_values($this->rules['divisions'] ?? []);
    }

    #[Can(self::EDIT)]
    public function saveRules(ExamSheetService $engine): void
    {
        $this->resetErrorBag();

        try {
            $engine->saveSettings(array_intersect_key($this->rules, array_flip(['divisions', 'theory_pass_percent', 'ranked', 'rank_style', 'carried_rounding', 'absent_tests', 'round_before_grade'])), auth()->user());
        } catch (DomainRefusal $e) {
            $e->field ? $this->addError('rules.'.$e->field, $e->getMessage()) : $this->toastError($e->getMessage());

            return;
        }

        $this->loadRules();
        $this->toast(__('Rules saved. Every report works to them from now.'));
    }

    // ============================================================== render

    #[Layout('components.layouts.app')]
    public function render(ExamSheetService $engine)
    {
        $this->memo = [];
        $meta = $this->meta();
        $exams = $this->chosenExams();
        $class = $this->schoolClass();
        $section = $this->section();
        $missing = $this->missing();
        $cardList = null;
        $refusal = null;

        // A report card lists the section's students with a print each (§5.1).
        if ($this->tab === 'reports' && $meta && $meta['group'] === 'cards' && $missing === [] && $class) {
            try {
                $cardList = $engine->sheet($exams, $class, $section, array_filter(['students' => $this->students, 'stream' => $this->streamId]));
            } catch (DomainRefusal $e) {
                $refusal = $e->getMessage();
            }
        }

        $canEdit = Gate::allows(self::EDIT);

        return view('livewire.exams.exam-reports', [
            'reports' => self::reports(),
            'groups' => self::groups(),
            'meta' => $meta,
            'allExams' => $this->exams(),
            'examOptions' => $this->examOptions(),
            'anyExam' => $this->reportableExams() !== [],
            'exams' => $exams,
            'classOptions' => $this->classOptions(),
            'class' => $class,
            'sectionOptions' => $this->sectionOptions(),
            'streamOptions' => $this->streamOptions(),
            'partOptions' => $this->partOptions(),
            'subjectOptions' => $this->subjectOptions(),
            'kindOptions' => $this->kindOptions(),
            'studentOptions' => [
                'active' => __('Studying now'),
                'left' => __('Left, with a TC'),
                'all' => __('Both'),
            ],
            'undistributed' => $this->undistributed(),
            'unmarked' => $this->unmarked(),
            'missing' => $missing,
            'open' => $missing === [] && $meta ? $this->link() : null,
            'linkFor' => fn (array $extra) => $this->link($extra),
            'cardList' => $cardList,
            // The printer takes this many cards at once; more is section by section.
            'maxCards' => ExamCardController::$maxCards,
            'tooMany' => $cardList !== null && count($cardList['students']) > ExamCardController::$maxCards,
            'refusal' => $refusal,
            'canEdit' => $canEdit,
            'notesClosed' => RolloverService::closedRefusal(app(SchoolContext::class)->sessionId()),
            'cardLayout' => $this->report === 'cards' ? $this->cardLayout() : null,
            'hasLetterhead' => (bool) app(SchoolContext::class)->school()?->hasPrintHeader(),
            'noteExam' => $this->noteExam(),
            'page' => $this->page,
            'choices' => collect($this->choices())->mapWithKeys(fn ($k) => [$k => self::reports()[$k]['title']])->all(),
            'heading' => $this->heading($meta),
        ])->title($this->heading($meta)['title']);
    }

    /**
     * The page's heading: the report's own name and what it is for, or the
     * notes / rules page's.
     *
     * @return array{title: string, subtitle: string}
     */
    private function heading(?array $meta): array
    {
        return match (true) {
            $this->tab === 'notes' => ['title' => __('Report notes'), 'subtitle' => __('What the office types for each student’s report card and sheets: promoted to, the remark, height and weight.')],
            $this->tab === 'rules' => ['title' => __('Report rules'), 'subtitle' => __('The rules the exam reports are worked out by: divisions, the pass mark, ranks and rounding.')],
            $this->page === 'toolsheets' => ['title' => __('Toolsheets'), 'subtitle' => __('Sheets for teachers: students down, the exam’s parts or the graded subjects across — blank to fill, or with the marks already in. Excel, and the whole-year and theory-practical ones to print as well.')],
            $meta !== null => ['title' => $meta['title'], 'subtitle' => $meta['what']],
            default => ['title' => __('Exam reports'), 'subtitle' => ''],
        };
    }

    /**
     * The address of the report as chosen, with the extra query given.
     *
     * @param  array<string, mixed>  $extra
     */
    private function link(array $extra = []): string
    {
        $meta = $this->meta();

        if (! $meta) {
            return '';
        }

        $query = [
            'exams' => $this->chosenExams()->pluck('id')->all(),
            'class' => $this->classId,
            'section' => (int) $this->sectionId,
            'students' => $this->students,
        ];

        if ($this->streamId) {
            $query['stream'] = $this->streamId;
        }

        $query += match ($this->report) {
            'all-class' => ['per_page' => (int) $this->perPage],
            'marksheet' => ['part' => (int) $this->partId, 'blank' => $this->blank ? 1 : 0],
            'cards' => array_filter([
                'result_date' => $this->dmy($this->resultDate),
                'reopen_date' => $this->dmy($this->reopenDate),
            ]) + ['background' => $this->background ? 1 : 0, 'letterhead' => $this->letterhead ? 1 : 0],
            'udise' => [],
            'ts-subject' => array_filter(['subject' => $this->subjectId]) + ['filled' => $this->filled ? 1 : 0],
            'ts-grade' => ['filled' => $this->filled ? 1 : 0],
            'ts-domain' => ['kind_id' => $this->kindId, 'filled' => $this->filled ? 1 : 0],
            'ts-year-marks', 'ts-year-grades' => [],
            'ts-theory-practical', 'ts-filled-pt' => ['subjects' => array_values($this->subjectIds)],
            'tabulation' => array_filter(['subject' => $this->subjectId]) + ['part' => (int) $this->partId],
            default => [],
        };

        $params = $meta['kind'] !== '' ? ['kind' => $meta['kind']] : [];

        return route($meta['route'], $params + $query + $extra);
    }

    // ------------------------------------------------------------ internal

    private function afterExams(): void
    {
        $this->reset(['partId', 'subjectId', 'kindId']);
        $this->settle();
    }

    /**
     * Drop what the current choice does not have, in the order it is picked:
     * the class, its section and stream, then the class's exams in session
     * order and as many as the report takes.
     */
    private function settle(): void
    {
        $this->memo = [];

        if ($this->report !== null && ! array_key_exists($this->report, self::reports())) {
            $this->report = null;
        }

        if (! in_array($this->students, ExamSheetService::STUDENTS, true)) {
            $this->students = 'active';
        }

        // Class, section and stream come first; the exams are the class's.
        if ($this->tab === 'rules') {
            return;
        }

        if ($this->tab === 'reports' && ! $this->meta()) {
            return;
        }

        if ($this->classId !== null && ! array_key_exists($this->classId, $this->classOptions())) {
            $this->reset(['classId', 'sectionId', 'streamId', 'partId', 'subjectId', 'kindId']);
        }

        if ($this->sectionId !== null && ! array_key_exists($this->sectionId, $this->sectionOptions())) {
            $this->sectionId = null;
        }

        // The section is always picked by hand, even when there is only one.

        if ($this->streamId !== null && ! array_key_exists($this->streamId, $this->streamOptions())) {
            $this->streamId = null;
        }

        $this->memo = [];

        $wanted = collect($this->examIds)->map(fn ($id) => (int) $id)->unique()->values();
        $offered = array_map('intval', array_keys($this->examOptions()));

        $ids = ($this->meta()['exams'] ?? null) === 'slots'
            // Report cards: the order picked is the layout's Exam 1, 2, 3.
            ? $wanted->filter(fn ($id) => in_array($id, $offered, true))->values()
            // The session's order, whatever order they were ticked in.
            : collect($offered)->filter(fn ($id) => $wanted->contains($id))->values();

        $take = match ($this->meta()['exams'] ?? 'many') {
            'one' => 1,
            'two' => 2,
            'slots' => 3,
            default => PHP_INT_MAX,
        };

        if ($this->tab === 'reports') {
            $this->examIds = $ids->take($take)->all();
        }

        $this->memo = [];

        $parts = $this->partOptions();

        if ($this->partId !== null && ! array_key_exists($this->partId, $parts)) {
            $this->partId = null;
        }

        if ($this->partId === null && (count($parts) === 1 || array_key_exists(ExamSheetController::ALL_PARTS, $parts))) {
            $this->partId = (int) array_key_first($parts);
        }

        if ($this->subjectId !== null && ! array_key_exists($this->subjectId, $this->subjectOptions())) {
            $this->subjectId = null;
        }

        $this->subjectIds = array_values(array_filter(
            array_map('intval', $this->subjectIds),
            fn (int $id) => array_key_exists($id, $this->subjectOptions()),
        ));

        $kinds = $this->kindOptions();

        if ($this->kindId !== null && ! array_key_exists($this->kindId, $kinds)) {
            $this->kindId = null;
        }

        if ($this->kindId === null && count($kinds) === 1) {
            $this->kindId = (int) array_key_first($kinds);
        }
    }

    /** @return ?array{group: string, title: string, old: string, what: string, exams: string, classes: string, options: list<string>, file: string, route: string, kind: string} */
    private function meta(): ?array
    {
        return $this->report ? self::reports()[$this->report] ?? null : null;
    }

    /** @return Collection<int, Exam> the session's exams, in their order */
    private function exams(): Collection
    {
        return $this->memo['exams'] ??= app(ExamService::class)->exams();
    }

    /** @return Collection<int, Exam> */
    private function chosenExams(): Collection
    {
        // In examIds' order: the session's for a sheet, the slots picked for a card.
        return $this->memo['chosen'] ??= collect($this->examIds)
            ->map(fn ($id) => $this->exams()->firstWhere('id', (int) $id))
            ->filter()
            ->values();
    }

    /**
     * Every class's parts in the session's exams, one query: exam id => class
     * id => list of sources.
     *
     * @return array<int, array<int, list<string>>>
     */
    private function distribution(): array
    {
        if (isset($this->memo['distribution'])) {
            return $this->memo['distribution'];
        }

        $out = [];

        foreach (ExamComponent::query()->whereIn('exam_id', $this->exams()->pluck('id'))->get(['exam_id', 'school_class_id', 'source']) as $c) {
            $out[(int) $c->exam_id][(int) $c->school_class_id][] = (string) $c->source;
        }

        return $this->memo['distribution'] = $out;
    }

    /** @return array<int, list<int>> exam id => classes with marks in */
    private function marked(): array
    {
        if (isset($this->memo['marked'])) {
            return $this->memo['marked'];
        }

        $service = app(MarkDistributionService::class);

        $own = $this->exams()
            ->mapWithKeys(fn (Exam $e) => [$e->id => array_key_exists($e->id, $this->distribution()) ? $service->markedClassIds($e) : []])
            ->all();

        // A part carried from other exams (IX-X PT from PT-1/2/3) has marks
        // when those exams do, though none are typed in the exam itself.
        $out = $own;

        $carried = ExamComponent::query()
            ->whereIn('exam_id', $this->exams()->pluck('id'))
            ->where('source', ExamComponent::CARRIED)
            ->get(['exam_id', 'school_class_id', 'carried_from']);

        foreach ($carried as $c) {
            $classId = (int) $c->school_class_id;
            $from = array_map('intval', (array) $c->carried_from);

            if (collect($from)->contains(fn (int $id) => in_array($classId, $own[$id] ?? [], true))) {
                $out[(int) $c->exam_id][] = $classId;
            }
        }

        return $this->memo['marked'] = array_map(fn (array $ids) => array_values(array_unique($ids)), $out);
    }

    /** @return array<int, string> exam id => name: the session's exams with a marks distribution */
    private function reportableExams(): array
    {
        if (isset($this->memo['reportable'])) {
            return $this->memo['reportable'];
        }

        // A test typed in another exam's part is not reported on its own.
        $listed = app(ExamService::class)->listedExams()->pluck('id')->all();

        return $this->memo['reportable'] = $this->exams()
            ->filter(fn (Exam $e) => array_key_exists($e->id, $this->distribution()) && in_array($e->id, $listed, true))
            ->mapWithKeys(fn (Exam $e) => [$e->id => $e->name])
            ->all();
    }

    /**
     * The class ids the exam can report on: those that sit it and do not type
     * its marks in another exam. The IA sheet keeps only classes with a part
     * besides the written paper - there is nothing to put beside it otherwise.
     *
     * @return list<int>
     */
    private function examClassIds(Exam $exam): array
    {
        $ids = $exam->classes->pluck('id')->merge(array_keys($this->distribution()[$exam->id] ?? []))
            ->map(fn ($id) => (int) $id)->unique()
            ->reject(fn ($id) => app(ExamService::class)->isTypedElsewhere($exam, $id))
            ->values()->all();

        if (($this->meta()['classes'] ?? null) === 'split') {
            $ids = array_values(array_filter($ids, function ($id) use ($exam) {
                $sources = $this->distribution()[$exam->id][$id] ?? [];

                return in_array(ExamComponent::WRITTEN, $sources, true) && array_diff($sources, [ExamComponent::WRITTEN]) !== [];
            }));
        }

        // The filled tests sheet: only where a part is brought in from tests.
        if (($this->meta()['classes'] ?? null) === 'carried') {
            $ids = array_values(array_filter($ids, fn ($id) => in_array(ExamComponent::CARRIED, $this->distribution()[$exam->id][$id] ?? [], true)));
        }

        return $ids;
    }

    /**
     * The exams of the class picked (owner, 2026-12-09: class, section and
     * stream first, then the exam): exam id => label. None before a class.
     *
     * @return array<int, string>
     */
    private function examOptions(): array
    {
        if (isset($this->memo['examOptions'])) {
            return $this->memo['examOptions'];
        }

        $class = $this->schoolClass();

        if (! $class) {
            return $this->memo['examOptions'] = [];
        }

        return $this->memo['examOptions'] = $this->exams()
            ->filter(fn (Exam $e) => array_key_exists($e->id, $this->reportableExams()) && in_array($class->id, $this->examClassIds($e), true))
            ->mapWithKeys(fn (Exam $e) => [$e->id => $e->name.(in_array($class->id, $this->marked()[$e->id] ?? [], true) ? '' : ' — '.__('no marks yet'))])
            ->all();
    }

    /**
     * The classes a report can be made for: those sitting at least one exam
     * with a marks distribution (for the IA sheet, one with an IA part).
     * Notes: every class of the school.
     *
     * @return array<int, string>
     */
    private function classOptions(): array
    {
        if (isset($this->memo['classOptions'])) {
            return $this->memo['classOptions'];
        }

        if ($this->tab === 'notes') {
            return $this->memo['classOptions'] = app(ClassSectionOptions::class)->classes();
        }

        if (! $this->meta()) {
            return $this->memo['classOptions'] = [];
        }

        $ids = $this->exams()
            ->filter(fn (Exam $e) => array_key_exists($e->id, $this->reportableExams()))
            ->flatMap(fn (Exam $e) => $this->examClassIds($e))
            ->unique()->all();

        return $this->memo['classOptions'] = array_intersect_key(app(ClassSectionOptions::class)->classes(), array_flip($ids));
    }

    private function schoolClass(): ?SchoolClass
    {
        if (! $this->classId || ! array_key_exists($this->classId, $this->classOptions())) {
            return null;
        }

        return $this->memo['class'] ??= SchoolClass::find($this->classId);
    }

    private function section(): ?Section
    {
        return $this->sectionId ? ($this->memo['section'] ??= Section::find($this->sectionId)) : null;
    }

    /** @return array<int, string> section id (0: all of them, or not split) => label */
    private function sectionOptions(): array
    {
        $class = $this->schoolClass();

        if (! $class) {
            return [];
        }

        // The sections the class has students in this session - who a report
        // lists - and that the class still runs.
        $sections = $this->memo['sections'] ??= collect(app(ClassSectionOptions::class)->sections($class->id))
            ->only(Enrollment::query()
                ->where('academic_session_id', app(SchoolContext::class)->sessionId())
                ->where('school_class_id', $class->id)
                ->whereIn('status', ['ACTIVE', 'LEFT'])
                ->whereNotNull('section_id')
                ->distinct()
                ->pluck('section_id')
                ->map(fn ($id) => (int) $id)
                ->all());

        if ($sections->isEmpty()) {
            return [0 => __('Whole class')];
        }

        return [0 => __('All sections')] + $sections->all();
    }

    /** @return array<int, string> the streams of the class (or the section picked) this session */
    private function streamOptions(): array
    {
        $class = $this->schoolClass();

        if (! $class) {
            return [];
        }

        if (isset($this->memo['streams'])) {
            return $this->memo['streams'];
        }

        $catalogue = app(LookupCatalogue::class);

        return $this->memo['streams'] = Enrollment::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->where('school_class_id', $class->id)
            ->when($this->sectionId, fn ($q) => $q->where('section_id', $this->sectionId))
            ->whereNotNull('stream_id')
            ->distinct()
            ->pluck('stream_id')
            ->mapWithKeys(fn ($id) => [(int) $id => (string) ($catalogue->label((int) $id) ?? __('Stream'))])
            ->sort()
            ->all();
    }

    /** @return array<int, string> the parts of the one exam, for All marksheet */
    private function partOptions(): array
    {
        $exam = $this->chosenExams()->first();
        $class = $this->schoolClass();

        if (! in_array($this->report, ['marksheet', 'tabulation'], true) || ! $exam || ! $class) {
            return [];
        }

        return $this->memo['parts'] ??= (function () use ($exam, $class) {
            $parts = app(MarkRegisterService::class)->parts($exam, $class)
                // Tabulation reads marks: the grades are not a part of it.
                ->when($this->report === 'tabulation', fn ($parts) => $parts->reject(fn (array $p) => $p['id'] === MarkRegisterService::GRADES))
                ->mapWithKeys(fn (array $p) => [$p['id'] => $p['id'] === MarkRegisterService::GRADES ? $p['title'] : $p['title'].' · '.__('out of :n', ['n' => $p['marks']])])
                ->all();
            $marked = array_diff_key($parts, [MarkRegisterService::GRADES => true]);

            // All marksheet: every part together, with the total - first, as the usual pick.
            return $this->report === 'marksheet' && count($marked) > 1
                ? [ExamSheetController::ALL_PARTS => __('All parts together (:parts) with the total', ['parts' => implode(' + ', array_map(fn ($t) => explode(' · ', $t)[0], $marked))])] + $parts
                : $parts;
        })();
    }

    /**
     * The class's papers in the exam: subject id => subject, marked and
     * graded apart.
     *
     * @return Collection<int, Subject>
     */
    private function paperSubjects(): Collection
    {
        $exam = $this->chosenExams()->first();
        $class = $this->schoolClass();

        if (! $exam || ! $class) {
            return collect();
        }

        return $this->memo['subjects'] ??= app(ExamService::class)->papersFor($exam, $class)
            ->filter(fn (array $row) => $row['paper'] !== null)
            ->map(fn (array $row) => $row['subject'])
            ->values();
    }

    /** @return array<int, string> */
    private function subjectOptions(): array
    {
        return in_array($this->report, ['ts-subject', 'tabulation', 'ts-theory-practical', 'ts-filled-pt'], true)
            ? $this->paperSubjects()->reject(fn ($s) => $s->isGraded())->mapWithKeys(fn ($s) => [$s->id => $s->fullLabel()])->all()
            : [];
    }

    /** @return array<string, string> the categories of the class's graded subjects */
    private function kindOptions(): array
    {
        return $this->report === 'ts-domain'
            ? $this->paperSubjects()->filter(fn ($s) => $s->isGraded() && $s->kind_id)
                ->mapWithKeys(fn ($s) => [(int) $s->kind_id => (string) ($s->partLabel() ?? __('Graded'))])->all()
            : [];
    }

    /** @return list<string> the chosen exams the class has no marks distribution in */
    private function undistributed(): array
    {
        $class = $this->schoolClass();

        return $class ? $this->chosenExams()
            ->filter(fn (Exam $e) => ! isset($this->distribution()[$e->id][$class->id]))
            ->pluck('name')->all() : [];
    }

    /** @return list<string> the chosen exams with nothing entered for the class */
    private function unmarked(): array
    {
        $class = $this->schoolClass();

        return $class ? $this->chosenExams()
            ->filter(fn (Exam $e) => isset($this->distribution()[$e->id][$class->id]) && ! in_array($class->id, $this->marked()[$e->id] ?? [], true))
            ->pluck('name')->all() : [];
    }

    /** @return list<string> what the report still needs, in the order it is asked */
    private function missing(): array
    {
        $meta = $this->meta();

        if (! $meta) {
            return [__('a report')];
        }

        $out = [];

        if (! $this->schoolClass()) {
            $out[] = __('a class');
        } elseif ($this->sectionId === null) {
            $out[] = __('a section');
        }

        if ($this->chosenExams()->isEmpty()) {
            $out[] = $meta['exams'] === 'one' ? __('an exam') : __('the exams');
        }

        if (in_array('per_page', $meta['options'], true) && (! ctype_digit($this->perPage) || (int) $this->perPage < 1 || (int) $this->perPage > 10)) {
            $out[] = __('students a page, 1 to 10');
        }

        if (in_array('part', $meta['options'], true) && $this->partId === null && $this->schoolClass()) {
            $out[] = __('which marks');
        }

        if (in_array('kind', $meta['options'], true) && $this->kindId === null && $this->schoolClass()) {
            $out[] = __('a category');
        }

        if ($this->undistributed() !== []) {
            $out[] = __('a marks distribution');
        }

        // A class with no layout (or none with pages) prints on the standard card.

        return $out;
    }

    private function dmy(string $ymd): ?string
    {
        if ($ymd === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $ymd)->format('d-m-Y');
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------- notes

    /** The exam whose roster the notes list reads: the one picked, else the session's first. */
    private function noteExam(): ?Exam
    {
        return $this->chosenExams()->first() ?? $this->exams()->first();
    }

    private function loadNotes(): void
    {
        $this->noteRows = [];
        $this->notes = [];
        $this->promoteTo = '';

        if ($this->tab !== 'notes') {
            return;
        }

        $this->memo = [];
        $class = $this->schoolClass();
        $exam = $this->noteExam();

        if (! $class || $this->sectionId === null || ! $exam) {
            return;
        }

        $sheet = app(ExamSheetService::class)->sheet($exam, $class, $this->section(), array_filter(['students' => 'active', 'stream' => $this->streamId]));

        foreach ($sheet['students'] as $s) {
            $id = (int) $s['student']->id;
            $this->noteRows[] = [
                'id' => $id,
                'roll' => (string) ($s['roll'] ?? ''),
                'name' => (string) $s['name'],
                'adm' => (string) $s['admission_no'],
                'section' => (string) ($s['section']?->name ?? ''),
                // The RTE badge beside the name (owner, 2026-10-15).
                'rte' => $s['student']->isRte(),
            ];
            $this->notes[$id] = $this->noteValues($s['note']);
        }

        $this->promoteTo = $this->suggestPromotion($class);
    }

    /**
     * @param  array<string, mixed>  $note
     * @return array{promoted_to: string, remark: string, height_cm: string, weight_kg: string}
     */
    private function noteValues(array $note): array
    {
        $number = fn ($v) => $v === null || $v === '' ? '' : ExamSheetService::number((float) $v);

        return [
            'promoted_to' => (string) ($note['promoted_to'] ?? ''),
            'remark' => (string) ($note['remark'] ?? ''),
            'height_cm' => (string) $number($note['height_cm'] ?? null),
            'weight_kg' => (string) $number($note['weight_kg'] ?? null),
        ];
    }

    /** The next class in the school's order, and this section's name - "Class IX-A". */
    private function suggestPromotion(SchoolClass $class): string
    {
        $next = SchoolClass::query()->ordered()->get()
            ->skipUntil(fn (SchoolClass $c) => $c->id === $class->id)
            ->skip(1)
            ->first();

        if (! $next) {
            return '';
        }

        $section = $this->section();

        return $section ? $next->name.'-'.$section->name : $next->name;
    }

    // ------------------------------------------------------------- rules

    private function loadRules(): void
    {
        $settings = app(ExamSheetService::class)->settings();
        $text = fn ($v) => $v === null ? '' : ExamSheetService::number((float) $v);

        $this->rules = [
            'divisions' => collect($settings['divisions'])->map(fn ($b) => ['label' => (string) $b['label'], 'min' => (string) $text($b['min'])])->values()->all(),
            'theory_pass_percent' => (string) $text($settings['theory_pass_percent']),
            'ranked' => (string) $settings['ranked'],
            'rank_style' => (string) $settings['rank_style'],
            'carried_rounding' => (string) $settings['carried_rounding'],
            'absent_tests' => (string) $settings['absent_tests'],
            // A radio pair: yes rounds, no reads the percentage as it is.
            'round_before_grade' => $settings['round_before_grade'] ? 'yes' : 'no',
        ];
    }

    /** The layout the chosen class's report cards print from. */
    private function cardLayout(): ?ReportLayout
    {
        $class = $this->schoolClass();

        if (! $class) {
            return null;
        }

        if (! array_key_exists('layout', $this->memo)) {
            $this->memo['layout'] = app(ReportLayoutService::class)->layoutFor($class);
        }

        return $this->memo['layout'];
    }
}
