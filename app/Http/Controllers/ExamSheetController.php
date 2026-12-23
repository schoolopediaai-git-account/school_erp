<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefusal;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\ExamSheetService;
use App\Support\Access\SplitPages;
use App\Support\Context\SchoolContext;
use App\Support\Printing\Letterhead;
use App\Support\Printing\PrintImage;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The old ERP's consolidated class sheets, as PDFs (docs/reference/
 * sophia-exam-reports.md §3.2, §3.3, §3.5, §3.6): CON. All Class, CON. 9-10,
 * Combine 11-12 and All Marksheet.
 *
 * Every figure comes from ExamSheetService::sheet(); this controller only
 * lays the engine's numbers out the way each old sheet printed them (which
 * rows, which cells, which dashes). The route's `can:exams.reports` guards
 * it; these are office sheets, so no per-teacher narrowing - the school
 * scope on the models keeps another school's data out.
 */
class ExamSheetController extends Controller
{
    private const KINDS = ['all-class', 'ia-9-10', 'combine', 'marksheet'];

    /** All marksheet: every part of each subject side by side, with its total. */
    public const ALL_PARTS = -1;

    public function show(Request $request, string $kind, ExamSheetService $engine, SchoolContext $context): Response
    {
        [$exams, $class, $section] = $this->criteria($request, $kind, $context);

        $options = ['students' => $this->students($request)];

        if ($request->integer('stream') > 0) {
            $options['stream'] = $request->integer('stream');
        }

        try {
            $sheet = $engine->sheet($exams, $class, $section, $options);
        } catch (DomainRefusal $e) {
            $this->refuse(422, $e->getMessage());
        }

        if ($sheet['students'] === []) {
            $this->refuse(404, __('There are no students on this sheet - check the class, section and which students to include.'));
        }

        $data = match ($kind) {
            'all-class' => $this->allClass($sheet, $this->perPage($request)),
            'ia-9-10' => $this->iaSheet($sheet),
            'combine' => $this->combine($sheet),
            default => $this->marksheet($sheet, $request),
        };

        $data += [
            'letterhead' => Letterhead::for($context->school()),
            'session' => $this->sessionLabel($sheet),
            'where' => $class->name.($section ? ' '.$section->name : ''),
            'className' => $class->name,
        ];

        $view = 'pdf.exam-sheets.'.$kind;

        // The HTML behind the PDF, so the tests can read its figures.
        if ($request->boolean('html') && app()->environment('testing')) {
            return response()->view($view, $data);
        }

        $name = Str::slug($exams->pluck('name')->implode(' ').' '.$kind.' '.$data['where']).'.pdf';

        return Pdf::loadView($view, $data)
            ->setPaper('a4', 'landscape')
            ->printView($name);
    }

    // ============================================================ criteria

    /**
     * The exams, class and section asked for, each checked: the school's own,
     * of the session in view, and the class sitting every exam.
     *
     * @return array{0: Collection<int, Exam>, 1: SchoolClass, 2: ?Section}
     */
    private function criteria(Request $request, string $kind, SchoolContext $context): array
    {
        abort_unless(in_array($kind, self::KINDS, true), 404);
        abort_unless(Gate::allows(SplitPages::examPage($kind)), 403);

        $ids = collect((array) $request->query('exams', []))
            ->map(fn ($id) => is_numeric($id) ? (int) $id : 0)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            $this->refuse(422, __('Pick an exam for this sheet.'));
        }

        if ($kind !== 'combine' && $ids->count() > 1) {
            $this->refuse(422, __('This sheet is for one exam at a time.'));
        }

        $found = Exam::query()->whereIn('id', $ids)->get()->keyBy('id');

        if ($found->count() !== $ids->count()) {
            $this->refuse(404, __('That exam was not found.'));
        }

        // In the order they were asked for: that is the order they print in.
        $exams = $ids->map(fn (int $id) => $found->get($id))->values();

        $sessionId = $context->sessionId();

        foreach ($exams as $exam) {
            if ($exam->academic_session_id !== $exams->first()->academic_session_id
                || ($sessionId !== null && (int) $exam->academic_session_id !== (int) $sessionId)) {
                $this->refuse(422, __(':exam is not an exam of the session you are viewing.', ['exam' => $exam->name]));
            }
        }

        $class = $request->integer('class') > 0 ? SchoolClass::query()->find($request->integer('class')) : null;

        if (! $class) {
            $this->refuse(404, __('That class was not found.'));
        }

        foreach ($exams as $exam) {
            if (! $exam->classes()->whereKey($class->id)->exists()) {
                $this->refuse(422, __(':class does not sit :exam.', ['class' => $class->name, 'exam' => $exam->name]));
            }
        }

        $section = null;

        if ($request->integer('section') > 0) {
            $section = $class->sections()->whereKey($request->integer('section'))->first();

            if (! $section) {
                $this->refuse(404, __('That section is not a section of :class.', ['class' => $class->name]));
            }
        }

        return [$exams, $class, $section];
    }

    private function students(Request $request): string
    {
        $who = (string) $request->query('students', 'active');

        if (! in_array($who, ExamSheetService::STUDENTS, true)) {
            $this->refuse(422, __('Students is active, left or all.'));
        }

        return $who;
    }

    private function perPage(Request $request): int
    {
        $raw = $request->query('per_page', '2');

        if (! is_numeric($raw) || (int) $raw < 1 || (int) $raw > 10 || (float) $raw !== (float) (int) $raw) {
            $this->refuse(422, __('Students a page is a whole number from 1 to 10.'));
        }

        return (int) $raw;
    }

    /** A plain page with the reason, never a stack trace. */
    private function refuse(int $status, string $message): never
    {
        throw new HttpResponseException(response()->view('pdf.exam-sheets.refused', ['message' => $message], $status));
    }

    // =========================================================== the sheets

    /**
     * CON. All Class (§3.2): a block a student, `per_page` a page, a page per
     * group of each section.
     *
     * @param  array<string, mixed>  $sheet
     * @return array<string, mixed>
     */
    private function allClass(array $sheet, int $perPage): array
    {
        $exam = $sheet['exams']->first();
        $parts = $sheet['parts'][$exam->id];
        $maxParts = $this->maxParts($sheet, $exam->id);
        [$columns, $blocks] = $this->columnsAndBlocks($sheet['subjects']);

        // XI-XII: an exam of just a written paper and one other (Theory and
        // Practical/IA) prints as those two rows and their total.
        $senior = $this->isTheoryPractical($parts);
        $main = collect($parts)->firstWhere('main', true);

        $folded = [];

        foreach ($columns as $s) {
            $folded[$s['id']] = ! $senior && ! $s['graded'] && $this->isFolded($maxParts[$s['id']] ?? [], $parts);
        }

        // A part row nobody but a folded (Theory / Practical) subject is marked in is left out.
        $rows = array_values(array_filter($parts, fn (array $p) => $p['main'] || collect($columns)->contains(
            fn (array $s) => ! $s['graded'] && ! $folded[$s['id']] && isset($maxParts[$s['id']][$p['id']])
        )));

        $students = [];

        foreach ($sheet['students'] as $st) {
            $results = $st['exams'][$exam->id]['subjects'];
            $lines = [];

            if ($senior) {
                $written = collect($parts)->firstWhere('written', true);
                $other = collect($parts)->firstWhere('written', false);
                $lines[] = ['label' => $written['title'], 'cells' => $this->cells($columns, $results, fn ($r, $s) => $r['graded'] ? ($r['letter'] ?? '') : $this->side($r, $parts, true))];
                $lines[] = ['label' => $other['title'], 'cells' => $this->cells($columns, $results, fn ($r, $s) => $r['graded'] ? '' : $this->side($r, $parts, false))];
                $lines[] = ['label' => __('Total'), 'cells' => $this->cells($columns, $results, fn ($r, $s) => $r['graded'] ? '' : $this->total($r))];
            } else {
                foreach ($rows as $p) {
                    $lines[] = [
                        'label' => $p['title'].' ('.$p['max'].')',
                        'cells' => $this->cells($columns, $results, function ($r, $s) use ($p, $folded, $parts) {
                            if ($r['graded']) {
                                return $p['main'] ? ($r['letter'] ?? '') : '';
                            }

                            if ($folded[$s['id']]) {
                                return $p['main'] ? $this->foldedText($r, $parts) : '';
                            }

                            return $r['parts'][$p['id']] ?? '';
                        }),
                    ];
                }

                $lines[] = [
                    // Out of what the printed rows add up to (a folded-in Practical is not one of them).
                    'label' => $exam->name.' '.__('Total').'('.array_sum(array_column($rows, 'max')).')',
                    'cells' => $this->cells($columns, $results, fn ($r, $s) => $r['graded'] ? '' : $this->total($r)),
                ];
                $lines[] = [
                    'label' => $exam->name.' '.__('Grade'),
                    'cells' => $this->cells($columns, $results, fn ($r, $s) => $r['graded'] ? ($r['letter'] ?? '') : $this->grade($r)),
                ];
            }

            $students[] = $this->particulars($st) + [
                'lines' => $lines,
                'blocks' => array_map(fn (array $b) => [
                    'label' => $b['label'],
                    'names' => array_column($b['subjects'], 'name'),
                    'grades' => array_map(fn (array $s) => $results[$s['id']]['letter'] ?? '', $b['subjects']),
                ], $blocks),
            ];
        }

        return [
            'exam' => $exam,
            'columns' => $columns,
            'senior' => $senior,
            'main' => $main,
            'groups' => $this->groups($students, $perPage),
        ];
    }

    /**
     * CON. 9-10 CBSE (20) (§3.3): a line a student; per marked subject the
     * IA beside the main paper, or Theory and Practical for a subject marked
     * that way (IT).
     *
     * @param  array<string, mixed>  $sheet
     * @return array<string, mixed>
     */
    private function iaSheet(array $sheet): array
    {
        $exam = $sheet['exams']->first();
        $parts = $sheet['parts'][$exam->id];
        $byId = collect($parts)->keyBy('id');
        $maxParts = $this->maxParts($sheet, $exam->id);
        $subjects = array_values(array_filter($sheet['subjects'], fn (array $s) => ! $s['graded']));

        $columns = [];

        foreach ($subjects as $s) {
            $own = $maxParts[$s['id']] ?? [];
            $tp = $this->isFolded($own, $parts);
            $written = array_filter($own, fn ($max, $id) => $byId->get($id)['written'] ?? false, ARRAY_FILTER_USE_BOTH);
            $main = collect($parts)->first(fn (array $p) => $p['main'] && isset($own[$p['id']]))
                ?? $byId->get(array_key_first($written) ?? 0);

            $columns[] = $s + [
                'tp' => $tp,
                'heads' => $tp
                    ? [__('T').'('.array_sum($written).')', __('P').'('.(array_sum($own) - array_sum($written)).')']
                    : [__('IA').'('.(array_sum($own) - array_sum($written)).')', ($main['title'] ?? __('Exam')).'('.($main ? ($own[$main['id']] ?? $main['max']) : array_sum($written)).')'],
                'main_id' => $main['id'] ?? null,
            ];
        }

        $students = [];

        foreach ($sheet['students'] as $st) {
            $results = $st['exams'][$exam->id]['subjects'];
            $cells = [];

            foreach ($columns as $c) {
                $r = $results[$c['id']] ?? null;

                if ($r === null) {
                    $cells[] = ['', ''];

                    continue;
                }

                $cells[] = $c['tp']
                    ? [$this->side($r, $parts, true), $this->side($r, $parts, false)]
                    : [$this->ia($r, $parts), $c['main_id'] !== null ? ($r['parts'][$c['main_id']] ?? '') : $this->side($r, $parts, true)];
            }

            $students[] = [
                'roll' => $st['roll'],
                'admission_no' => $st['admission_no'],
                'name' => $st['display_name'],
                'section' => $st['section'],
                'cells' => $cells,
            ];
        }

        return ['exam' => $exam, 'columns' => $columns, 'groups' => $this->groups($students, PHP_INT_MAX)];
    }

    /**
     * Combine 11-12 (§3.6): each exam's Theory and Practical/IA rows, their
     * sums, the grand total, percentage, division and rank; two a page.
     *
     * @param  array<string, mixed>  $sheet
     * @return array<string, mixed>
     */
    private function combine(array $sheet): array
    {
        $columns = $sheet['subjects'];
        $students = [];

        foreach ($sheet['students'] as $st) {
            $examRows = [];
            $sums = [];

            foreach ($sheet['exams'] as $exam) {
                $parts = $sheet['parts'][$exam->id];
                $results = $st['exams'][$exam->id]['subjects'];
                [$writtenLabel, $otherLabel] = $this->isTheoryPractical($parts)
                    ? [collect($parts)->firstWhere('written', true)['title'], collect($parts)->firstWhere('written', false)['title']]
                    : [__('Theory'), __('Practical/IA')];

                foreach ($columns as $s) {
                    $r = $results[$s['id']] ?? null;

                    if ($r !== null && ! $r['graded']) {
                        $sums[$s['id']][0] = ($sums[$s['id']][0] ?? 0) + $this->sideSum($r, $parts, true);
                        $sums[$s['id']][1] = ($sums[$s['id']][1] ?? 0) + $this->sideSum($r, $parts, false);
                    }
                }

                $examRows[] = [
                    'exam' => $exam->name,
                    'lines' => [
                        ['label' => $writtenLabel, 'cells' => $this->cells($columns, $results, fn ($r, $s) => $r['graded'] ? ($r['letter'] ?? '') : $this->side($r, $parts, true))],
                        ['label' => $otherLabel, 'cells' => $this->cells($columns, $results, fn ($r, $s) => $r['graded'] ? '' : $this->side($r, $parts, false))],
                    ],
                ];
            }

            $decided = $st['percent'] !== null;

            $students[] = $this->particulars($st) + [
                'exam_rows' => $examRows,
                'totals' => array_map(fn (array $s) => isset($sums[$s['id']])
                    ? ExamSheetService::number($sums[$s['id']][0]).' '.ExamSheetService::number($sums[$s['id']][1])
                    : '', $columns),
                'grand' => ExamSheetService::number((float) $st['grand']),
                // One decimal from the totals themselves, not from the rounded percentage.
                'percent' => $decided ? number_format(round($st['grand'] / $st['max'] * 100, 1), 1) : '--',
                'division' => $decided ? ($st['division'] ?? '--') : '--',
                'rank' => $st['rank_label'] ?? '--',
            ];
        }

        return [
            'columns' => $columns,
            'exam_names' => $sheet['exams']->pluck('name')->all(),
            'ranked' => (int) ($sheet['settings']['ranked'] ?? 3),
            'groups' => $this->groups($students, 2),
        ];
    }

    /**
     * All Marksheet (§3.5): one part of one exam, every subject across; or,
     * with `blank`, the same grid empty for writing marks by hand.
     *
     * @param  array<string, mixed>  $sheet
     * @return array<string, mixed>
     */
    private function marksheet(array $sheet, Request $request): array
    {
        $exam = $sheet['exams']->first();
        $parts = collect($sheet['parts'][$exam->id]);
        $partId = $request->integer('part');
        $all = $partId === self::ALL_PARTS;
        $part = $partId > 0 ? $parts->firstWhere('id', $partId) : null;

        if ($partId !== 0 && ! $all && ! $part) {
            $this->refuse(422, __('That part is not a part of :exam for this class.', ['exam' => $exam->name]));
        }

        $maxParts = $this->maxParts($sheet, $exam->id);
        $blank = $request->boolean('blank');

        // A part: the subjects marked in it (with the graded ones beside the
        // main paper, as the old sheet had). No part: the graded ones alone.
        $columns = [];

        foreach ($sheet['subjects'] as $s) {
            if ($all) {
                // Every part the subject is marked in under its name, then
                // the total when there is more than one (owner, 2026-12-04).
                if ($s['graded']) {
                    $columns[] = ['head' => __('Grade'), 'group' => $s['name'], 'col' => 'grade'] + $s;

                    continue;
                }
                $own = $parts->filter(fn (array $p) => isset($maxParts[$s['id']][$p['id']]));
                foreach ($own as $p) {
                    $columns[] = ['head' => $p['title'].' ('.$maxParts[$s['id']][$p['id']].')', 'group' => $s['name'], 'col' => 'part', 'part_id' => $p['id']] + $s;
                }
                if ($own->count() > 1) {
                    $columns[] = ['head' => __('Total').' ('.array_sum($maxParts[$s['id']]).')', 'group' => $s['name'], 'col' => 'total'] + $s;
                }
            } elseif ($s['graded'] && ($part === null || $part['main'])) {
                $columns[] = $s + ['head' => $s['name'].' ('.__('Grade').')'];
            } elseif (! $s['graded'] && $part !== null && isset($maxParts[$s['id']][$part['id']])) {
                $columns[] = $s + ['head' => $s['name'].' ('.$maxParts[$s['id']][$part['id']].')'];
            }
        }

        $students = [];

        foreach ($sheet['students'] as $st) {
            $results = $st['exams'][$exam->id]['subjects'];

            $students[] = [
                'admission_no' => $st['admission_no'],
                'class' => $sheet['class']->name.' / '.($st['section']?->name ?? ''),
                'name' => $st['display_name'],
                'section' => $st['section'],
                'attendance' => $blank ? '' : ($st['attendance']['text'] ?? ''),
                'cells' => $this->cells($columns, $results, fn ($r, $s) => match (true) {
                    $blank => '',
                    $r['graded'] => $r['letter'] ?? '',
                    ! $all => $r['parts'][$part['id']] ?? '',
                    $s['col'] === 'part' => $r['parts'][$s['part_id']] ?? '',
                    $r['blank'] === 'absent' => 'AB',
                    default => ExamSheetService::number($r['total']) ?? '',
                }),
                // A subject the student does not take stays shaded, blank or not.
                'takes' => array_map(fn (array $s) => isset($results[$s['id']]), $columns),
            ];
        }

        return [
            'exam' => $exam,
            'part' => $part,
            'all' => $all,
            'blank' => $blank,
            'columns' => $columns,
            // The subject over its parts, as the heading's first row.
            'heads' => $all ? array_values(array_map(fn (array $g) => ['label' => $g[0]['group'], 'span' => count($g)], $this->runs($columns))) : [],
            'groups' => $this->groups($students, PHP_INT_MAX),
        ];
    }

    // ============================================================= helpers

    /**
     * The subjects printed as columns, and the graded kinds printed as their
     * own blocks under the grade row (Life Skills, Attitudes & Values, the
     * I-II domains). The co-scholastic set - the kind of the first subject
     * shown as a grade, in the sheet's order - stays in the columns.
     *
     * @param  list<array<string, mixed>>  $subjects
     * @return array{0: list<array<string, mixed>>, 1: list<array{label: string, subjects: list<array<string, mixed>>}>}
     */
    private function columnsAndBlocks(array $subjects): array
    {
        $first = collect($subjects)->first(fn (array $s) => $s['graded'] || $s['shows_grade']);
        $mainKind = $first['kind'] ?? null;

        $columns = [];
        $blocks = [];

        foreach ($subjects as $s) {
            if (! $s['graded'] || $s['kind'] === $mainKind) {
                $columns[] = $s;

                continue;
            }

            $key = (string) $s['kind'];
            $blocks[$key] ??= ['label' => (string) ($s['kind_label'] ?? $s['kind'] ?? __('Grades')), 'subjects' => []];
            $blocks[$key]['subjects'][] = $s;
        }

        return [$columns, array_values($blocks)];
    }

    /**
     * Each subject's own part maxima, from the first student who has it
     * (they are the paper's, the same for everybody).
     *
     * @param  array<string, mixed>  $sheet
     * @return array<int, array<int, int>>
     */
    /**
     * Columns side by side under the same subject, in runs.
     *
     * @param  list<array<string, mixed>>  $columns
     * @return list<list<array<string, mixed>>>
     */
    private function runs(array $columns): array
    {
        $runs = [];
        foreach ($columns as $column) {
            $last = array_key_last($runs);
            if ($last !== null && $runs[$last][0]['id'] === $column['id']) {
                $runs[$last][] = $column;
            } else {
                $runs[] = [$column];
            }
        }

        return $runs;
    }

    private function maxParts(array $sheet, int $examId): array
    {
        $out = [];

        foreach ($sheet['students'] as $st) {
            foreach ($st['exams'][$examId]['subjects'] as $sid => $r) {
                $out[$sid] ??= $r['max_parts'];
            }
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $parts */
    private function isTheoryPractical(array $parts): bool
    {
        return count($parts) === 2
            && count(array_filter($parts, fn (array $p) => $p['written'])) === 1;
    }

    /**
     * A subject marked as Theory and Practical only (IT in IX-X), in an exam
     * whose other subjects have more parts: printed "Theory(50): 35
     * Practical(50): 49" in the main row, as the old sheet did.
     *
     * @param  array<int, int>  $own
     * @param  list<array<string, mixed>>  $parts
     */
    private function isFolded(array $own, array $parts): bool
    {
        if ($own === [] || $this->isTheoryPractical($parts)) {
            return false;
        }

        $byId = collect($parts)->keyBy('id');
        $others = array_filter(array_keys($own), fn ($id) => ! ($byId->get($id)['written'] ?? false));

        return $others !== [] && count($others) < count($own)
            && collect($others)->every(fn ($id) => ($byId->get($id)['source'] ?? null) === ExamComponent::PRACTICAL);
    }

    /** @param list<array<string, mixed>> $parts */
    private function foldedText(array $r, array $parts): string
    {
        $theoryMax = 0;
        $practicalMax = 0;
        $byId = collect($parts)->keyBy('id');

        foreach ($r['max_parts'] as $id => $max) {
            ($byId->get($id)['written'] ?? false) ? $theoryMax += $max : $practicalMax += $max;
        }

        if ($this->side($r, $parts, true) === '' && $this->side($r, $parts, false) === '') {
            return '';
        }

        return __('Theory').'('.$theoryMax.'): '.$this->side($r, $parts, true).' '.__('Practical').'('.$practicalMax.'): '.$this->side($r, $parts, false);
    }

    /**
     * The written side (theory) or the other side of a subject, as printed:
     * a single part as typed ("AB" included), several added up.
     *
     * @param  list<array<string, mixed>>  $parts
     */
    private function side(array $r, array $parts, bool $written): string
    {
        $byId = collect($parts)->keyBy('id');
        $cells = [];

        foreach ($r['parts'] as $id => $cell) {
            if (($byId->get($id)['written'] ?? false) === $written) {
                $cells[] = (string) $cell;
            }
        }

        if (count($cells) <= 1) {
            return $cells[0] ?? '';
        }

        if (in_array('', $cells, true)) {
            return '';
        }

        if (collect($cells)->contains(fn (string $c) => ! is_numeric($c))) {
            return '--';
        }

        return (string) ExamSheetService::number(array_sum(array_map('floatval', $cells)));
    }

    /**
     * One side's marks with AB and empty as 0 - what Combine 11-12 adds up
     * (§3.6), in the figures printed.
     *
     * @param  list<array<string, mixed>>  $parts
     */
    private function sideSum(array $r, array $parts, bool $written): float
    {
        $byId = collect($parts)->keyBy('id');
        $sum = 0.0;

        foreach ($r['parts'] as $id => $cell) {
            if (($byId->get($id)['written'] ?? false) === $written && is_numeric($cell)) {
                $sum += (float) $cell;
            }
        }

        return $sum;
    }

    /**
     * CON. 9-10's IA: the parts other than the written paper, added from
     * their unrounded values and rounded half up once, at the end (§3.3).
     *
     * @param  list<array<string, mixed>>  $parts
     */
    private function ia(array $r, array $parts): string
    {
        $byId = collect($parts)->keyBy('id');
        $sum = 0.0;
        $any = false;

        foreach ($r['parts'] as $id => $cell) {
            if ($byId->get($id)['written'] ?? false) {
                continue;
            }

            $any = true;

            if ($cell === 'AB') {
                return 'AB';
            }

            if (($r['raw'][$id] ?? null) === null) {
                return '';
            }

            $sum += (float) $r['raw'][$id];
        }

        return $any ? (string) ExamSheetService::number(floor(round($sum, 6) + 0.5)) : '';
    }

    /** "--" for a subject blanked by an AB, blank while a mark is missing. */
    private function total(array $r): string
    {
        return match ($r['blank']) {
            'absent' => '--',
            'incomplete' => '',
            default => (string) ExamSheetService::number($r['total']),
        };
    }

    private function grade(array $r): string
    {
        return match ($r['blank']) {
            'absent' => '--',
            'incomplete' => '',
            default => (string) ($r['grade'] ?? ''),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @param  array<int, array<string, mixed>>  $results
     * @return list<string>
     */
    private function cells(array $columns, array $results, callable $value): array
    {
        return array_map(fn (array $s) => isset($results[$s['id']]) ? (string) $value($results[$s['id']], $s) : '', $columns);
    }

    /**
     * The student block's particulars, as the old sheets print them.
     *
     * @param  array<string, mixed>  $st
     * @return array<string, mixed>
     */
    private function particulars(array $st): array
    {
        $photo = $st['photo'];

        return [
            'roll' => $st['roll'],
            'name' => $st['display_name'],
            'father' => $st['father'],
            'mother' => $st['mother'],
            'admission_no' => $st['admission_no'],
            'attendance' => $st['attendance']['text'] ?? '',
            'dob' => $st['dob']?->format('d/m/Y') ?? '',
            'aadhaar' => $st['aadhaar'],
            'pen' => $st['pen'],
            'height' => $st['note']['height_cm'] !== null ? ExamSheetService::number($st['note']['height_cm']).' (cm.)' : '',
            'weight' => $st['note']['weight_kg'] !== null ? ExamSheetService::number($st['note']['weight_kg']).' (kg.)' : '',
            'blood_group' => $st['blood_group'],
            'promoted_to' => $st['note']['promoted_to'],
            'remark' => $st['note']['remark'],
            'left' => $st['left'],
            'section' => $st['section'],
            'photo' => $photo ? PrintImage::png($photo->disk, $photo->path, 160) : null,
        ];
    }

    /**
     * Students by section (a whole class prints section after section), then
     * in pages of `$perPage`.
     *
     * @param  list<array<string, mixed>>  $students
     * @return list<array{section: ?Section, pages: list<list<array<string, mixed>>>}>
     */
    private function groups(array $students, int $perPage): array
    {
        return collect($students)
            ->groupBy(fn (array $s) => $s['section']?->id ?? 0)
            ->map(fn (Collection $rows) => [
                'section' => $rows->first()['section'],
                'pages' => $rows->chunk($perPage)->map(fn (Collection $page) => $page->values()->all())->values()->all(),
            ])
            ->values()
            ->all();
    }

    /** "2025-2026", as the old sheets head themselves. */
    private function sessionLabel(array $sheet): string
    {
        $session = $sheet['session'];

        return $session->starts_on && $session->ends_on
            ? $session->starts_on->format('Y').'-'.$session->ends_on->format('Y')
            : (string) $session->name;
    }
}
