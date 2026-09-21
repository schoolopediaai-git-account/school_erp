<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Services\MarkEntryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
    /** The lists this person fills in for an exam, and how far each has got. */
    public function sheets(Request $request, MarkEntryService $entry): JsonResponse
    {
        $exam = $this->exam($request);

        return response()->json([
            'data' => $entry->sheets($exam, $request->user())->map(fn (array $sheet) => [
                'class' => $sheet['class']->code,
                'section' => $sheet['section']?->name,
                'subject' => ['id' => $sheet['subject']->id, 'code' => $sheet['subject']->code, 'name' => $sheet['subject']->name],
                'students' => $sheet['students'],
                'done' => $sheet['done'],
                // NOT_STARTED, STARTED, COMPLETE or SUBMITTED.
                'status' => $sheet['status'],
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
            'total' => $row['total'],
            'complete' => $row['complete'],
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
            'data' => ['status' => $record->status, 'submitted_at' => $record->submitted_at?->toIso8601String()],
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
        ];

        return [
            'out_of' => $sheet['total'],
            'pass' => $sheet['pass'],
            'status' => $sheet['record']?->status ?? 'DRAFT',
            'parts' => $sheet['entry']->map(fn ($p) => $part($p, true))
                ->concat($sheet['carried']->map(fn ($p) => $part($p, false)))
                ->values(),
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
                'total' => $row['total'],
                'complete' => $row['complete'],
                'absent' => $row['absent'],
                'below_pass' => $row['below'],
            ])->values(),
        ];
    }

    private function exam(Request $request): Exam
    {
        if (! $request->filled('exam')) {
            throw DomainRefusal::forField('exam', __('Say which exam — exam=3.'));
        }

        return Exam::query()->findOrFail((int) $request->input('exam'));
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
