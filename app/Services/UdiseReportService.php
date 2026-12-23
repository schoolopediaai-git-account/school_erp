<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Printing\Letterhead;
use App\Support\Printing\PrintablePdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The UDISE exam report (docs/reference/sophia-exam-reports.md §1): the old
 * ERP's list - one line a student with the exam total and percentage - and
 * the counts the UDISE+ return actually asks for (§1.3), which the old report
 * never gave: appeared and passed by gender x social category, and passes by
 * percentage band.
 *
 * Every figure comes from ExamSheetService::sheet(), so this list and the
 * class's sheets and cards can never disagree.
 *
 * Definitions (printed as a footnote on both files):
 *   - appeared: at least one mark typed in a marked subject of the chosen
 *     exams (a number, not AB) - a part worked out from earlier tests does
 *     not count, the student has to have sat this exam;
 *   - passed: appeared, and the engine neither failed them (AB or theory
 *     below the cut-off in a subject that decides the result) nor found a
 *     mark still missing. Those still missing a mark are counted apart
 *     ("incomplete"), never as passed or failed.
 */
class UdiseReportService
{
    /**
     * Gender codes (lookups `gender`, NationalCatalogue) to UDISE+'s columns.
     * "O" is the third gender UDISE+ reports as transgender. Any other code
     * a school adds lands under "Not set" rather than being guessed.
     */
    private const GENDERS = ['M' => 'BOYS', 'F' => 'GIRLS', 'O' => 'TRANSGENDER'];

    /**
     * Social category codes (lookups `category`) to UDISE+'s four. EWS is by
     * definition a General-category family (not SC / ST / OBC), so it counts
     * under General. Anything else is "Other / not set".
     */
    private const CATEGORIES = ['GEN' => 'GEN', 'EWS' => 'GEN', 'SC' => 'SC', 'ST' => 'ST', 'OBC' => 'OBC'];

    /** Upper bound of each band, inclusive; the last has none (UDISE+ 2023-24 wording). */
    public const BANDS = ['UPTO_40' => 40, 'B41_60' => 60, 'B61_80' => 80, 'ABOVE_80' => null];

    public function __construct(
        private readonly ExamSheetService $sheets,
        private readonly SchoolContext $context,
    ) {}

    /** @return array<string, string> column key => heading */
    public static function genderColumns(): array
    {
        return ['BOYS' => __('Boys'), 'GIRLS' => __('Girls'), 'TRANSGENDER' => __('Transgender'), 'NOT_SET' => __('Not set')];
    }

    /** @return array<string, string> column key => heading */
    public static function categoryColumns(): array
    {
        return ['GEN' => __('General'), 'SC' => __('SC'), 'ST' => __('ST'), 'OBC' => __('OBC'), 'NOT_SET' => __('Other / not set')];
    }

    /** @return array<string, string> band key => label */
    public static function bandLabels(): array
    {
        return [
            'UPTO_40' => __('Up to 40%'),
            'B41_60' => __('41% – 60%'),
            'B61_80' => __('61% – 80%'),
            'ABOVE_80' => __('Above 80%'),
        ];
    }

    /**
     * @param  Collection<int, Exam>  $exams
     * @return array{
     *     title: string, class: SchoolClass, section: ?Section, session: string, exams: Collection<int, Exam>,
     *     rows: list<array{admission_no: ?string, class_section: string, name: string, gender: ?string, category: ?string, attendance: string, house: ?string, total: float, max: int, percent: ?float, result: string}>,
     *     appeared: array<string, array<string, int>>, passed: array<string, array<string, int>>,
     *     bands: array<string, array<string, int>>,
     *     summary: array{students: int, appeared: int, passed: int, failed: int, incomplete: int, not_appeared: int}
     * }
     */
    public function report(Collection $exams, SchoolClass $class, ?Section $section, string $students = 'active'): array
    {
        $sheet = $this->sheets->sheet($exams, $class, $section, ['students' => $students]);

        // Parts typed in each exam - a part worked out from earlier tests is
        // not the student sitting this exam.
        $typed = [];

        foreach ($sheet['parts'] as $examId => $parts) {
            foreach ($parts as $part) {
                $typed[$examId][$part['id']] = ! $part['carried'];
            }
        }

        $blankMatrix = fn () => array_map(
            fn () => array_fill_keys([...array_keys(self::categoryColumns()), 'TOTAL'], 0),
            array_fill_keys([...array_keys(self::genderColumns()), 'TOTAL'], null),
        );
        $appeared = $blankMatrix();
        $passed = $blankMatrix();
        $bands = array_map(
            fn () => array_fill_keys([...array_keys(self::genderColumns()), 'TOTAL'], 0),
            array_fill_keys([...array_keys(self::BANDS), 'TOTAL'], null),
        );
        $summary = ['students' => 0, 'appeared' => 0, 'passed' => 0, 'failed' => 0, 'incomplete' => 0, 'not_appeared' => 0];
        $rows = [];

        foreach ($sheet['students'] as $s) {
            $sat = false;

            foreach ($s['exams'] as $examId => $exam) {
                foreach ($exam['subjects'] as $r) {
                    if ($r['graded']) {
                        continue;
                    }

                    foreach ($r['parts'] as $partId => $cell) {
                        if (($typed[$examId][$partId] ?? false) && is_numeric($cell)) {
                            $sat = true;

                            break 3;
                        }
                    }
                }
            }

            $result = match (true) {
                ! $sat => 'not_appeared',
                $s['failed'] => 'failed',
                $s['incomplete'] => 'incomplete',
                default => 'passed',
            };

            $gender = self::GENDERS[(string) $s['gender_code']] ?? 'NOT_SET';
            $category = self::CATEGORIES[(string) $s['category_code']] ?? 'NOT_SET';
            // The engine has no percentage for a student who did not pass;
            // the list shows the grand total over the maximum (AB as 0) for them.
            $percent = $s['percent'] ?? ($s['max'] > 0 ? round($s['grand'] / $s['max'] * 100, 2) : null);

            $summary['students']++;
            $summary[$result]++;

            if ($sat) {
                $summary['appeared']++;

                foreach ([$gender, 'TOTAL'] as $g) {
                    foreach ([$category, 'TOTAL'] as $c) {
                        $appeared[$g][$c]++;

                        if ($result === 'passed') {
                            $passed[$g][$c]++;
                        }
                    }
                }

                if ($result === 'passed' && $s['percent'] !== null) {
                    foreach ([self::band((float) $s['percent']), 'TOTAL'] as $b) {
                        $bands[$b][$gender]++;
                        $bands[$b]['TOTAL']++;
                    }
                }
            }

            $rows[] = [
                'admission_no' => $s['admission_no'],
                'class_section' => ($class->code ?: $class->name).' / '.($s['section']?->name ?? '—'),
                'name' => $s['display_name'],
                'gender' => $s['gender'],
                'category' => $s['category'],
                'attendance' => $s['attendance']['text'] ?? '',
                'house' => $s['house'],
                'total' => (float) $s['grand'],
                'max' => (int) $s['max'],
                'percent' => $percent,
                'result' => $result,
            ];
        }

        // Sorted by name, as the old list is.
        usort($rows, fn (array $a, array $b) => [mb_strtolower($a['name']), (string) $a['admission_no']] <=> [mb_strtolower($b['name']), (string) $b['admission_no']]);

        return [
            'title' => __('UDISE+ examination results — :class — :session', [
                'class' => $class->name.($section ? '-'.$section->name : ''),
                'session' => $sheet['session']->name,
            ]),
            'class' => $class,
            'section' => $section,
            'session' => (string) $sheet['session']->name,
            'exams' => $sheet['exams'],
            'rows' => $rows,
            'appeared' => $appeared,
            'passed' => $passed,
            'bands' => $bands,
            'summary' => $summary,
        ];
    }

    /** Which band a pass percentage falls in: 40 is "up to 40", 40.5 is "41 - 60". */
    public static function band(float $percent): string
    {
        foreach (self::BANDS as $key => $upTo) {
            if ($upTo === null || $percent <= $upTo) {
                return $key;
            }
        }

        return 'ABOVE_80';
    }

    /** @return array<string, string> result key => label */
    public static function resultLabels(): array
    {
        return [
            'passed' => __('Passed'),
            'failed' => __('Not passed'),
            'incomplete' => __('Incomplete'),
            'not_appeared' => __('Not appeared'),
        ];
    }

    /** "58.3%", or a dash when there is nothing to divide by. */
    public static function percentText(?float $percent): string
    {
        return $percent === null ? '—' : number_format($percent, 1).'%';
    }

    /**
     * The footnotes, one line each - the same words on the PDF and the xlsx.
     *
     * @param  array<string, mixed>  $report
     * @return list<string>
     */
    public static function notes(array $report): array
    {
        $notes = [
            __('Exam total: the grand total over :exams, marked subjects only, AB and a missing mark counted as 0.', [
                'exams' => $report['exams']->pluck('name')->implode(' + '),
            ]),
            __('Percentage: of the grand total over its maximum. For a student who did not pass, it is the same sum with AB as 0 - shown for the counts, not a result.'),
            __('Appeared: at least one mark typed in a marked subject of these exams (a number, not AB). A part worked out from earlier tests does not count.'),
            __('Passed: appeared, no AB and no theory below the pass mark in a subject that decides the result, and no mark still missing.'),
            __('Percentage bands count passed students only: up to 40% includes 40.00; 41% – 60% is above 40 up to 60, and so on.'),
            __('Social category: EWS is counted under General. Transgender is the gender list’s third value (Other).'),
        ];

        if ($report['summary']['incomplete'] > 0) {
            $notes[] = trans_choice(
                '{1}One student who appeared still has a mark missing - counted as appeared, not as passed.|[2,*]:count students who appeared still have a mark missing - counted as appeared, not as passed.',
                $report['summary']['incomplete'],
                ['count' => $report['summary']['incomplete']],
            );
        }

        return $notes;
    }

    // ============================================================== files

    /** @param array<string, mixed> $report */
    public function pdf(array $report): PrintablePdf
    {
        $school = $this->context->school();

        return Pdf::loadView('pdf.exam-udise.report', [
            'report' => $report,
            'notes' => self::notes($report),
            'school' => $school,
            'letterhead' => Letterhead::for($school),
        ])->setPaper('a4', 'landscape');
    }

    /** @param array<string, mixed> $report */
    public function xlsx(array $report, string $fileName): StreamedResponse
    {
        return response()->streamDownload(fn () => $this->writeXlsx($report, 'php://output'), $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * The school's letterhead goes above both sheets when one is uploaded
     * (Sheet::report()).
     *
     * @param  array<string, mixed>  $report
     */
    public function writeXlsx(array $report, string $target): void
    {
        Sheet::report($target, fn (string $file, int $top) => $this->writeXlsxTo($report, $file, $top));
    }

    /**
     * $top blank rows first on each sheet - room for the letterhead.
     *
     * @param  array<string, mixed>  $report
     */
    private function writeXlsxTo(array $report, string $target, int $top): void
    {
        $bold = (new Style)->setFontBold();
        $writer = new Writer;
        $writer->openToFile($target);
        $room = function () use ($writer, $top): void {
            for ($i = 0; $i < $top; $i++) {
                $writer->addRow(Row::fromValues([]));
            }
        };

        // ---- Students: the old list, plus what the counts were made from ----
        $sheet = $writer->getCurrentSheet();
        $sheet->setName(__('Students'));
        $room();
        $writer->addRow(Row::fromValues([$report['title']], $bold));
        $writer->addRow(Row::fromValues([__('Exams').': '.$report['exams']->pluck('name')->implode(' + ')]));
        $writer->addRow(Row::fromValues([]));
        $headings = self::listHeadings();
        $writer->addRow(new Row(array_map(fn (string $h) => Cell::fromValue($h, $bold), $headings), Sheet::border()));
        $sheet->setSheetView((new SheetView)->setFreezeRow(5 + $top));
        $sheet->setColumnWidth(14, 1, 2, 4, 6, 7);
        $sheet->setColumnWidth(30, 3);
        $sheet->setColumnWidth(16, 5, 8, 9, 10, 11);

        $results = self::resultLabels();

        foreach ($report['rows'] as $row) {
            $writer->addRow(Row::fromValues([
                $row['admission_no'],
                $row['class_section'],
                $row['name'],
                $row['attendance'],
                $row['house'],
                $row['total'],
                $row['percent'] === null ? null : round($row['percent'], 1),
                $row['gender'],
                $row['category'],
                $row['max'],
                $results[$row['result']],
            ], Sheet::border()));
        }

        $writer->addRow(Row::fromValues([]));

        foreach (self::notes($report) as $note) {
            $writer->addRow(Row::fromValues([$note]));
        }

        // ---- Counts: what UDISE+ asks for ----
        $counts = $writer->addNewSheetAndMakeItCurrent();
        $counts->setName(__('Counts'));
        $counts->setColumnWidth(26, 1);
        $counts->setColumnWidthForRange(14, 2, 8);
        $room();
        $writer->addRow(Row::fromValues([$report['title']], $bold));
        $writer->addRow(Row::fromValues([]));

        foreach (['appeared' => __('Appeared'), 'passed' => __('Passed')] as $key => $label) {
            $writer->addRow(Row::fromValues([$label], $bold));
            $writer->addRow(new Row(array_map(fn (string $h) => Cell::fromValue($h, $bold), [__('Gender'), ...array_values(self::categoryColumns()), __('Total')]), Sheet::border()));

            foreach ([...self::genderColumns(), 'TOTAL' => __('Total')] as $g => $gLabel) {
                $writer->addRow(Row::fromValues([$gLabel, ...array_values($report[$key][$g])], Sheet::border()));
            }

            $writer->addRow(Row::fromValues([]));
        }

        $writer->addRow(Row::fromValues([__('Passed, by percentage')], $bold));
        $writer->addRow(new Row(array_map(fn (string $h) => Cell::fromValue($h, $bold), [__('Percentage'), ...array_values(self::genderColumns()), __('Total')]), Sheet::border()));

        foreach ([...self::bandLabels(), 'TOTAL' => __('Total')] as $b => $bLabel) {
            $writer->addRow(Row::fromValues([$bLabel, ...array_values($report['bands'][$b])], Sheet::border()));
        }

        $writer->addRow(Row::fromValues([]));
        $s = $report['summary'];
        $writer->addRow(Row::fromValues([__('Students on the list'), $s['students']], Sheet::border()));
        $writer->addRow(Row::fromValues([__('Not appeared'), $s['not_appeared']], Sheet::border()));
        $writer->addRow(Row::fromValues([__('Not passed'), $s['failed']], Sheet::border()));
        $writer->addRow(Row::fromValues([__('Incomplete'), $s['incomplete']], Sheet::border()));
        $writer->addRow(Row::fromValues([]));

        foreach (self::notes($report) as $note) {
            $writer->addRow(Row::fromValues([$note]));
        }

        $writer->close();
    }

    /**
     * The list's columns: the old report's seven, in its order, then what the
     * counts were made from.
     *
     * @return list<string>
     */
    public static function listHeadings(): array
    {
        return [
            __('Admission Id'), __('Class / Section'), __('Name'), __('Attendance'), __('House'),
            __('Exam Total'), __('Percentage'),
            __('Gender'), __('Category'), __('Out of'), __('Result'),
        ];
    }

    /** "UDISE VI-A 2026-27" - the file name, without its extension. */
    public static function fileStem(array $report): string
    {
        $class = $report['class'];

        return 'UDISE '.($class->code ?: $class->name).($report['section'] ? '-'.$report['section']->name : '').' '.$report['session'];
    }
}
