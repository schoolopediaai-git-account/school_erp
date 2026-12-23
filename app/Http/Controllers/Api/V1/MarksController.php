<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Http\Resources\ExamResource;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamMarkSheet;
use App\Models\GradeBand;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Services\MarkEntryService;
use App\Services\MarkRegisterService;
use App\Services\StudentSubjectService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Marks entry from the app (M11-06): the same lists, the same boxes and the
 * same rules as Examination → Marks entry, because both call MarkEntryService.
 *
 * A list is named the way a teacher names it - `exam=3&class=VIII&section=A&
 * subject=ENG`. Reopening a submitted list stays on the screen: it is a head's
 * decision at a desk.
 */
class MarksController extends Controller
{
    /**
     * The Class dropdown of the app's Marks screen, picked first (owner,
     * 2026-12-09): every class this person has a subject in, in any exam of
     * the list, in school order, with its sections - `name: null` is "Whole
     * class", a class not split into sections. Only the class's running
     * sections, as on Examination → Marks register.
     */
    public function classes(Request $request, MarkRegisterService $register, ClassSectionOptions $options): JsonResponse
    {
        return response()->json([
            'data' => $register->classesForUser($request->user())->map(function (array $row) use ($options) {
                $running = array_keys($options->sections($row['class']->id));

                return [
                    'code' => $row['class']->code,
                    'name' => $row['class']->name,
                    'sections' => $row['sections']
                        ->filter(fn (?Section $section) => $section === null || in_array($section->id, $running, true))
                        ->map(fn (?Section $section) => ['name' => $section?->name])
                        ->values(),
                ];
            })->values(),
        ]);
    }

    /**
     * The Stream dropdown, after Class and Section: `class=XI[&section=A |
     * &whole_class=1]`. The streams the class's (or section's) students are
     * on; empty for a class without streams - the app then hides it.
     */
    public function streams(Request $request, ClassSectionOptions $options): JsonResponse
    {
        $class = $this->schoolClass($request);

        if (! $class) {
            throw DomainRefusal::forField('class', __('Say which class — class=VIII.'));
        }

        $sectionId = $this->sectionId($request);

        return response()->json([
            'data' => collect($options->streams($class->id, $sectionId ?: null))
                ->map(fn (string $name, int $id) => ['id' => $id, 'name' => $name])
                ->values(),
        ]);
    }

    /**
     * The exams this person has marks to enter in: only those with at least
     * one list of theirs - a class, section and subject they teach, or a
     * section they are class teacher of (the same rule as sheets()). Whoever
     * may enter every class gets every exam with subjects. In Marks entry's
     * order.
     *
     * Class first (owner, 2026-12-09): with `class=VIII` - and optionally
     * `section=A` or `whole_class=1`, and `stream=<id>` - only the exams of
     * that class (section, stream) this person has a subject in.
     */
    public function exams(Request $request, MarkEntryService $entry, MarkRegisterService $register): AnonymousResourceCollection
    {
        $user = $request->user();
        $class = $this->schoolClass($request);

        if ($class) {
            return ExamResource::collection(
                $register->examsFor($user, $class, $this->sectionId($request), $this->streamId($request)),
            );
        }

        return ExamResource::collection(
            $entry->exams()->filter(fn (Exam $exam) => $entry->hasSheets($exam, $user))->values(),
        );
    }

    /**
     * The "Marks of" dropdown, as on Examination → Marks register: the parts
     * of an exam a class is marked in, `exam=3&class=VIII`. `grades` marks
     * the part a graded subject's grade goes with; id 0 is a "Grades" part of
     * its own when no part is typed. A list is under a part when its `parts`
     * holds the id - or, for a graded list, when the part has `grades`.
     */
    public function parts(Request $request, MarkRegisterService $register): JsonResponse
    {
        $exam = $this->exam($request);

        if (! $request->filled('class')) {
            throw DomainRefusal::forField('class', __('Say which class — class=VIII.'));
        }

        $class = SchoolClass::query()->where('code', $request->input('class'))->firstOrFail();

        return response()->json([
            'data' => $register->parts($exam, $class)->map(fn (array $part) => [
                'id' => $part['id'],
                'title' => $part['title'],
                'marks' => $part['marks'],
                'carried' => $part['carried'],
                'grades' => $part['grades'],
                // The register's own words: "Term exam · out of 80 · with grades".
                'label' => $part['id'] === MarkRegisterService::GRADES
                    ? $part['title']
                    : collect([
                        $part['title'],
                        __('out of :n', ['n' => $part['marks']]),
                        $part['grades'] ? __('with grades') : null,
                        $part['carried'] ? __('worked out') : null,
                    ])->filter()->join(' · '),
            ])->values(),
        ]);
    }

    /**
     * The lists this person fills in for an exam, and how far each has got.
     * Optional filters, the Marks screen's criteria (2026-12-09): `class=VIII`,
     * `section=A` or `whole_class=1` (the lists of students with no section),
     * `stream=<id>` (lists of a subject that stream takes).
     */
    public function sheets(Request $request, MarkEntryService $entry, StudentSubjectService $subjects): JsonResponse
    {
        $exam = $this->exam($request);
        $class = $this->schoolClass($request);
        $sectionId = $this->sectionId($request);
        $streamId = $this->streamId($request);
        $ofStream = [];

        $lists = $entry->sheets($exam, $request->user())
            ->when($class, fn ($lists) => $lists->filter(fn (array $sheet) => $sheet['class']->id === $class?->id))
            ->when($sectionId !== null, fn ($lists) => $lists->filter(fn (array $sheet) => ($sheet['section']?->id ?? 0) === $sectionId))
            ->when($streamId !== null, fn ($lists) => $lists->filter(function (array $sheet) use ($subjects, $streamId, &$ofStream) {
                $key = $sheet['class']->id.'-'.($sheet['section']?->id ?? 0);
                $ofStream[$key] ??= $subjects->subjectIdsOfStream($sheet['class'], $sheet['section']?->id, (int) $streamId);

                return in_array((int) $sheet['subject']->id, $ofStream[$key], true);
            }));

        return response()->json([
            'data' => $lists->map(fn (array $sheet) => [
                'class' => $sheet['class']->code,
                // The class's own name ("Class VIII"): the app's card title
                // and Class dropdown, as on Examination → Marks entry.
                'class_name' => $sheet['class']->name,
                'section' => $sheet['section']?->name,
                'subject' => ['id' => $sheet['subject']->id, 'code' => $sheet['subject']->code, 'name' => $sheet['subject']->name],
                // For the "Marks of" filter (GET /marks/parts): the part ids
                // this list has, and whether it is a graded subject (shown
                // under the part that carries the grades).
                'graded' => $sheet['graded'],
                'parts' => $sheet['parts'],
                'students' => $sheet['students'],
                'done' => $sheet['done'],
                // NOT_STARTED, STARTED, COMPLETE or SUBMITTED.
                'status' => $sheet['status'],
                // The words the desk screen shows for it.
                'status_label' => self::statusLabel($sheet['status']),
            ])->values(),
        ]);
    }

    /** One list: its parts, and every student's boxes. */
    public function sheet(Request $request, MarkEntryService $entry): JsonResponse
    {
        [$exam, $class, $section, $subject] = $this->target($request);

        return response()->json(['data' => $this->present($entry->sheet($exam, $class, $section, $subject, $request->user()))]);
    }

    /**
     * Save rows: `rows: {"<student id>": {"<part id>": "32.5" | "A" | ""}}`.
     * An `either` list also takes `{"<student id>": {"grade": "A"}}` - a grade
     * picked clears the student's marks, marks typed clear the grade - and
     * the student's one box, `{"<student id>": {"value": "62%"}}`, read as
     * the screen reads it (MarkEntryService::readTyped): marks (a one-part
     * paper only), a grade of the scale, a percentage (the grade it reaches),
     * AB for absent, "" to clear the marks and the grade. `grade` takes a
     * percentage too.
     * A part whose tests are typed in it takes its test boxes by their keys
     * from `parts[].tests[].key` - `{"<student id>": {"<part id>-<test exam id>": "8.5"}}` -
     * each saved into that test; the part's value comes back in `carried`.
     * Rows with a problem are refused one by one - the rest are still saved,
     * and come back under `data.saved` either way.
     */
    public function save(Request $request, MarkEntryService $entry): JsonResponse
    {
        [$exam, $class, $section, $subject] = $this->target($request);

        $rows = $request->input('rows');

        if (! is_array($rows) || $rows === []) {
            throw DomainRefusal::forField('rows', __('Send the rows to save: {"student id": {"part id": "32.5"}}.'));
        }

        $result = $entry->saveRows($exam, $class, $section, $subject, $rows, $request->user());

        $saved = collect($result['saved'])->map(fn (array $row, $studentId) => [
            'student_id' => (int) $studentId,
            'cells' => (object) $row['cells'],
            'carried' => (object) $row['carried'],
            // The test boxes of a part whose tests are typed in it, as stored.
            'tests' => (object) ($row['tests'] ?? []),
            'total' => $row['total'],
            'complete' => $row['complete'],
            'direct' => (bool) ($row['direct'] ?? false),
            'grade' => $row['grade'] ?? null,
            // An either list: what the student's one box shows now.
            'value' => $row['value'] ?? null,
        ])->values();

        if ($result['errors'] !== []) {
            return response()->json([
                'message' => trans_choice(
                    '{1}1 student’s marks were not saved.|[2,*]:count students’ marks were not saved.',
                    count($result['errors']),
                    ['count' => count($result['errors'])],
                ),
                'code' => 'domain_refusal',
                'errors' => collect($result['errors'])
                    ->flatMap(fn (array $cells, $studentId) => collect($cells)->mapWithKeys(fn (string $message, $part) => ["rows.{$studentId}.{$part}" => [$message]]))
                    ->all(),
                'data' => ['saved' => $saved],
            ], 422);
        }

        return response()->json(['message' => __('Marks saved.'), 'data' => ['saved' => $saved]]);
    }

    /** Hand the list in; it is locked after this. */
    public function submit(Request $request, MarkEntryService $entry): JsonResponse
    {
        [$exam, $class, $section, $subject] = $this->target($request);

        $record = $entry->submit($exam, $class, $section, $subject, $request->user());

        return response()->json([
            'message' => __('Marks submitted.'),
            'data' => [
                'status' => $record->status,
                'status_label' => self::statusLabel($record->status),
                'submitted_at' => $record->submitted_at?->toIso8601String(),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(array $sheet): array
    {
        $part = fn (ExamComponent $p, bool $typed) => [
            'id' => $p->id,
            'title' => $p->title,
            'source' => $p->source,
            'max' => $sheet['max'][$p->id],
            // False: worked out from earlier tests, never sent.
            'typed' => $typed,
            // A part brought in from earlier tests: how many of them count.
            'best_of' => $p->source === ExamComponent::CARRIED ? $p->best_of : null,
            // Its tests typed right here: a box per test, saved into that test
            // under `key`. `typed` false: the test has more than one part for
            // the subject, so its total is only shown. Empty for every other part.
            'tests' => collect($sheet['tests'][$p->id] ?? [])->map(fn (array $box) => [
                'key' => $box['key'],
                'exam_id' => $box['exam']->id,
                'exam_name' => $box['exam']->name,
                'out_of' => $box['out_of'],
                'typed' => $box['entry'] !== null,
            ])->values()->all(),
        ];

        $status = $sheet['record']?->status ?? ExamMarkSheet::DRAFT;

        // A graded subject's list has one box a student, keyed `grade`.
        $parts = $sheet['graded']
            ? collect([['id' => MarkEntryService::GRADE, 'title' => __('Grade'), 'source' => null, 'max' => 0, 'typed' => true, 'best_of' => null, 'tests' => []]])
            : $sheet['entry']->map(fn ($p) => $part($p, true))->concat($sheet['carried']->map(fn ($p) => $part($p, false)));

        return [
            'out_of' => $sheet['total'],
            'pass' => $sheet['pass'],
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'graded' => $sheet['graded'],
            // Marks or a grade per student: the marks parts, plus a `grade` key
            // in every row's cells. Whichever is saved clears the other.
            'either' => (bool) $sheet['either'],
            // An either list takes a typed `value` a student: marks, a grade,
            // a percentage ("62%", when `percent`) or AB (simple-grades-plan.md 5).
            'value_box' => (bool) $sheet['either'],
            // One box a student: the paper has one marks part, so `value`
            // takes marks too. False with several parts: marks go in the part
            // boxes and `value` takes a grade, a percentage or AB.
            'one_box' => (bool) ($sheet['one_box'] ?? false),
            // The scale says where each grade starts: "62%" is taken.
            'percent' => (bool) ($sheet['percent'] ?? false),
            // The words the screen shows above the boxes; null for other lists.
            'hint' => $sheet['either'] ? self::hint($sheet) : null,
            // What a box takes for "absent", in marks and grades alike.
            'absent_code' => MarkEntryService::ABSENT,
            // A graded or either list: the grades of the scale in force, in the
            // scale's order - nothing else is taken. Empty for a marks list, or
            // when no scale applies.
            'grades' => $sheet['graded'] || $sheet['either']
                ? $sheet['bands']->map(fn (GradeBand $band) => [
                    'code' => $band->grade,
                    'label' => $band->label(),
                    'remark' => $band->remark,
                    'is_fail' => (bool) $band->is_fail,
                ])->values()
                : [],
            'parts' => $parts->values(),
            'rows' => $sheet['rows']->map(fn (array $row) => [
                'student' => [
                    'id' => $row['student']->id,
                    'name' => $row['student']->fullName(),
                    'roll_no' => $row['enrollment']->roll_no,
                    'admission_no' => $row['student']->admission_no,
                ],
                // "32.5", "AB" for absent, "" for not entered.
                'cells' => (object) $row['cells'],
                'carried' => (object) $row['carried'],
                // A part's test boxes, keyed as in `parts[].tests[].key`:
                // "8.5", "AB", "" - or, for a test not typed here, its total.
                'tests' => (object) ($row['tests'] ?? []),
                'total' => $row['total'],
                'complete' => $row['complete'],
                'absent' => $row['absent'],
                'below_pass' => $row['below'],
                // True: a grade was picked for this student instead of marks.
                'direct' => (bool) ($row['direct'] ?? false),
                // The grade shown: picked directly, or the one the marks reach.
                'grade' => $row['grade'] ?? null,
                // An either list: what the one box shows - the grade given,
                // else (one part) the marks. Null for any other list.
                'value' => $row['value'] ?? null,
            ])->values(),
        ];
    }

    /** What a Grade subject's box takes, in the words of the screen. */
    private static function hint(array $sheet): string
    {
        $grade = $sheet['bands']->first()?->grade ?? 'A';

        return match (true) {
            ($sheet['one_box'] ?? false) && ($sheet['percent'] ?? false) => __('Type marks, a grade (:grade), or a percentage (62%). AB for absent.', ['grade' => $grade]),
            $sheet['one_box'] ?? false => __('Type marks or a grade (:grade). AB for absent.', ['grade' => $grade]),
            $sheet['percent'] ?? false => __('Type marks in the part boxes, or a grade (:grade) or a percentage (62%) in the Grade box. AB for absent. One clears the other.', ['grade' => $grade]),
            default => __('Type marks in the part boxes, or a grade (:grade) in the Grade box. AB for absent. One clears the other.', ['grade' => $grade]),
        };
    }

    /** A list's status in the words Examination → Marks entry uses. */
    private static function statusLabel(string $status): string
    {
        return match ($status) {
            'NOT_STARTED' => __('Not started'),
            'STARTED' => __('In progress'),
            'COMPLETE' => __('Ready to submit'),
            ExamMarkSheet::SUBMITTED => __('Submitted'),
            ExamMarkSheet::DRAFT => __('Not submitted'),
            default => ucfirst(strtolower(str_replace('_', ' ', $status))),
        };
    }

    private function exam(Request $request): Exam
    {
        if (! $request->filled('exam')) {
            throw DomainRefusal::forField('exam', __('Say which exam — exam=3.'));
        }

        // Only an exam of the session picked for this login; another
        // session's is a 404.
        return Exam::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->findOrFail((int) $request->input('exam'));
    }

    /** The `class` asked for (by code), or null when none is; an unknown one is a 404. */
    private function schoolClass(Request $request): ?SchoolClass
    {
        return $request->filled('class')
            ? SchoolClass::query()->where('code', $request->input('class'))->firstOrFail()
            : null;
    }

    /** null: any section; 0: `whole_class=1`, the students with no section; else `section`'s id (an unknown name is a 404). */
    private function sectionId(Request $request): ?int
    {
        if ($request->boolean('whole_class')) {
            return 0;
        }

        return $request->filled('section')
            ? (int) Section::query()->where('name', $request->input('section'))->firstOrFail()->id
            : null;
    }

    private function streamId(Request $request): ?int
    {
        if (! $request->filled('stream')) {
            return null;
        }

        if (! ctype_digit((string) $request->input('stream'))) {
            throw DomainRefusal::forField('stream', __('Say which stream by its id — stream=12.'));
        }

        return (int) $request->input('stream');
    }

    /** @return array{0: Exam, 1: SchoolClass, 2: ?Section, 3: Subject} */
    private function target(Request $request): array
    {
        $exam = $this->exam($request);

        foreach (['class' => __('Say which class — class=VIII.'), 'subject' => __('Say which subject — subject=ENG.')] as $field => $message) {
            if (! $request->filled($field)) {
                throw DomainRefusal::forField($field, $message);
            }
        }

        return [
            $exam,
            SchoolClass::query()->where('code', $request->input('class'))->firstOrFail(),
            $request->filled('section') ? Section::query()->where('name', $request->input('section'))->firstOrFail() : null,
            Subject::query()->where('code', $request->input('subject'))->firstOrFail(),
        ];
    }
}
