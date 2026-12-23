<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Support\Content\Words;
use Illuminate\Support\Collection;

/**
 * Four more of the old ERP's exam sheets (owner, 2026-12-04: "old erp ke
 * hisab se exam ka reports"), each as the old one printed it, for the PDF and
 * the Excel file alike:
 *
 *   - year-marks  (old "TS Subject 1-8 (CBSE NEW)"): a page a marked subject,
 *     every part of every exam picked across, grouped under its exam, blank
 *     boxes to write in;
 *   - year-grades (old "TS Grade 1-8 (CBSE NEW)"): the same for the graded
 *     subjects;
 *   - theory-practical (old "Class 9 Subject Wise"): a page an exam and
 *     subject picked, with Theory (50), Practical (50) and Grand Total (100)
 *     boxes - the old sheet's fixed figures;
 *   - tabulation (old "Students Tabulation Report"): one part of one exam,
 *     each student's mark in every marked subject, and the subjects they are
 *     weak in - a mark at or below a third of the part's maximum (the whole
 *     maximum when it is 5 or less, as the old one counted).
 *   - filled-pt (old "CON. TOOLSHEET 9-10 (FILLED)"): one exam whose part is
 *     brought in from earlier tests (IX-X All: PT from PT-1/2/3), a page a
 *     marked subject, the marks already in: each test's mark and its share
 *     of the part, the best N together, the part, then the exam's other
 *     parts, the subject's total and grade.
 *
 * Every blank sheet ends as the old ones did: Total On Roll / Present /
 * Absent, Total Passed / Failed, and the three signatures.
 *
 * The figures and the students come from ExamSheetService::sheet(); this
 * only lays them out. A worksheet is what ToolsheetExportService writes to
 * Excel, plus `groups` (the exam heading over its parts) and `footer` for
 * the PDF.
 */
class ExamPrintSheetService
{
    public const KINDS = ['year-marks', 'year-grades', 'theory-practical', 'tabulation', 'filled-pt'];

    /** The old Class 9 sheet's fixed maximums. */
    public const THEORY = 50;

    public const PRACTICAL = 50;

    /** The lines under every blank sheet, three to a row, as the old ones printed them. */
    #[Words]
    public const FOOTER = [
        ['Total On Roll', 'Total Present', 'Total Absent'],
        ['Total Passed', 'Total Failed'],
        ["Teacher's Sign", "Re-Checker's Sign", 'Principal Sign'],
    ];

    public function __construct(
        private readonly ExamSheetService $sheets,
        private readonly MarkEntryService $entry,
        private readonly GradeScaleService $grades,
    ) {}

    /**
     * @param  Collection<int, Exam>  $exams  in the order they print
     * @param  array{students?: string, stream?: ?int, subjects?: list<int>, part?: ?int, subject?: ?int}  $options
     * @return array{file: string, title: string, worksheets: list<array<string, mixed>>}
     */
    public function workbook(string $kind, Collection $exams, SchoolClass $class, ?Section $section, array $options = []): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new DomainRefusal(__('There is no :kind sheet.', ['kind' => $kind]));
        }

        if (in_array($kind, ['tabulation', 'filled-pt'], true) && $exams->count() !== 1) {
            throw new DomainRefusal(__('This sheet is for one exam at a time.'));
        }

        $sheet = $this->sheets->sheet($exams, $class, $section, array_filter([
            'students' => $options['students'] ?? 'active',
            'stream' => $options['stream'] ?? null,
        ]));

        $where = ($class->code ?: $class->name).($section ? '-'.$section->name : '');

        return match ($kind) {
            'year-marks' => $this->year($sheet, graded: false, where: $where),
            'year-grades' => $this->year($sheet, graded: true, where: $where),
            'theory-practical' => $this->theoryPractical($sheet, $options['subjects'] ?? [], $where),
            'filled-pt' => $this->filledPt($sheet, $options['subjects'] ?? [], $where),
            default => $this->tabulation($sheet, (int) ($options['part'] ?? 0), $options['subject'] ?? null, $where),
        };
    }

    // ================================================= TS Subject / Grade 1-8

    /** @param  array<string, mixed>  $sheet */
    private function year(array $sheet, bool $graded, string $where): array
    {
        // Every part of every exam, under its exam - the old sheet's two heading rows.
        $columns = [];
        $groups = [];

        foreach ($sheet['exams'] as $exam) {
            $parts = $sheet['parts'][$exam->id] ?? [];

            if ($parts === []) {
                continue;
            }

            $groups[] = ['label' => $exam->name, 'span' => count($parts)];

            foreach ($parts as $part) {
                $columns[] = ['exam' => $exam->name, 'title' => $part['title'], 'max' => (int) $part['max']];
            }
        }

        if ($columns === []) {
            throw new DomainRefusal(__('These exams have no marks distribution for the class, so there are no columns to print.'));
        }

        $worksheets = [];
        $taken = [];

        foreach ($sheet['subjects'] as $subject) {
            if ($subject['graded'] !== $graded) {
                continue;
            }

            $students = $this->takers($sheet, $subject);

            if ($students === []) {
                continue;
            }

            $worksheets[] = [
                'name' => $subject['name'],
                'titles' => $this->titles($sheet, [__('Class : :class', ['class' => $sheet['class']->name]).'    '.__('Section : :section', ['section' => $this->sectionName($sheet)])], $subject['name']),
                'headings' => [__('Roll No'), __('Reg No'), __('Name'), ...array_map(fn ($c) => $c['exam'].' - '.$c['title'].' ('.$c['max'].')', $columns)],
                'columns' => array_map(fn ($c) => $c['title'].' ('.$c['max'].')', $columns),
                'groups' => $groups,
                'widths' => [9, 14, 30, ...array_fill(0, count($columns), 12)],
                'rows' => array_map(fn ($st) => [$st['roll'], $st['admission_no'], $st['name'], ...array_fill(0, count($columns), '')], $students),
                'notes' => $this->footerLines(),
                'footer' => self::FOOTER,
            ];
            $taken[] = $subject['name'];
        }

        if ($worksheets === []) {
            throw new DomainRefusal($graded
                ? __('The class has no graded subject in these exams.')
                : __('The class has no marked subject in these exams.'));
        }

        $what = $graded ? __('Tool-Sheet (Grade Wise)') : __('Tool-Sheet (Subject Wise)');

        return [
            'file' => $this->fileName($what.' '.$where),
            'title' => $what,
            'worksheets' => $worksheets,
        ];
    }

    // ================================================ Class 9 Subject Wise

    /**
     * @param  array<string, mixed>  $sheet
     * @param  list<int>  $subjectIds  none: every marked subject
     */
    private function theoryPractical(array $sheet, array $subjectIds, string $where): array
    {
        $subjects = collect($sheet['subjects'])->reject(fn (array $s) => $s['graded'])
            ->when($subjectIds !== [], fn (Collection $all) => $all->filter(fn (array $s) => in_array($s['id'], $subjectIds, true)))
            ->values();

        if ($subjects->isEmpty()) {
            throw new DomainRefusal(__('Pick at least one subject the class is marked in.'));
        }

        $heads = [
            __('Theory').' ('.self::THEORY.')',
            __('Practical').' ('.self::PRACTICAL.')',
            __('Grand Total').' ('.(self::THEORY + self::PRACTICAL).')',
        ];

        $worksheets = [];

        foreach ($sheet['exams'] as $exam) {
            foreach ($subjects as $subject) {
                $students = $this->takers($sheet, $subject, $exam->id);

                if ($students === []) {
                    continue;
                }

                $worksheets[] = [
                    'name' => $exam->name.' '.$subject['name'],
                    'titles' => $this->titles($sheet, [
                        __('Exam Title : :exam', ['exam' => $exam->name]).'    '.__('Class : :class', ['class' => $sheet['class']->name]).'    '.__('Section : :section', ['section' => $this->sectionName($sheet)]),
                    ], $subject['name']),
                    'headings' => [__('Roll No'), __('Reg No'), __('Name'), ...$heads],
                    'columns' => $heads,
                    'groups' => [],
                    'widths' => [9, 14, 30, 16, 16, 16],
                    'rows' => array_map(fn ($st) => [$st['roll'], $st['admission_no'], $st['name'], '', '', ''], $students),
                    'notes' => $this->footerLines(),
                    'footer' => self::FOOTER,
                ];
            }
        }

        if ($worksheets === []) {
            throw new DomainRefusal(__('Nobody takes the subjects picked in these exams.'));
        }

        $what = __('Tool-Sheet (Class Wise Subject)');

        return [
            'file' => $this->fileName($what.' '.$where),
            'title' => $what,
            'worksheets' => $worksheets,
        ];
    }

    // ============================================== Students Tabulation Report

    /** @param  array<string, mixed>  $sheet */
    private function tabulation(array $sheet, int $partId, ?int $subjectId, string $where): array
    {
        $exam = $sheet['exams']->first();
        $part = collect($sheet['parts'][$exam->id] ?? [])->firstWhere('id', $partId);

        if (! $part) {
            throw new DomainRefusal(__('Pick which marks: a part of the exam.'));
        }

        // Marked subjects only - the old sheet left the graded ones (life
        // skills, attitudes) out.
        $subjects = collect($sheet['subjects'])->reject(fn (array $s) => $s['graded'])
            ->when($subjectId, fn (Collection $all) => $all->where('id', $subjectId))
            ->values();

        if ($subjects->isEmpty()) {
            throw new DomainRefusal(__('The class has no marked subject in this exam.'));
        }

        // A subject's own maximum for the part where it has one; else the part's.
        $maxOf = [];

        foreach ($subjects as $subject) {
            foreach ($sheet['students'] as $st) {
                $max = $st['exams'][$exam->id]['subjects'][$subject['id']]['max_parts'][$partId] ?? null;

                if ($max !== null) {
                    $maxOf[$subject['id']] = (int) $max;
                    break;
                }
            }
            $maxOf[$subject['id']] ??= (int) $part['max'];
        }

        // The old rule, word for word: weak at or below a third of the
        // part's maximum, or of the whole maximum when that is 5 or less.
        $threshold = $part['max'] > 5 ? $part['max'] / 3 : (float) $part['max'];

        $rows = [];
        $weakBySubject = [];

        foreach ($sheet['students'] as $st) {
            $takes = fn (array $s) => isset($st['exams'][$exam->id]['subjects'][$s['id']]);

            if ($subjectId && ! $takes($subjects->first())) {
                continue;
            }

            $cells = [];
            $weak = [];

            foreach ($subjects as $subject) {
                $result = $st['exams'][$exam->id]['subjects'][$subject['id']] ?? null;
                $raw = $result['raw'][$partId] ?? null;
                $text = $result['parts'][$partId] ?? '';

                if ($raw === null || $text === '' || $text === 'AB') {
                    $cells[] = $text === 'AB' ? 'AB' : 'NA';

                    continue;
                }

                $mark = (float) $raw;
                $cells[] = ExamSheetService::number($mark);

                if ($mark <= $threshold) {
                    $weak[] = $subject['name'];
                    $weakBySubject[$subject['name']][] = ['name' => $st['name'], 'mark' => $mark];
                }
            }

            $rows[] = [
                $st['roll'],
                $st['admission_no'],
                $sheet['class']->name.' / '.($st['section']?->name ?? ''),
                $st['name'],
                ...$cells,
                $weak === [] ? __('None') : implode(', ', $weak),
            ];
        }

        $heads = $subjects->map(fn (array $s) => $s['name'].' ('.$maxOf[$s['id']].')')->all();

        // The old page's chart: the average weak mark per subject, and who.
        $summary = collect($weakBySubject)->map(fn (array $list, string $name) => [
            'subject' => $name,
            'students' => count($list),
            'average' => round(array_sum(array_column($list, 'mark')) / max(1, count($list)), 2),
            'who' => implode(', ', array_map(fn ($w) => $w['name'].': '.ExamSheetService::number($w['mark']), $list)),
        ])->values()->all();

        $title = __('Students Tabulation Report');
        $notes = [__('Weak: a mark at or below :limit (a third of :max).', ['limit' => ExamSheetService::number(round($threshold, 2)), 'max' => $part['max']])];

        if ($summary !== []) {
            $notes[] = '';
            $notes[] = __('Subject Wise Weak Marks');

            foreach ($summary as $s) {
                $notes[] = $s['subject'].' - '.trans_choice('{1}1 student|[2,*]:count students', $s['students'], ['count' => $s['students']]).', '.__('average :avg', ['avg' => ExamSheetService::number($s['average'])]).' ('.$s['who'].')';
            }
        }

        return [
            'file' => $this->fileName($title.' '.$exam->name.' '.$part['title'].' '.$where),
            'title' => $title,
            'worksheets' => [[
                'name' => $part['title'],
                'titles' => $this->titles($sheet, [
                    __('Exam : :exam', ['exam' => $exam->name]).'    '.__('Exam Title : :part', ['part' => $part['title']]).'    '.__('Class : :class', ['class' => $sheet['class']->name]).'    '.__('Section : :section', ['section' => $this->sectionName($sheet)]),
                ], $subjectId ? $subjects->first()['name'] : null),
                'headings' => [__('Roll No'), __('Admission Id'), __('Class / Section'), __('Name'), ...$heads, __('Weak Subject(s)')],
                'columns' => $heads,
                'groups' => [],
                'widths' => [9, 14, 14, 30, ...array_fill(0, count($heads), 12), 30],
                'rows' => $rows,
                'notes' => $notes,
                'footer' => [],
                'summary' => $summary,
                'threshold' => $threshold,
            ]],
        ];
    }

    // ===================================== CON. TOOLSHEET 9-10 (FILLED)

    /**
     * @param  array<string, mixed>  $sheet
     * @param  list<int>  $subjectIds  none: every marked subject
     */
    private function filledPt(array $sheet, array $subjectIds, string $where): array
    {
        $exam = $sheet['exams']->first();
        $parts = $sheet['parts'][$exam->id] ?? [];

        if (! collect($parts)->contains(fn (array $p) => $p['carried'])) {
            throw new DomainRefusal(__(':exam has no part brought in from earlier tests for :class, so there are no tests to show.', [
                'exam' => $exam->name, 'class' => $sheet['class']->name,
            ]));
        }

        $subjects = collect($sheet['subjects'])->reject(fn (array $s) => $s['graded'])
            ->when($subjectIds !== [], fn (Collection $all) => $all->filter(fn (array $s) => in_array($s['id'], $subjectIds, true)))
            ->values();

        if ($subjects->isEmpty()) {
            throw new DomainRefusal(__('The class has no marked subject in this exam.'));
        }

        $worksheets = [];

        foreach ($subjects as $subject) {
            $students = array_values(array_filter(
                $this->takers($sheet, $subject, $exam->id),
                fn (array $st) => isset($st['exams'][$exam->id]['subjects'][$subject['id']]),
            ));

            if ($students === []) {
                continue;
            }

            $ids = collect($students)->map(fn (array $st) => (int) $st['student']->id);
            $first = $students[0]['exams'][$exam->id]['subjects'][$subject['id']];

            // The layout: each part, a test brought in as its mark and its share.
            $groups = [];
            $columns = [];
            $headings = [__('Roll No'), __('Reg No'), __('Name')];
            $cells = [];

            $add = function (string $label, array $heads, callable $value) use (&$groups, &$columns, &$headings, &$cells) {
                $groups[] = ['label' => $label, 'span' => count($heads)];

                foreach ($heads as $head) {
                    $columns[] = $head;
                    $headings[] = $head === '' ? $label : $label.' ('.$head.')';
                }

                $cells[] = $value;
            };

            foreach ($parts as $part) {
                $brought = $part['carried']
                    ? $this->entry->broughtIn($exam, $sheet['class'], $subject['subject'], $part['id'], $ids)
                    : null;

                if ($brought !== null && $brought['sources'] !== []) {
                    $marks = (int) $brought['marks'];
                    $rows = $brought['rows'];

                    foreach ($brought['sources'] as $source) {
                        $test = $source['exam'];
                        $outOf = (int) $source['out_of'];

                        // A test not written yet reads 0 once the student has
                        // any test in; a share is one decimal (43 of 80 is 2.7
                        // of 5), as the school's sheet always showed it.
                        $add($test->name, [(string) $outOf, (string) $marks], function (array $st) use ($rows, $test, $outOf, $marks) {
                            $row = $rows[(int) $st['student']->id] ?? null;

                            if (! $row || $row['scores'] === []) {
                                return ['', ''];
                            }

                            $score = $row['scores'][$test->id] ?? null;

                            return $score === null ? ['0', '0'] : [
                                ExamSheetService::number(round($score * $outOf, 2)),
                                ExamSheetService::number(self::share($score, $marks)),
                            ];
                        });
                    }

                    $bestOf = (int) ($brought['best_of'] ?? 0);

                    if ($bestOf > 0 && count($brought['sources']) > $bestOf) {
                        $add(__('Best of :n', ['n' => $bestOf]), [(string) ($bestOf * $marks)], function (array $st) use ($rows, $marks) {
                            $row = $rows[(int) $st['student']->id] ?? null;

                            if (! $row || $row['counted'] === []) {
                                return [''];
                            }

                            // The shares as printed, added: 4.5 + 2.7 = 7.2.
                            $sum = array_sum(array_map(fn ($id) => self::share($row['scores'][$id], $marks), $row['counted']));

                            return [ExamSheetService::number(round($sum, 1))];
                        });
                    }
                }

                $max = (int) ($first['max_parts'][$part['id']] ?? $part['max']);
                $partId = $part['id'];

                $add($part['title'], [(string) $max], fn (array $st) => [
                    (string) ($st['exams'][$exam->id]['subjects'][$subject['id']]['parts'][$partId] ?? ''),
                ]);
            }

            // Out of every part's maximum, filled or not, as the old heading.
            $outOf = array_sum(array_map(fn (array $p) => (int) ($first['max_parts'][$p['id']] ?? $p['max']), $parts));

            $add(__('Grand Total'), [(string) $outOf], function (array $st) use ($exam, $subject) {
                $result = $st['exams'][$exam->id]['subjects'][$subject['id']] ?? [];
                $filled = array_filter($result['parts'] ?? [], fn ($text) => (string) $text !== '');

                // The old sheet added up whatever was in, before the exam was complete.
                $total = $result['total'] ?? ($filled === [] ? null : ($result['total_zero'] ?? null));

                return [$total === null ? '' : ExamSheetService::number((float) $total)];
            });

            // Graded on what is in, as the total is: 4 of 100 is E before the
            // annual exam is written.
            $version = $this->grades->marksVersionFor($subject['subject'], $sheet['class'], $exam);
            $version?->loadMissing('bands');

            $add(__('Grade'), [''], function (array $st) use ($exam, $subject, $outOf, $version, $sheet) {
                $result = $st['exams'][$exam->id]['subjects'][$subject['id']] ?? [];

                if (($result['grade'] ?? null) !== null) {
                    return [(string) $result['grade']];
                }

                $filled = array_filter($result['parts'] ?? [], fn ($text) => (string) $text !== '');

                if ($filled === [] || $outOf <= 0 || ($result['blank'] ?? null) === 'absent') {
                    return [''];
                }

                $percent = round((float) ($result['total_zero'] ?? 0) / $outOf * 100, 2);

                return [(string) (ExamSheetService::gradeOn($version, $percent, $sheet['settings']) ?? '')];
            });

            $worksheets[] = [
                'name' => $subject['name'],
                'titles' => $this->titles($sheet, [
                    __('Exam Title : :exam', ['exam' => $exam->name]).'    '.__('Class : :class', ['class' => $sheet['class']->name]).'    '.__('Section : :section', ['section' => $this->sectionName($sheet)]),
                ], $subject['name']),
                'headings' => $headings,
                'columns' => $columns,
                'groups' => $groups,
                'widths' => [9, 14, 30, ...array_fill(0, count($columns), 9)],
                'rows' => array_map(fn (array $st) => [
                    $st['roll'], $st['admission_no'], $st['name'],
                    ...array_merge(...array_map(fn (callable $cell) => $cell($st), $cells)),
                ], $students),
                'notes' => $this->footerLines(),
                'footer' => self::FOOTER,
            ];
        }

        if ($worksheets === []) {
            throw new DomainRefusal(__('Nobody takes the subjects picked in this exam.'));
        }

        $what = __('Tool-Sheet (Filled)');

        return [
            'file' => $this->fileName($what.' '.$exam->name.' '.$where),
            'title' => $what,
            'worksheets' => $worksheets,
        ];
    }

    /** A test's share of its part, one decimal: 43 of 80 in a part of 5 is 2.7. */
    private static function share(float $score, int $marks): float
    {
        return round(round($score * $marks, 6), 1);
    }

    // ============================================================ internals

    /**
     * Who goes on a subject's sheet: everybody, or for a subject chosen by
     * some only those who take it.
     *
     * @param  array<string, mixed>  $sheet
     * @param  array<string, mixed>  $subject
     * @return list<array<string, mixed>>
     */
    private function takers(array $sheet, array $subject, ?int $examId = null): array
    {
        if (! $subject['optional']) {
            return $sheet['students'];
        }

        return array_values(array_filter($sheet['students'], function (array $st) use ($subject, $examId) {
            foreach ($st['exams'] as $id => $exam) {
                if (($examId === null || $examId === (int) $id) && isset($exam['subjects'][$subject['id']])) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * The title rows: the session, the sheet's own line, and the subject.
     *
     * @param  array<string, mixed>  $sheet
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function titles(array $sheet, array $lines, ?string $subject): array
    {
        return array_values(array_filter([
            __('Session : :session', ['session' => $sheet['session']->name]),
            ...$lines,
            $subject !== null ? __('Subject : :subject', ['subject' => $subject]) : null,
        ]));
    }

    /** @param  array<string, mixed>  $sheet */
    private function sectionName(array $sheet): string
    {
        return $sheet['section']?->name ?? __('All');
    }

    /** @return list<string> the footer, as Excel rows */
    private function footerLines(): array
    {
        return array_map(
            fn (array $row) => implode('        ', array_map(fn ($label) => __($label).' : ______________', $row)),
            self::FOOTER,
        );
    }

    private function fileName(string $stem): string
    {
        return trim(preg_replace('/[^A-Za-z0-9 ()\-]+/', ' ', $stem)).'.xlsx';
    }
}
