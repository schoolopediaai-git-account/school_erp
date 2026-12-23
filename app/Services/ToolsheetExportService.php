<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Toolsheets (docs/reference/sophia-exam-reports.md §2, §3.4): the Excel a
 * teacher fills - the class down the side, the exam's parts across - blank,
 * or with the marks already in (the old "CON. TOOLSHEET (FILLED)").
 *
 *   - subject: a worksheet per marked subject, a column per part it is
 *     marked in, then its total;
 *   - grade:   every graded or marks-to-grade subject of the class on one
 *     worksheet, a column each;
 *   - domain:  the same, for the subjects of one subject category (the I-II
 *     domain grades).
 *
 * The old ERP never produced one (every download answered "Student Not
 * Found"), so the layout is ours. Every worksheet has the same shape - title
 * rows, then the heading row at HEADING_ROW, then a row a student - and every
 * heading is written by heading(), so a filled sheet handed back can later be
 * read by the same words.
 *
 * Every figure comes from ExamSheetService::sheet().
 */
class ToolsheetExportService
{
    /** The row (1-based) the column headings are on; the title rows are above it. */
    public const HEADING_ROW = 6;

    public const KINDS = ['subject', 'grade', 'domain'];

    public function __construct(
        private readonly ExamSheetService $sheets,
        private readonly SchoolContext $context,
    ) {}

    /**
     * The workbook, worked out: a list of worksheets, each with its name,
     * title lines, headings, rows and notes.
     *
     * @param  array{subject?: ?int, kind_id?: ?int, filled?: bool}  $options
     * @return array{file: string, worksheets: list<array{name: string, titles: list<string>, headings: list<string>, widths: list<int>, rows: list<list<string|int|float|null>>, notes: list<string>}>}
     */
    public function workbook(string $kind, Exam $exam, SchoolClass $class, ?Section $section, array $options = []): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new DomainRefusal(__('There is no :kind toolsheet.', ['kind' => $kind]));
        }

        $filled = (bool) ($options['filled'] ?? false);
        $sheet = $this->sheets->sheet($exam, $class, $section);
        $where = ($class->code ?: $class->name).($section ? '-'.$section->name : '');

        if ($kind === 'subject') {
            $subjects = collect($sheet['subjects'])->reject(fn (array $s) => $s['graded']);

            if (! empty($options['subject'])) {
                $subjects = $subjects->where('id', (int) $options['subject']);
            }

            $worksheets = $subjects
                ->map(fn (array $s) => $this->subjectSheet($sheet, $exam, $s, $filled))
                ->filter()
                ->values()
                ->all();

            $suffix = ! empty($options['subject']) && $subjects->isNotEmpty() ? ' '.$subjects->first()['name'] : '';
        } else {
            $subjects = collect($sheet['subjects'])->filter(fn (array $s) => $s['graded'] || $s['shows_grade']);
            $label = __('Grades');

            if ($kind === 'domain') {
                // By the kind's id (lookups), so a renamed or recoded kind still matches.
                $kindId = (int) ($options['kind_id'] ?? 0);
                $subjects = $subjects->where('kind_id', $kindId);
                $label = (string) ($subjects->first()['kind_label'] ?? __('Grades'));
            }

            $worksheets = $subjects->isEmpty() ? [] : [$this->gradeSheet($sheet, $exam, $subjects->values()->all(), $label, $filled)];
            $suffix = ' '.$label;
        }

        return [
            'file' => self::fileName('Toolsheet '.$where.' '.$exam->name.$suffix.($filled ? ' filled' : '')),
            'worksheets' => $worksheets,
        ];
    }

    public function download(array $workbook): StreamedResponse
    {
        return response()->streamDownload(fn () => $this->write($workbook, 'php://output'), $workbook['file'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * The workbook, with the school's print header (Settings -> School
     * details) above the title rows of every worksheet when it has one
     * (Sheet::report()). The headings then sit $top rows lower.
     *
     * @param  array{worksheets: list<array<string, mixed>>}  $workbook
     */
    public function write(array $workbook, string $target): void
    {
        Sheet::report($target, fn (string $file, int $top) => $this->writeTo($workbook, $file, $top));
    }

    /** @param array{worksheets: list<array<string, mixed>>} $workbook */
    private function writeTo(array $workbook, string $target, int $top): void
    {
        $bold = (new Style)->setFontBold();
        $writer = new Writer;
        $writer->openToFile($target);
        $names = [];

        foreach ($workbook['worksheets'] as $i => $ws) {
            $sheet = $i === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($this->sheetName($ws['name'], $names));

            // Room for the letterhead picture, then the title rows, padded so
            // the headings always sit on HEADING_ROW (+ $top).
            for ($r = 0; $r < $top; $r++) {
                $writer->addRow(Row::fromValues([]));
            }

            $titles = array_slice(array_pad($ws['titles'], self::HEADING_ROW - 1, ''), 0, self::HEADING_ROW - 1);

            foreach ($titles as $t => $line) {
                $writer->addRow($line === '' ? Row::fromValues([]) : Row::fromValues([$line], $t === 0 ? $bold : null));
            }

            $writer->addRow(new Row(array_map(fn (string $h) => Cell::fromValue($h, $bold), $ws['headings']), Sheet::border()));
            $sheet->setSheetView((new SheetView)->setFreezeRow(self::HEADING_ROW + $top + 1)->setFreezeColumn('D'));

            foreach ($ws['widths'] as $column => $width) {
                $sheet->setColumnWidth($width, $column + 1);
            }

            foreach ($ws['rows'] as $row) {
                $writer->addRow(Row::fromValues($row, Sheet::border()));
            }

            if ($ws['notes'] !== []) {
                $writer->addRow(Row::fromValues([]));

                foreach ($ws['notes'] as $note) {
                    $writer->addRow(Row::fromValues([$note]));
                }
            }
        }

        $writer->close();
    }

    /**
     * Every column heading on every toolsheet, from one place so the wording
     * stays what an import will read: "Roll No", "Term exam (80)",
     * "Periodic test (10) (auto)", "Art (Grade)", "Drawing (out of 50)".
     */
    public static function heading(string $kind, string $title = '', ?int $max = null): string
    {
        return match ($kind) {
            'roll' => __('Roll No'),
            'admission' => __('Admission No'),
            'name' => __('Name'),
            'part' => $title.' ('.$max.')',
            'carried' => $title.' ('.$max.') ('.__('auto').')',
            'total' => __('Total').' ('.$max.')',
            'grade' => $title.' ('.__('Grade').')',
            'out_of' => $title.' ('.__('out of :max', ['max' => $max]).')',
            default => $title,
        };
    }

    // ============================================================ internals

    /**
     * @param  array<string, mixed>  $sheet
     * @param  array<string, mixed>  $subject
     * @return array<string, mixed>|null null when nobody takes the subject
     */
    private function subjectSheet(array $sheet, Exam $exam, array $subject, bool $filled): ?array
    {
        $students = array_values(array_filter($sheet['students'], fn (array $s) => isset($s['exams'][$exam->id]['subjects'][$subject['id']])));

        if ($students === []) {
            return null;
        }

        // What the subject is marked in, out of what - the same for every student.
        $maxes = $students[0]['exams'][$exam->id]['subjects'][$subject['id']]['max_parts'];
        $parts = array_values(array_filter($sheet['parts'][$exam->id], fn (array $p) => isset($maxes[$p['id']])));
        $carried = array_values(array_filter($parts, fn (array $p) => $p['carried']));
        // A part worked out from earlier tests is not the teacher's to fill:
        // left off a blank sheet, shown (and marked "auto") on a filled one.
        $shown = $filled ? $parts : array_values(array_filter($parts, fn (array $p) => ! $p['carried']));
        $max = array_sum($maxes);

        $headings = [self::heading('roll'), self::heading('admission'), self::heading('name')];

        foreach ($shown as $p) {
            $headings[] = self::heading($p['carried'] ? 'carried' : 'part', $p['title'], (int) $maxes[$p['id']]);
        }

        $headings[] = self::heading('total', max: $max);

        $rows = [];

        foreach ($students as $s) {
            $r = $s['exams'][$exam->id]['subjects'][$subject['id']];
            $row = [$s['roll'] === null ? null : (int) $s['roll'], $s['admission_no'], $s['display_name']];

            foreach ($shown as $p) {
                $row[] = $filled ? self::cell($r['parts'][$p['id']] ?? '') : null;
            }

            $row[] = $filled ? ($r['total'] === null ? '--' : self::cell(ExamSheetService::number($r['total']))) : null;
            $rows[] = $row;
        }

        $notes = [];

        if ($carried !== [] && ! $filled) {
            $notes[] = __(':parts is worked out from earlier tests and filled in by the school - it is not on this sheet, but the total includes it.', [
                'parts' => implode(', ', array_map(fn (array $p) => $p['title'].' ('.$maxes[$p['id']].')', $carried)),
            ]);
        }

        if ($filled) {
            $notes[] = __('AB: absent. -- : no total - a part is AB or still empty.');
        }

        return [
            'name' => $subject['name'],
            'titles' => $this->titles($sheet, $exam, __('Subject').': '.$subject['name'], $filled),
            'headings' => $headings,
            'widths' => [9, 14, 30, ...array_fill(0, count($shown) + 1, 16)],
            'rows' => $rows,
            'notes' => $notes,
        ];
    }

    /**
     * @param  array<string, mixed>  $sheet
     * @param  list<array<string, mixed>>  $subjects
     * @return array<string, mixed>
     */
    private function gradeSheet(array $sheet, Exam $exam, array $subjects, string $label, bool $filled): array
    {
        $headings = [self::heading('roll'), self::heading('admission'), self::heading('name')];

        foreach ($subjects as $subject) {
            $max = null;

            if (! $subject['graded']) {
                foreach ($sheet['students'] as $s) {
                    if (isset($s['exams'][$exam->id]['subjects'][$subject['id']])) {
                        $max = (int) $s['exams'][$exam->id]['subjects'][$subject['id']]['max'];

                        break;
                    }
                }
            }

            $headings[] = $subject['graded'] || $max === null
                ? self::heading('grade', $subject['name'])
                : self::heading('out_of', $subject['name'], $max);
        }

        $rows = [];
        $skipped = false;

        foreach ($sheet['students'] as $s) {
            $row = [$s['roll'] === null ? null : (int) $s['roll'], $s['admission_no'], $s['display_name']];

            foreach ($subjects as $subject) {
                $r = $s['exams'][$exam->id]['subjects'][$subject['id']] ?? null;

                if ($r === null && $subject['optional']) {
                    // An optional subject the student did not choose.
                    $row[] = '—';
                    $skipped = true;
                } elseif (! $filled || $r === null) {
                    $row[] = null;
                } elseif ($r['graded']) {
                    $row[] = $r['letter'];
                } else {
                    $row[] = $r['total'] === null ? '--' : self::cell(ExamSheetService::number($r['total']));
                }
            }

            $rows[] = $row;
        }

        $notes = [];

        if ($skipped) {
            $notes[] = __('— : an optional subject the student has not chosen.');
        }

        if ($filled) {
            $notes[] = __('AB: absent. -- : no total - a part is AB or still empty.');
        }

        return [
            'name' => $label,
            'titles' => $this->titles($sheet, $exam, $label, $filled),
            'headings' => $headings,
            'widths' => [9, 14, 30, ...array_fill(0, count($subjects), 18)],
            'rows' => $rows,
            'notes' => $notes,
        ];
    }

    /**
     * School, class-section and session, exam, what the sheet is for, and
     * whether it is blank.
     *
     * @param  array<string, mixed>  $sheet
     * @return list<string>
     */
    private function titles(array $sheet, Exam $exam, string $what, bool $filled): array
    {
        $class = $sheet['class']->name.($sheet['section'] ? ' - '.$sheet['section']->name : ' - '.__('all sections'));

        return [
            (string) $this->context->school()?->name,
            $class.' · '.__('Session :s', ['s' => $sheet['session']->name]),
            __('Exam').': '.$exam->name,
            $what,
            $filled
                ? __('Filled with the marks entered as on :date', ['date' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')])
                : __('Blank sheet - fill in and hand back. Write AB for an absent student.'),
        ];
    }

    /** A mark as typed: a number stays a number, so Excel can add it up; AB stays AB. */
    private static function cell(?string $value): string|int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return $value;
    }

    /**
     * A worksheet's name: Excel allows 31 characters and none of []:*?/\,
     * and two worksheets cannot share one.
     *
     * @param  array<string, true>  $taken
     */
    private function sheetName(string $name, array &$taken): string
    {
        $base = trim((string) preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name)) ?: 'Sheet';
        $base = mb_substr($base, 0, 31);
        $candidate = $base;
        $n = 2;

        while (isset($taken[mb_strtolower($candidate)])) {
            $candidate = mb_substr($base, 0, 31 - strlen(' '.$n)).' '.$n;
            $n++;
        }

        $taken[mb_strtolower($candidate)] = true;

        return $candidate;
    }

    /** "Toolsheet VI-A Term I English.xlsx": no characters a file system refuses. */
    private static function fileName(string $stem): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[\\\\\/:*?"<>|]/', ' ', $stem))).'.xlsx';
    }
}
