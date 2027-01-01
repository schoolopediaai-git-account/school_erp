<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\FeeReceipt;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Services\Chatbot\Access;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\Chatbot\StudentFinder;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionReportService;
use App\Services\FeeReportService;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Insidedigit\ErpLicence\License;

/**
 * The fee questions: what a student owes and has paid, who in a class is
 * late, what came in on a day or in a month, one receipt by its number, a
 * student's concessions - and, for a parent, the receipts of their own
 * children.
 *
 * Read-only, and through what the fee screens themselves read:
 * FeeCalculationService::quote (Collect fees and the fee record - it works
 * a late fee out without posting it), FeeReportService::dues / defaulters
 * (Fee dues), FeeCollectionReportService::summary (the collection report)
 * and FeeCalculationService::reliefSummary (the fee record's relief cards).
 *
 * The fee screens are school-wide for whoever holds the ability, so the
 * bot is never wider than they are; it is narrower where it names
 * students: a student, a class's list of names and a receipt are read
 * inside TeachingScope, so a role that holds Fee dues but is a class
 * teacher only gets the students of their own classes. A parent reads
 * their own children only, through ParentScope.
 *
 * The parent's "fees due" answer is ParentIntents' (intent:parent_fees);
 * this topic only adds what the parent has paid.
 */
final class Fees extends Topic
{
    /** Words that mean "the money for school". */
    private const FEE = ['fee', 'fees', 'tuition', 'late fee'];

    /** Words that mean "still to pay". */
    private const DUE = [
        'due', 'dues', 'balance', 'pending', 'outstanding', 'unpaid', 'not paid', 'remaining', 'owe', 'owes', 'owed',
        'baki', 'baaki', 'arrear', 'arrears', 'defaulter', 'defaulters', 'late',
    ];

    /** Receipts listed in one answer - a chat line, not the page. */
    private const RECEIPTS_MAX = 5;

    public function __construct(
        private readonly FeeCalculationService $fees,
        private readonly FeeReportService $reports,
        private readonly FeeCollectionReportService $collection,
        private readonly TeachingScope $scope,
        private readonly ParentScope $parents,
        private readonly StudentFinder $finder,
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
    ) {}

    /**
     * The examples name no person: every example word joins the bot's
     * vocabulary, and a name there stops being read as a student's name.
     */
    public function questions(): array
    {
        $date = DataTopics::PROPERTIES['date'];
        $month = DataTopics::PROPERTIES['month'];

        return [
            'fee_dues_student' => [
                'label' => 'Fees due of a student',
                'audience' => 'staff',
                'abilities' => ['fees.dues', 'fees.collect'],
                'words' => [self::FEE, self::DUE],
                'examples' => ['Fees due of this student', 'How much fee is pending for my student?', 'Fee balance of a student'],
                'description' => 'What one student still has to pay this session: due now, late, the total left and the next instalment. Late fee worked out to today.',
                'properties' => [
                    'name' => DataTopics::PROPERTIES['name'],
                    'student_id' => DataTopics::PROPERTIES['student_id'],
                    'class_id' => DataTopics::PROPERTIES['class_id'],
                    'section_id' => DataTopics::PROPERTIES['section_id'],
                ],
            ],
            'fee_dues_class' => [
                'label' => 'Fee defaulters of a class',
                'audience' => 'staff',
                'abilities' => ['fees.dues'],
                'words' => [self::FEE, self::DUE, ['class', 'section', 'school', 'count', 'total', 'who', 'list', 'all', 'student', 'students', 'defaulter', 'defaulters']],
                'examples' => ['Fee defaulters of class 6 A', 'Who has not paid fees in class VI?', 'Total fees due in the school'],
                'description' => 'Students whose fees are late (past the due date), for one class or section or the whole school: how many, how much, and their names; also everything still to pay this session.',
                'properties' => [
                    'class_id' => DataTopics::PROPERTIES['class_id'],
                    'section_id' => DataTopics::PROPERTIES['section_id'],
                ],
            ],
            'fee_collection' => [
                'label' => 'Fees collected today or this month',
                'audience' => 'staff',
                'abilities' => ['fees.dues'],
                'words' => [
                    ['collected', 'collection', 'received', 'income', 'takings', 'jama'],
                    ['fee', 'fees', 'today', 'yesterday', 'thismonth', 'lastmonth', 'month', 'amount', 'count', 'total', 'cash'],
                ],
                'examples' => ['How much fee was collected today?', 'Fee collection this month', 'Fees collected yesterday', 'Fee collection in August'],
                'description' => 'Money taken at the fee counter on one day or in one month: the number of receipts, the total, and the total by payment mode. Cancelled receipts are not counted.',
                'properties' => ['date' => $date, 'month' => $month, 'class_id' => DataTopics::PROPERTIES['class_id'], 'section_id' => DataTopics::PROPERTIES['section_id']],
            ],
            'fee_receipt' => [
                'label' => 'Find a fee receipt by its number',
                'audience' => 'staff',
                'abilities' => ['fees.collect', 'fees.dues'],
                'words' => [['receipt', 'receipts'], ['number', 'no', 'details', 'detail', 'find', 'show', 'check', 'whose']],
                'examples' => ['Receipt number 2026-27/00012', 'Show receipt no 15', 'Whose receipt is 00031?'],
                'description' => 'One fee receipt by its number: whose it is, the amount, the date, the payment mode and whether it was cancelled.',
                'properties' => [
                    'receipt_no' => ['type' => 'string', 'description' => 'the receipt number as typed, e.g. "2026-27/00012" or "12"'],
                ],
                'required' => ['receipt_no'],
            ],
            'fee_paid_student' => [
                'label' => 'Fees paid by a student',
                'audience' => 'staff',
                'abilities' => ['fees.collect', 'fees.dues'],
                // Not "payment" alone: "salary payment last month" is payroll's.
                'words' => [['fee', 'fees', 'receipt', 'receipts'], ['paid', 'last', 'latest', 'recent', 'history', 'deposited']],
                'examples' => ['Fees paid by this student', 'Last fee payment of a student', 'Recent fee receipts of a student'],
                'description' => 'What one student has paid this session: the total, the number of receipts and the latest receipts.',
                'properties' => [
                    'name' => DataTopics::PROPERTIES['name'],
                    'student_id' => DataTopics::PROPERTIES['student_id'],
                    'class_id' => DataTopics::PROPERTIES['class_id'],
                    'section_id' => DataTopics::PROPERTIES['section_id'],
                ],
            ],
            'fee_concession_student' => [
                'label' => 'Concession of a student',
                'audience' => 'staff',
                'abilities' => ['fees.dues', 'fees.concession'],
                'words' => [
                    ['concession', 'concessions', 'discount', 'waiver', 'waived', 'waive', 'scholarship', 'relief', 'chhoot', 'chhut'],
                    ['fee', 'fees', 'amount', 'given', 'got', 'get', 'has', 'student', 'total', 'what', 'which', 'of', 'for'],
                ],
                'examples' => ['Fee concession of this student', 'What concession has the student got?', 'Discount given to a student'],
                'description' => 'The concessions one student has this session and how much they took off, plus fees and late fees waived.',
                'properties' => [
                    'name' => DataTopics::PROPERTIES['name'],
                    'student_id' => DataTopics::PROPERTIES['student_id'],
                    'class_id' => DataTopics::PROPERTIES['class_id'],
                    'section_id' => DataTopics::PROPERTIES['section_id'],
                ],
            ],
            'fee_parent_receipts' => [
                'label' => 'Fees we have paid',
                'audience' => 'parent',
                // The parent's child pages (and the app's Fees page) ride students.view.
                'abilities' => ['students.view'],
                'words' => [['fee', 'fees', 'payment', 'payments', 'receipt', 'receipts'], ['paid', 'receipt', 'receipts', 'last', 'latest', 'recent', 'history', 'deposited']],
                'examples' => ['How much fees have we paid?', 'My fee receipts', 'Last fee payment'],
                'description' => 'What the parent has paid this session for each of their own children: the total and the latest receipts.',
                'properties' => ['child_name' => DataTopics::PROPERTIES['child_name']],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return match ($ask->question) {
            'fee_dues_student' => $this->duesStudent($ask),
            'fee_dues_class' => $this->duesClass($ask),
            'fee_collection' => $this->collection($ask),
            'fee_receipt' => $this->receipt($ask),
            'fee_paid_student' => $this->paidStudent($ask),
            'fee_concession_student' => $this->concessionStudent($ask),
            'fee_parent_receipts' => $this->parentReceipts($ask),
            default => $this->denied($ask),
        };
    }

    // ------------------------------------------------------------ dues

    /** One student's dues - or, with no name given, the class's or the school's. */
    private function duesStudent(Ask $ask): ChatReply
    {
        if ($this->noStudentNamed($ask) && $this->access($ask, 'fees.dues')) {
            return $this->duesClass($ask);
        }

        $student = $this->student($ask);

        if ($student instanceof ChatReply) {
            return $student;
        }

        // Read-only: quote() works the late fee out to today without posting it.
        $quote = $this->fees->quote($student);
        $lines = [$this->who($student).':'];

        if ($quote['total'] <= 0.004) {
            $lines[] = 'Nothing is due. Every fee of this session is paid.';
        } else {
            $now = (float) collect($quote['lines'])->filter(fn (array $l) => $l['days_overdue'] > 0 || ($l['due_date'] !== null && CarbonImmutable::parse($l['due_date'])->lte(CarbonImmutable::today())))->sum('balance');

            $lines[] = match (true) {
                $now <= 0.004 => 'Nothing is due today.',
                $quote['overdue'] > 0.004 => 'Due now: '.Money::rupees($now).', of which '.Money::rupees($quote['overdue']).' is late.',
                default => 'Due now: '.Money::rupees($now).'.',
            };
            $lines[] = 'Total outstanding this session: '.Money::rupees($quote['total']).'.';

            $next = collect($quote['lines'])->first(fn (array $l) => $l['due_date'] !== null && CarbonImmutable::parse($l['due_date'])->isAfter(CarbonImmutable::today()));

            if ($next !== null) {
                $lines[] = 'Next: '.$next['head'].' '.$next['label'].', '.Money::rupees((float) $next['balance']).', due on '.CarbonImmutable::parse($next['due_date'])->format('d/m/Y').'.';
            }
        }

        if ($quote['advance'] > 0.004) {
            $lines[] = 'Paid in advance: '.Money::rupees($quote['advance']).'.';
        }

        return $this->answered($ask, implode("\n", $lines), $this->studentLinks($ask, $student));
    }

    /** Who is late with fees in a class, a section or the school. */
    private function duesClass(Ask $ask): ChatReply
    {
        if (! $this->access($ask, 'fees.dues')) {
            return $this->denied($ask);
        }

        // "Fee dues of Rahul" asked in a class's words - the student, when one is named and found.
        if (! $this->noStudentNamed($ask) && $this->finder->find($ask->user, $ask->nameWords(), $ask->classId(), $ask->sectionId())['students']->isNotEmpty()) {
            return $this->duesStudent($ask);
        }

        [$classId, $sectionId, $where] = $this->place($ask);

        if ($classId !== null && ! $this->scope->allowsSection($ask->user, $classId, $sectionId)) {
            return $this->answered($ask, 'That class is not one of yours.');
        }

        $filters = ['class' => $classId, 'section' => $sectionId];
        $late = $this->inScope($ask, $this->reports->defaulters($filters));
        $all = $this->inScope($ask, $this->reports->dues($filters));

        $lines = [];

        if ($late->isEmpty()) {
            $lines[] = $where.': nobody is late with fees.';
        } else {
            $lines[] = $where.': '.$late->count().' '.($late->count() === 1 ? 'student is' : 'students are').' late with fees, owing '.Money::rupees((float) $late->sum('balance')).' in all.';
            $lines[] = 'Late: '.$this->names($late->sortByDesc('balance')->map(fn (array $r) => $r['name'].' ('.Money::rupees((float) $r['balance']).')')).'.';
        }

        if ($all->isNotEmpty()) {
            $lines[] = 'Total outstanding this session, late or not: '.Money::rupees((float) $all->sum('balance')).' from '.$all->count().' '.($all->count() === 1 ? 'student' : 'students').'.';
        }

        $params = array_filter(['view' => 'defaulters', 'class' => $classId, 'section' => $sectionId]);

        return $this->answered($ask, implode("\n", $lines), [$this->link($ask->user, 'Open fee dues', 'fees.dues', $params, 'fees.dues')]);
    }

    // ------------------------------------------------------------ money in

    private function collection(Ask $ask): ChatReply
    {
        $today = CarbonImmutable::today();
        $day = $ask->date();
        $month = $ask->month();

        if ($day !== null) {
            [$from, $to] = [$day, $day];
            $when = $day->isSameDay($today) ? 'Today ('.$day->format('d/m/Y').')' : $day->format('d/m/Y');
        } else {
            [$year, $m] = $month ?? [$today->year, $today->month];
            $from = CarbonImmutable::create($year, $m, 1);
            $to = $from->endOfMonth();
            $when = $from->format('F Y');

            // A question with no day and no month that says "today" nowhere -
            // "fee collection" - is read as today, the report's own default.
            if ($month === null && ! $ask->has('month')) {
                [$from, $to] = [$today, $today];
                $when = 'Today ('.$today->format('d/m/Y').')';
            }
        }

        [$classId, $sectionId, $where] = $this->place($ask);
        $filters = ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'class_id' => $classId, 'section_id' => $sectionId];
        $summary = $this->collection->summary($filters);
        $scope = $classId !== null ? ' ('.$where.')' : '';

        if ($summary['receipts'] === 0) {
            $text = $when.$scope.': no fees were collected.';
        } else {
            $lines = [$when.$scope.': '.Money::rupees($summary['total']).' collected in '.$summary['receipts'].' '.($summary['receipts'] === 1 ? 'receipt' : 'receipts').'.'];

            if ($summary['fine'] > 0.004) {
                $lines[] = 'Late fees in it: '.Money::rupees($summary['fine']).'.';
            }

            if ($summary['by_mode'] !== []) {
                $lines[] = 'By mode: '.implode(', ', array_map(fn (array $m) => $m['mode'].' '.Money::rupees($m['total']), $summary['by_mode'])).'.';
            }

            if ($summary['cancelled'] > 0) {
                $lines[] = $summary['cancelled'].' cancelled '.($summary['cancelled'] === 1 ? 'receipt is' : 'receipts are').' not counted.';
            }

            $text = implode("\n", $lines);
        }

        $params = array_filter(['from' => $from->toDateString(), 'to' => $to->toDateString(), 'class' => $classId, 'section' => $sectionId]);

        return $this->answered($ask, $text, [$this->link($ask->user, 'Open the collection report', 'reports.fees.collection', $params, 'fees.dues')]);
    }

    private function receipt(Ask $ask): ChatReply
    {
        $typed = $ask->string('receipt_no') ?? $this->receiptNoIn($ask->text);

        if ($typed === null) {
            return $this->clarify($ask, 'Which receipt? Type its number, for example "receipt number 2026-27/00012".');
        }

        $receipt = $this->findReceipt($typed);

        if ($receipt === null) {
            return $this->answered($ask, 'No receipt has the number '.$typed.'.');
        }

        $student = $receipt->student;

        if ($student === null || ! $this->scope->allowsStudent($ask->user, $student, (int) $receipt->academic_session_id)) {
            return $this->answered($ask, 'Receipt '.$receipt->receipt_no.' is not for a student of your classes.');
        }

        $lines = ['Receipt '.$receipt->receipt_no.': '.$this->who($student, (int) $receipt->academic_session_id).'.'];
        $lines[] = Money::rupees((float) $receipt->total_amount).' on '.$receipt->receipt_date?->format('d/m/Y').' by '.($this->lookups->label((int) $receipt->mode_id) ?? 'unknown mode').'.';

        if ((float) $receipt->fine_amount > 0.004) {
            $lines[] = 'Late fee in it: '.Money::rupees((float) $receipt->fine_amount).'.';
        }

        if ((float) $receipt->advance_amount > 0.004) {
            $lines[] = 'Kept as advance: '.Money::rupees((float) $receipt->advance_amount).'.';
        }

        if ($receipt->isCancelled()) {
            $lines[] = 'This receipt was cancelled'.($receipt->cancelled_at ? ' on '.$receipt->cancelled_at->format('d/m/Y') : '').'. Its money is not counted.';
        }

        return $this->answered($ask, implode("\n", $lines), [
            $this->link($ask->user, 'Open the receipt', 'fees.receipt', ['receipt' => $receipt->id], 'fees.collect'),
            $this->link($ask->user, 'Open '.$student->first_name.'’s fee record', 'fees.student', ['student' => $student->id], 'fees.dues'),
        ]);
    }

    private function paidStudent(Ask $ask): ChatReply
    {
        // "Receipt number 12" said in a payment's words.
        if ($this->noStudentNamed($ask) && $this->receiptNoIn($ask->text) !== null) {
            return $this->receipt($ask);
        }

        $student = $this->student($ask);

        if ($student instanceof ChatReply) {
            return $student;
        }

        $receipts = $this->receiptsOf($student->id);
        $text = $this->who($student).":\n".$this->paidLines($receipts);

        return $this->answered($ask, $text, $this->studentLinks($ask, $student));
    }

    // ------------------------------------------------------------ relief

    private function concessionStudent(Ask $ask): ChatReply
    {
        $student = $this->student($ask);

        if ($student instanceof ChatReply) {
            return $student;
        }

        $relief = $this->fees->reliefSummary($student);
        $lines = [$this->who($student).':'];

        if ($relief['concessions'] === [] && $relief['concession'] <= 0.004) {
            $lines[] = 'No concession this session.';
        } else {
            $lines[] = 'Concession this session: '.Money::rupees((float) $relief['concession']).'.';

            if ($relief['concessions'] !== []) {
                $lines[] = 'Given: '.$this->names(array_map(fn (array $c) => $c['name'].($c['reason'] ? ' ('.$c['reason'].')' : ''), $relief['concessions'])).'.';
            }
        }

        if ($relief['waived'] > 0.004) {
            $lines[] = 'Waived off: '.Money::rupees((float) $relief['waived']).($relief['fine_waived'] > 0.004 ? ', of which late fee '.Money::rupees((float) $relief['fine_waived']) : '').'.';
        }

        return $this->answered($ask, implode("\n", $lines), $this->studentLinks($ask, $student));
    }

    // ------------------------------------------------------------ parent

    private function parentReceipts(Ask $ask): ChatReply
    {
        if (! $this->parents->isParent($ask->user)) {
            return $this->denied($ask);
        }

        // The fees module switched off by the licence is off for the parent too.
        if (LicenseModules::isOff('fees.collect', app(License::class)->current()->disabledModules())) {
            return $this->answered($ask, 'This is not part of the school’s licence.');
        }

        $children = $this->children($ask);

        if ($children->isEmpty()) {
            return $this->answered($ask, 'No child is linked to your login yet. Please ask the school office.');
        }

        $blocks = $children->map(fn (Student $child) => $this->childLabel($child).":\n".$this->paidLines($this->receiptsOf($child->id)))->all();
        $blocks[] = 'The Fees page on the school app shows every receipt, and you can download each one there.';

        return $this->answered($ask, implode("\n\n", $blocks));
    }

    // ------------------------------------------------------------ helpers

    /** @return Collection<int, FeeReceipt> this session's receipts of a student, newest first */
    private function receiptsOf(int $studentId): Collection
    {
        return FeeReceipt::query()
            ->where('student_id', $studentId)
            ->where('academic_session_id', $this->context->sessionId())
            ->orderByDesc('receipt_date')
            ->orderByDesc('id')
            ->get();
    }

    /** @param  Collection<int, FeeReceipt>  $receipts */
    private function paidLines(Collection $receipts): string
    {
        $issued = $receipts->reject(fn (FeeReceipt $r) => $r->isCancelled());

        if ($issued->isEmpty()) {
            return 'Nothing has been paid this session yet.';
        }

        $lines = ['Paid this session: '.Money::rupees((float) $issued->sum('total_amount')).' in '.$issued->count().' '.($issued->count() === 1 ? 'receipt' : 'receipts').'.'];

        foreach ($issued->take(self::RECEIPTS_MAX) as $receipt) {
            $lines[] = '• '.$receipt->receipt_date?->format('d/m/Y').' — '.Money::rupees((float) $receipt->total_amount).', receipt '.$receipt->receipt_no.' ('.($this->lookups->label((int) $receipt->mode_id) ?? '—').')';
        }

        if ($issued->count() > self::RECEIPTS_MAX) {
            $lines[] = 'and '.($issued->count() - self::RECEIPTS_MAX).' older.';
        }

        return implode("\n", $lines);
    }

    /** A receipt number in the typed question: "2026-27/00012", "R-15" or "15". */
    private function receiptNoIn(string $text): ?string
    {
        if (preg_match('~\b(\d{4}-\d{2}/\d+)\b~', $text, $m) === 1) {
            return $m[1];
        }

        if (preg_match_all('~(?<![\w/-])([A-Za-z]*[-/]?\d{1,8})(?![\w/-])~u', $text, $all) > 0) {
            // The last number typed - "receipt no 12", not a class "6".
            return (string) end($all[1]);
        }

        return null;
    }

    /** By the number as stored, else by its running number - this session's first. */
    private function findReceipt(string $typed): ?FeeReceipt
    {
        $exact = FeeReceipt::query()->where('receipt_no', $typed)->with('student')->orderByDesc('id')->first();

        if ($exact !== null) {
            return $exact;
        }

        if (preg_match('~(\d+)$~', $typed, $m) !== 1) {
            return null;
        }

        $padded = str_pad(ltrim($m[1], '0') ?: '0', 5, '0', STR_PAD_LEFT);
        $sessionId = $this->context->sessionId();

        return FeeReceipt::query()
            ->where(fn ($q) => $q->where('receipt_no', $padded)->orWhere('receipt_no', 'like', '%/'.$padded))
            ->with('student')
            ->orderByRaw('academic_session_id = ? DESC', [$sessionId ?? 0])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The class and section asked about - from the question, with a
     * section only under its class - and how to name it.
     *
     * @return array{0: ?int, 1: ?int, 2: string}
     */
    private function place(Ask $ask): array
    {
        $classId = $ask->classId();
        $sectionId = $classId !== null ? $ask->sectionId() : null;

        if ($classId === null) {
            $scoped = $this->scope->sections($ask->user) !== null;

            return [null, null, $scoped ? 'Your classes' : 'The whole school'];
        }

        $class = SchoolClass::query()->find($classId);
        $section = $sectionId !== null ? Section::query()->find($sectionId) : null;

        return [$classId, $sectionId, trim(($class->name ?? 'Class').($section ? ' '.$section->name : ''))];
    }

    /**
     * Dues rows of the students this person may see - every row for a role
     * that sees the whole school.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function inScope(Ask $ask, Collection $rows): Collection
    {
        if ($this->scope->seesEverything($ask->user)) {
            return $rows;
        }

        $ids = $this->scope->onStudents(Student::query(), $ask->user)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $rows->filter(fn (array $r) => in_array($r['student_id'], $ids, true))->values();
    }

    private function noStudentNamed(Ask $ask): bool
    {
        return $ask->int('student_id') === null && $ask->int('student') === null && $ask->slots->studentId === null
            && $ask->nameWords() === [];
    }

    private function access(Ask $ask, string $ability): bool
    {
        return app(Access::class)->allows($ask->user, $ability);
    }

    /** "Rahul Sharma (VI / A)" */
    private function who(Student $student, ?int $sessionId = null): string
    {
        $enrollment = $student->enrollments()
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->with(['schoolClass', 'section'])
            ->latest('id')
            ->first();

        return $student->fullName().' ('.($enrollment?->classLabel() ?? 'no class this session').')';
    }

    private function childLabel(Student $child): string
    {
        $label = $child->currentEnrollment?->classLabel();

        return $child->fullName().' ('.($label ?? 'no class this session').')';
    }

    /** @return list<array{label: string, url: string}|null> */
    private function studentLinks(Ask $ask, Student $student): array
    {
        return [
            $this->link($ask->user, 'Open '.$student->first_name.'’s fee record', 'fees.student', ['student' => $student->id], 'fees.dues'),
            $this->link($ask->user, 'Collect fees', 'fees.collect', ['student' => $student->id], 'fees.collect'),
        ];
    }
}
