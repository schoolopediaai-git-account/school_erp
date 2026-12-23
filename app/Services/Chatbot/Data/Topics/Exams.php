<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamMark;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Services\Chatbot\Access;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\Chatbot\Normalizer;
use App\Services\ExamService;
use App\Services\ExamSheetService;
use App\Services\MarkEntryService;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use Illuminate\Support\Collection;
use Insidedigit\ErpLicence\License;

/**
 * Exams, marks and results, for the chatbot - read only.
 *
 * Every figure comes from what the exam screens read:
 *
 *  - the exams of this session: ExamService::exams() (Exams page);
 *  - a section's marks worked out - totals, percentages, ranks, who has not
 *    passed: ExamSheetService::sheet(), the same sheet Exam reports print;
 *  - which subject lists are still open: MarkEntryService::sheets(), Marks
 *    entry's own list, already cut to the lists this person may enter;
 *  - a parent's child's result: the stored, published Result only, without
 *    the rank - exactly what the parent app's Results page sends
 *    (Api\V1\ResultController).
 *
 * Staff scope is the screens': a whole section's figures (toppers, who has
 * not passed) need Results or Exam reports and the section inside
 * TeachingScope - the Results page's own test. One student's marks show the
 * subjects the person may enter (MarkEntryService::teaching) unless they may
 * read the section's results; the total, percentage and rank only when every
 * subject is shown, so a subject teacher never learns the other subjects'
 * marks through a total.
 */
final class Exams extends Topic
{
    /** Words that say "marks / result". */
    private const MARK = ['mark', 'marks', 'score', 'scores', 'scored', 'result', 'results', 'rank', 'position', 'percent', 'percentage', 'grade', 'grades', 'marksheet', 'mark sheet', 'report card'];

    /** Words that say "an exam" - the noun, and the words exam names are made of. */
    private const EXAM = ['exam', 'exams', 'examination', 'test', 'tests', 'half', 'halfyearly', 'annual', 'term', 'periodic', 'unit', 'quarterly', 'final', 'midterm', 'mid term', 'pre board', 'preboard', 'sa1', 'sa2', 'fa1', 'fa2', 'pt1', 'pt2', 'pt3', 'pt4'];

    private const EXAM_NOUN = ['exam', 'exams', 'examination', 'examinations', 'tests'];

    private const TOP = ['topper', 'toppers', 'topped', 'top', 'highest', 'best', 'first rank', 'rank holder', 'rank holders'];

    private const FAIL = ['fail', 'failed', 'failing', 'fails', 'not passed', 'not pass', 'compartment', 'below', 'less than', 'weak', 'lowest'];

    private const PENDING = ['pending', 'remaining', 'left', 'missing', 'incomplete', 'not entered', 'not submitted', 'not filled', 'not done', 'yet to', 'still', 'unfilled', 'status'];

    /** "marks" as typed, never the canonical "mark": "attendance pending to mark" is not ours. */
    private const ENTRY = ['marks', 'marks entry', 'mark entry', 'marksheet', 'mark sheet', 'marks list', 'subject list', 'subject lists'];

    private const LIST = ['list', 'which', 'all', 'upcoming', 'names', 'session', 'year', 'schedule', 'count'];

    private const CHILD = ['student', 'child', 'children', 'son', 'daughter', 'kid', 'kids', 'ward', 'my', 'his', 'her'];

    /** How many toppers an answer lists unless asked for more. */
    private const TOPPERS = 3;

    /** Who may read a whole section's results (the Results and Exam reports pages). */
    private const SECTION_READ = ['exams.results', 'exams.reports'];

    public function __construct(
        private readonly Access $access,
        private readonly TeachingScope $scope,
        private readonly Normalizer $normalizer,
        private readonly SchoolContext $context,
    ) {}

    public function questions(): array
    {
        $exam = ['type' => 'string', 'description' => 'the exam name as typed, e.g. "Half Yearly"; leave out for the latest exam'];

        return [
            // The specific ones first: on a tie the first question wins.
            'exam_marks_pending' => [
                'label' => 'Whose marks are still pending in an exam?',
                'audience' => 'staff',
                'abilities' => ['exam.marks.enter', 'exam.marks.register', 'exam.marks.all'],
                'words' => [self::PENDING, self::ENTRY],
                'examples' => ['Which marks are pending in Half Yearly?', 'Marks entry status of Periodic Test 1', 'Which subject lists are not submitted?', 'My pending marks'],
                'description' => 'Which subject lists (class, section, subject) still have marks to enter or are not submitted, for an exam - only the lists the person may enter.',
                'properties' => ['exam' => $exam, 'class_id' => DataTopics::PROPERTIES['class_id'], 'section_id' => DataTopics::PROPERTIES['section_id']],
            ],
            'exam_failing' => [
                'label' => 'Who has not passed in an exam?',
                'audience' => 'staff',
                'abilities' => self::SECTION_READ,
                'words' => [self::FAIL, [...self::EXAM, 'mark', 'marks', 'result', 'results', 'score', 'subject', 'subjects']],
                'examples' => ['Who failed in Half Yearly in Class VI A?', 'Students below 40 percent in Periodic Test 1', 'Failed students of Class 6 B in the annual exam'],
                'description' => 'The students of a class or section who did not pass an exam (with the subjects), or whose percentage is below a number.',
                'properties' => [
                    'exam' => $exam,
                    'class_id' => DataTopics::PROPERTIES['class_id'],
                    'section_id' => DataTopics::PROPERTIES['section_id'],
                    'below' => ['type' => 'integer', 'description' => 'a percentage: list the students below it instead of those who failed'],
                ],
                'required' => ['class_id'],
            ],
            'exam_toppers' => [
                'label' => 'Who are the toppers of a class in an exam?',
                'audience' => 'staff',
                'abilities' => self::SECTION_READ,
                'words' => [self::TOP, [...self::EXAM, 'mark', 'marks', 'result', 'results', 'score', 'scored', 'rank', 'percent']],
                'examples' => ['Toppers of Class VI A in Half Yearly', 'Who topped Class 6 in the annual exam?', 'Top 5 in Class VII in Periodic Test 1'],
                'description' => 'The top students of a class or section in an exam, by percentage, with their marks.',
                'properties' => [
                    'exam' => $exam,
                    'class_id' => DataTopics::PROPERTIES['class_id'],
                    'section_id' => DataTopics::PROPERTIES['section_id'],
                    'top' => ['type' => 'integer', 'description' => 'how many toppers to list (default 3)'],
                ],
                'required' => ['class_id'],
            ],
            'exam_student_marks' => [
                'label' => 'What are a student’s marks in an exam?',
                'audience' => 'staff',
                'abilities' => ['exam.marks.enter', 'exam.marks.register', 'exam.marks.all', ...self::SECTION_READ],
                'words' => [self::MARK, self::EXAM],
                'examples' => ['Marks of a student in the half yearly exam', 'What did the student score in periodic test 1?', 'Rank of a student in the annual exam', 'Result of a student in term 1'],
                'description' => 'One student\'s marks in an exam, subject by subject, with the total, percentage and rank in the section when the person may see every subject.',
                'properties' => ['exam' => $exam, 'name' => DataTopics::PROPERTIES['name'], 'student_id' => DataTopics::PROPERTIES['student_id']],
            ],
            'exam_list' => [
                'label' => 'Which exams are there this session?',
                'audience' => 'staff',
                'abilities' => ['exams.view', 'exams.setup', 'exam.marks.enter', 'exam.marks.register', ...self::SECTION_READ],
                'words' => [self::EXAM_NOUN, self::LIST],
                'examples' => ['List of exams this session', 'Which exams are there?', 'Show all exams'],
                'description' => 'The exams of this session, with their kind, dates and how many classes sit each.',
                'properties' => [],
            ],
            'exam_child_result' => [
                'label' => 'What is my child’s result?',
                'audience' => 'parent',
                // The parent app's Results page rides students.view (ReadsOneStudent).
                'abilities' => ['students.view'],
                'words' => [[...self::MARK, 'performance'], self::CHILD],
                'examples' => ['My child’s result', 'What marks did my son get?', 'Show my daughter’s report card', 'How did my child do in the exam?'],
                'description' => 'The parent\'s own child\'s latest published result: subject marks, total, percentage, grade and pass status.',
                'properties' => ['child_name' => DataTopics::PROPERTIES['child_name'], 'result' => ['type' => 'string', 'description' => 'the result\'s name, e.g. "Term 1"; leave out for the latest']],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        if (LicenseModules::isOff('exams.results', app(License::class)->current()->disabledModules())) {
            return $this->denied($ask, 'Exams are not part of this school’s licence.');
        }

        return match ($ask->question) {
            'exam_list' => $this->examList($ask),
            'exam_student_marks' => $this->studentMarks($ask),
            'exam_toppers' => $this->toppers($ask),
            'exam_failing' => $this->failing($ask),
            'exam_marks_pending' => $this->pending($ask),
            'exam_child_result' => $this->childResult($ask),
            default => $this->clarify($ask, 'Please ask about exams, marks or results.'),
        };
    }

    // ================================================================ answers

    private function examList(Ask $ask): ChatReply
    {
        $exams = app(ExamService::class)->listedExams();

        if ($exams->isEmpty()) {
            return $this->answered($ask, 'No exams are set up for this session yet.');
        }

        $lines = $exams->map(fn (Exam $e) => '• '.$e->name.' — '.$e->kindLabel().', '.$e->dateLabel().', '.$e->classes->count().' '.($e->classes->count() === 1 ? 'class' : 'classes'));

        return $this->answered(
            $ask,
            'This session has '.$exams->count().' '.($exams->count() === 1 ? 'exam' : 'exams').":\n".$lines->implode("\n"),
            [$this->link($ask->user, 'Open Exams', 'exams.index', [], 'exams.setup')
                ?? $this->link($ask->user, 'Open Marks register', 'exams.register', [], 'exam.marks.register')],
        );
    }

    private function studentMarks(Ask $ask): ChatReply
    {
        $exams = app(ExamService::class)->listedExams();
        [$named, $examWords] = $this->namedExam($ask, $exams);

        $student = $this->student($this->withoutTopicWords($ask, $examWords), $named ? ['exam' => $named->name] : []);

        if ($student instanceof ChatReply) {
            return $student;
        }

        $enrollment = $this->enrollment($student);

        if ($enrollment === null) {
            return $this->answered($ask, $student->fullName().' is not in a class this session.');
        }

        $class = $enrollment->schoolClass;
        $section = $enrollment->section;
        $exam = $named ?? $this->latestExam($exams, $class);

        if ($exam === null) {
            return $this->answered($ask, 'No marks are entered for '.$this->where($class, null).' yet.');
        }

        if (! $exam->classes->contains('id', $class->id)) {
            return $this->answered($ask, $this->where($class, null).' does not sit '.$exam->name.'.');
        }

        $sheet = app(ExamSheetService::class)->sheet($exam, $class, $section);
        $row = collect($sheet['students'])->first(fn (array $s) => (int) $s['student']->id === (int) $student->id);

        if ($row === null) {
            return $this->answered($ask, 'No marks are entered for '.$student->fullName().' in '.$exam->name.' yet.');
        }

        // The subjects this person may read: all of them with the section's
        // results, else the lists they may enter.
        $teaches = app(MarkEntryService::class)->teaching($ask->user, $exam);
        $readsSection = $this->access->allowsAny($ask->user, self::SECTION_READ)
            && $this->scope->allowsSection($ask->user, $class->id, $section?->id, $exam->academic_session_id);
        $entry = app(MarkEntryService::class);
        $mine = fn (int $subjectId) => $teaches === null || $readsSection || $entry->covers($teaches, $class->id, $section?->id, $subjectId);

        $subjects = collect($sheet['subjects'])->filter(fn (array $s) => isset($row['exams'][$exam->id]['subjects'][$s['id']]));
        $shown = $subjects->filter(fn (array $s) => $mine($s['id']));

        if ($shown->isEmpty()) {
            return $this->denied($ask, 'You do not teach '.$student->fullName().' any subject in '.$exam->name.'.');
        }

        $lines = $shown->map(fn (array $s) => '• '.$s['name'].': '.$this->subjectMarks($row['exams'][$exam->id]['subjects'][$s['id']]));
        $text = $student->fullName().' ('.$this->where($class, $section).') in '.$exam->name.":\n".$lines->implode("\n");

        if ($shown->count() === $subjects->count()) {
            $text .= "\n".$this->overall($row, $exam);
        }

        return $this->answered($ask, $text, [
            $this->link($ask->user, 'Open Marks register', 'exams.register', [], 'exam.marks.register')
                ?? $this->link($ask->user, 'Open Results', 'exams.results', [], 'exams.results'),
        ]);
    }

    private function toppers(Ask $ask): ChatReply
    {
        $picked = $this->sectionAsked($ask);

        if ($picked instanceof ChatReply) {
            return $picked;
        }

        [$class, $section] = $picked;
        $exams = app(ExamService::class)->listedExams();
        $exam = $this->namedExam($ask, $exams)[0] ?? $this->latestExam($exams, $class);

        if ($exam === null) {
            return $this->answered($ask, 'No marks are entered for '.$this->where($class, $section).' yet.');
        }

        $sheet = app(ExamSheetService::class)->sheet($exam, $class, $section);
        $top = max(1, min(20, $ask->int('top') ?? $this->topAsked($ask) ?? self::TOPPERS));
        $ranked = collect($sheet['students'])
            ->filter(fn (array $s) => $s['rank'] !== null && $s['rank'] <= $top)
            ->sortBy('rank')
            ->values();

        if ($ranked->isEmpty()) {
            return $this->answered($ask, 'Nobody in '.$this->where($class, $section).' has a complete result in '.$exam->name.' yet - marks may still be missing.');
        }

        $lines = $ranked->map(fn (array $s) => $s['rank'].'. '.$s['name'].' — '.MarkEntryService::number((float) $s['grand']).' / '.$s['max'].' ('.$this->percent($s['percent']).')');

        return $this->answered(
            $ask,
            'Toppers of '.$this->where($class, $section).' in '.$exam->name.":\n".$lines->implode("\n"),
            [$this->link($ask->user, 'Open Results', 'exams.results', [], 'exams.results')
                ?? $this->link($ask->user, 'Open Exam reports', 'exams.reports', [], 'exams.reports')],
        );
    }

    private function failing(Ask $ask): ChatReply
    {
        $picked = $this->sectionAsked($ask);

        if ($picked instanceof ChatReply) {
            return $picked;
        }

        [$class, $section] = $picked;
        $exams = app(ExamService::class)->listedExams();
        $exam = $this->namedExam($ask, $exams)[0] ?? $this->latestExam($exams, $class);

        if ($exam === null) {
            return $this->answered($ask, 'No marks are entered for '.$this->where($class, $section).' yet.');
        }

        $students = collect(app(ExamSheetService::class)->sheet($exam, $class, $section)['students']);
        $below = $ask->int('below') ?? $ask->slots->below;
        $where = $this->where($class, $section);
        $links = [$this->link($ask->user, 'Open Results', 'exams.results', [], 'exams.results')
            ?? $this->link($ask->user, 'Open Exam reports', 'exams.reports', [], 'exams.reports')];

        if ($below !== null) {
            $low = $students->filter(fn (array $s) => $s['failed'] || ($s['percent'] !== null && $s['percent'] < $below))
                ->sortBy(fn (array $s) => $s['percent'] ?? -1)
                ->values();

            if ($low->isEmpty()) {
                return $this->answered($ask, 'Nobody in '.$where.' is below '.$below.'% in '.$exam->name.'.', $links);
            }

            return $this->answered(
                $ask,
                $low->count().' of '.$students->count().' students in '.$where.' are below '.$below.'% in '.$exam->name.': '
                    .$this->names($low->map(fn (array $s) => $s['name'].' ('.($s['percent'] !== null ? $this->percent($s['percent']) : 'not passed').')')).'.',
                $links,
            );
        }

        $failed = $students->filter(fn (array $s) => $s['failed'])->values();
        $missing = $students->filter(fn (array $s) => ! $s['failed'] && $s['incomplete'])->count();
        $note = $missing > 0 ? ' '.$missing.' '.($missing === 1 ? 'student has' : 'students have').' marks still missing.' : '';

        if ($failed->isEmpty()) {
            return $this->answered($ask, 'Nobody in '.$where.' has failed '.$exam->name.'.'.$note, $links);
        }

        return $this->answered(
            $ask,
            $failed->count().' of '.$students->count().' students in '.$where.' did not pass '.$exam->name.': '
                .$this->names($failed->map(fn (array $s) => $s['name'].' ('.implode(', ', $s['failed_subjects']).')')).'.'.$note,
            $links,
        );
    }

    private function pending(Ask $ask): ChatReply
    {
        $entry = app(MarkEntryService::class);
        $exams = $entry->exams();

        if ($exams->isEmpty()) {
            return $this->answered($ask, 'No exam has its subjects set yet, so there are no marks to enter.');
        }

        $exam = $this->namedExam($ask, $exams)[0]
            ?? $exams->reject(fn (Exam $e) => $e->marksClosed())->sortByDesc(fn (Exam $e) => [$this->hasMarks($e) ? 1 : 0, $e->id])->first()
            ?? $exams->first();

        if ($exam->marksClosed()) {
            return $this->answered($ask, 'Marks entry for '.$exam->name.' is closed - every list was submitted.');
        }

        $classId = $ask->classId();
        $sectionId = $ask->sectionId();
        $sheets = $entry->sheets($exam, $ask->user)
            ->when($classId, fn (Collection $c) => $c->filter(fn (array $s) => $s['class']->id === $classId))
            ->when($sectionId, fn (Collection $c) => $c->filter(fn (array $s) => $s['section']?->id === $sectionId))
            ->values();
        $own = $entry->teaching($ask->user, $exam) !== null;
        $whose = $own ? 'your' : 'the';

        if ($sheets->isEmpty()) {
            return $this->answered($ask, $own ? 'You have no subject lists to enter in '.$exam->name.'.' : 'There are no subject lists in '.$exam->name.' for that class.');
        }

        $open = $sheets->reject(fn (array $s) => $s['status'] === 'SUBMITTED')->values();
        $links = [$this->link($ask->user, 'Open Marks register', 'exams.register', [], 'exam.marks.register')
            ?? $this->link($ask->user, 'Open Marks entry', 'exams.entry', [], 'exam.marks.enter')];

        if ($open->isEmpty()) {
            return $this->answered($ask, 'All '.$sheets->count().' of '.$whose.' subject lists in '.$exam->name.' are submitted.', $links);
        }

        $label = fn (array $s) => $this->where($s['class'], $s['section']).' '.$s['subject']->name.' ('.match ($s['status']) {
            'COMPLETE' => 'filled, not submitted',
            'STARTED' => $s['done'].' of '.$s['students'].' done',
            default => 'not started',
        }.')';

        return $this->answered(
            $ask,
            $open->count().' of '.$sheets->count().' of '.$whose.' subject lists in '.$exam->name.' are not submitted yet: '.$this->names($open->map($label)).'.',
            $links,
        );
    }

    private function childResult(Ask $ask): ChatReply
    {
        if (! app(ParentScope::class)->isParent($ask->user)) {
            return $this->denied($ask);
        }

        $children = $this->children($ask);

        if ($children->isEmpty()) {
            return $this->answered($ask, 'I could not find any child linked to your login. Please ask the school office.');
        }

        $asked = mb_strtolower((string) ($ask->string('result') ?? ''));
        $blocks = [];

        foreach ($children as $child) {
            // Published only - an unpublished result is the office's unfinished
            // work. And only the top bar session's: a parent looking at last
            // year asks about last year (ResultSetup has no session scope).
            $results = Result::query()
                ->where('student_id', $child->id)
                ->whereHas('setup', fn ($q) => $q->whereNotNull('published_at')
                    ->where('result_setups.academic_session_id', app(SchoolContext::class)->sessionId()))
                ->with('setup')
                ->get()
                ->sortByDesc(fn (Result $r) => $r->setup->published_at?->getTimestamp())
                ->values();

            $result = $asked !== ''
                ? ($results->first(fn (Result $r) => str_contains(mb_strtolower($r->setup->name.' '.$r->setup->title()), $asked)) ?? $results->first())
                : ($results->first(fn (Result $r) => $this->nameInText($ask, $r->setup->name)) ?? $results->first());

            if ($result === null) {
                $blocks[] = $child->fullName().': no result has been published yet.';

                continue;
            }

            $subjects = collect($result->subjects)->map(function (array $s) {
                $value = match (true) {
                    (bool) ($s['absent'] ?? false) => 'absent',
                    (bool) ($s['graded'] ?? false) => (string) ($s['grade'] ?? '—'),
                    $s['obtained'] === null => 'not given',
                    default => MarkEntryService::number((float) $s['obtained']).' / '.MarkEntryService::number((float) $s['max']).(($s['grade'] ?? null) ? ' ('.$s['grade'].')' : ''),
                };

                return '• '.$s['name'].': '.$value;
            });

            // Never the rank: a family is not told the child's place (ResultController::present).
            $overall = MarkEntryService::number((float) $result->obtained).' / '.MarkEntryService::number((float) $result->max)
                .($result->percent !== null ? ', '.$this->percent((float) $result->percent) : '')
                .($result->grade ? ', grade '.$result->grade : '')
                .' — '.$result->statusLabel();

            $blocks[] = $child->fullName().' — '.$result->setup->title().":\n".$subjects->implode("\n")."\nTotal: ".$overall.'.';
        }

        return $this->answered($ask, implode("\n\n", $blocks));
    }

    // ================================================================ helpers

    /**
     * The exam the question names - by code, or by every word of its name -
     * and the words that named it. The longest name wins, so "Periodic Test
     * 2" is never read as "Periodic Test".
     *
     * @param  Collection<int, Exam>  $exams
     * @return array{0: ?Exam, 1: list<string>}
     */
    private function namedExam(Ask $ask, Collection $exams): array
    {
        $typed = $ask->string('exam');
        $words = $typed !== null ? $this->normalizer->words($typed) : $ask->words;
        $text = ' '.trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($typed ?? $ask->text))).' ';
        $best = null;
        $score = 0;
        $used = [];

        foreach ($exams as $exam) {
            $name = $this->normalizer->words($exam->name);
            $hit = 0;

            if ($typed !== null && mb_strtolower($typed) === mb_strtolower($exam->name)) {
                $hit = 1000;
            } elseif ($exam->code && str_contains($text, ' '.mb_strtolower($exam->code).' ')) {
                $hit = 100;
                $name = [mb_strtolower($exam->code)];
            } elseif ($name !== [] && array_diff($name, $words) === []) {
                $hit = count($name);
            }

            if ($hit > $score) {
                [$best, $score, $used] = [$exam, $hit, $name];
            }
        }

        return [$best, $used];
    }

    /** Whether the typed question holds every word of this name. */
    private function nameInText(Ask $ask, string $name): bool
    {
        $words = $this->normalizer->words($name);

        return $words !== [] && $ask->words !== [] && array_diff($words, $ask->words) === [];
    }

    /**
     * The latest exam of this class that has marks in it - exams carry no
     * dates since 2026-09-23, so the newest is the one with marks last added.
     *
     * @param  Collection<int, Exam>  $exams
     */
    private function latestExam(Collection $exams, SchoolClass $class): ?Exam
    {
        $ids = $exams->filter(fn (Exam $e) => $e->classes->contains('id', $class->id))->pluck('id');

        if ($ids->isEmpty()) {
            return null;
        }

        $id = ExamMark::query()
            ->whereIn('exam_id', $ids)
            ->where('school_class_id', $class->id)
            ->orderByDesc('exam_id')
            ->value('exam_id');

        return $id ? $exams->firstWhere('id', (int) $id) : null;
    }

    private function hasMarks(Exam $exam): bool
    {
        return ExamMark::query()->where('exam_id', $exam->id)->exists();
    }

    /**
     * The question without the words that named the exam or the topic, so
     * "Rahul marks in Half Yearly" looks for Rahul only.
     *
     * @param  list<string>  $examWords
     */
    private function withoutTopicWords(Ask $ask, array $examWords): Ask
    {
        if ($ask->string('name') !== null || $ask->int('student_id') !== null || $ask->int('student') !== null) {
            return $ask;
        }

        $drop = array_flip([...$examWords, ...$this->normalizer->words(implode(' ', [...self::MARK, ...self::EXAM, 'did', 'get', 'got']))]);
        $kept = array_values(array_filter(
            $ask->nameWords(),
            fn (string $w) => ! isset($drop[mb_strtolower($w)]) && array_filter($this->normalizer->words($w), fn ($n) => isset($drop[$n])) === [],
        ));

        if ($kept === []) {
            return $ask;
        }

        return new Ask($ask->user, $ask->isParent, $ask->question, $ask->slots, ['name' => implode(' ', $kept)] + $ask->input, $ask->words, $ask->text);
    }

    /**
     * The class and section a section-wide question is about, inside the
     * person's scope: as named, or the one section they are class teacher
     * of. A section they do not have is refused, never read.
     *
     * @return array{0: SchoolClass, 1: ?Section}|ChatReply
     */
    private function sectionAsked(Ask $ask): array|ChatReply
    {
        $user = $ask->user;
        $session = $this->context->sessionId();
        $mine = $this->scope->sections($user, $session);
        $classId = $ask->classId();
        $sectionId = $ask->sectionId();

        if ($classId === null) {
            if ($mine !== null && $mine->count() === 1) {
                $classId = $mine->first()['class'];
                $sectionId = $mine->first()['section'];
            } else {
                return $this->clarify($ask, 'Which class? Please ask again with the class and section, like “Class VI A”.');
            }
        }

        $class = SchoolClass::query()->find($classId);

        if ($class === null) {
            return $this->clarify($ask, 'I could not find that class.');
        }

        if ($sectionId === null && ! $this->scope->allowsSection($user, $class->id, null, $session)) {
            $own = $mine?->where('class', $class->id)->pluck('section')->filter()->values() ?? collect();

            if ($own->count() === 1) {
                $sectionId = (int) $own->first();
            } elseif ($own->isEmpty()) {
                return $this->denied($ask, $class->name.' is not one of your classes. You can only see the sections you are class teacher of.');
            } else {
                return $this->clarify($ask, 'Which section of '.$class->name.'? Please ask again with the section.');
            }
        }

        if (! $this->scope->allowsSection($user, $class->id, $sectionId, $session)) {
            return $this->denied($ask, 'That section is not one of yours. You can only see the sections you are class teacher of.');
        }

        return [$class, $sectionId ? Section::query()->find($sectionId) : null];
    }

    /** "top 5" typed in the question. */
    private function topAsked(Ask $ask): ?int
    {
        return preg_match('/\btop\s+(\d{1,2})\b/i', $ask->text, $m) === 1 ? (int) $m[1] : null;
    }

    private function enrollment(Student $student): ?Enrollment
    {
        $enrollment = $student->currentEnrollment()->with(['schoolClass', 'section'])->first();

        return $enrollment?->schoolClass ? $enrollment : null;
    }

    /** One subject's marks as the sheet worked them out: "72 / 80 (B1)", "absent", "not entered". */
    private function subjectMarks(array $r): string
    {
        if ($r['graded']) {
            return match (true) {
                $r['letter'] === 'AB' => 'absent',
                $r['letter'] === null || $r['letter'] === '' => 'not entered',
                default => 'grade '.$r['letter'],
            };
        }

        return match ($r['blank']) {
            'absent' => 'absent',
            'incomplete' => 'not entered',
            default => MarkEntryService::number((float) $r['total']).' / '.$r['max'].($r['grade'] ? ' ('.$r['grade'].')' : ''),
        };
    }

    /** The line under the subjects: total, percentage and rank - or why there is none. */
    private function overall(array $row, Exam $exam): string
    {
        $total = 'Total: '.MarkEntryService::number((float) $row['exams'][$exam->id]['total']).' / '.$row['exams'][$exam->id]['max'];

        return match (true) {
            $row['failed'] => $total.'. Not passed in: '.implode(', ', $row['failed_subjects']).'.',
            $row['incomplete'] || $row['percent'] === null => $total.'. Some marks are not entered yet.',
            default => $total.', '.$this->percent($row['percent']).($row['rank'] ? ', rank '.$row['rank'].' in the section' : '').'.',
        };
    }

    private function percent(float $value): string
    {
        return MarkEntryService::number(round($value, 2)).'%';
    }

    /** "Class VI A", or "Class VI" for a whole class. */
    private function where(SchoolClass $class, ?Section $section): string
    {
        return $class->name.($section ? ' '.$section->name : '');
    }
}
