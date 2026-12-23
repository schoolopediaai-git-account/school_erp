<?php

namespace App\Services\Reports;

use App\Models\Student;
use App\Support\Imports\Sheet;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports -> Students · class-wise, as an Excel workbook: the class-by-class
 * (or section-by-section) table exactly as the screen counts it, with its
 * Total row; the students behind one number when that list is open; and
 * the filters it was made with.
 *
 * Only writes: every count and every list cell comes from the page's own
 * Breakdown (App\Services\Reports\Breakdowns), already worked out.
 *
 * @phpstan-type Table array{what: string, group_word: string, place: string, columns: array<string, string>, groups: array<int, string>, counts: array<int, array<string, int>>, totals: array<string, int>, grand: int}
 * @phpstan-type StudentList array{label: string, students: Collection<int, Student>, columns: array<string, array<int, string>>}
 */
class StudentClassWiseExport
{
    /**
     * @param  Table  $table
     * @param  StudentList|null  $list
     */
    public function download(array $table, ?array $list, string $fileName): StreamedResponse
    {
        return response()->streamDownload(
            fn () => $this->writeWorkbook('php://output', $table, $list),
            $fileName,
            ['Content-Type' => Sheet::MIME],
        );
    }

    /**
     * @param  Table  $table
     * @param  StudentList|null  $list
     */
    public function writeWorkbook(string $target, array $table, ?array $list): void
    {
        $sheets = [[
            'name' => $table['group_word'] === __('Section') ? __('Sections') : __('Classes'),
            'headings' => [$table['group_word'], ...array_values($table['columns']), __('Total')],
            'rows' => $this->tableRows($table),
            'widths' => [1 => 24],
        ]];

        if ($list !== null) {
            $sheets[] = [
                'name' => __('Students'),
                'headings' => [
                    __('Student'), __('Admission no'), __('RTE'), __('Class'), __('Section'), __('Roll no'), __('Group'),
                    ...array_map('strval', array_keys($list['columns'])),
                ],
                'rows' => $this->studentRows($list),
                'widths' => [1 => 28, 7 => 28],
            ];
        }

        $filters = [
            [__('Report'), $table['what']],
            [__('Showing'), $table['place']],
        ];
        if ($list !== null) {
            $filters[] = [__('Group'), $list['label']];
        }
        $filters[] = [__('Made on'), now()->format('d/m/Y H:i')];

        $sheets[] = [
            'name' => __('Filters'),
            'headings' => [__('What'), __('Value')],
            'rows' => array_map(self::plainRow(...), $filters),
            'widths' => [1 => 18, 2 => 48],
        ];

        Sheet::writeBook($target, $sheets, letterhead: true);
    }

    /**
     * One row a class (or section), its count in every value and its total;
     * then the Total row, as the table's foot.
     *
     * @param  Table  $table
     * @return list<list<string|int|float|null>>
     */
    private function tableRows(array $table): array
    {
        $rows = [];

        foreach ($table['groups'] as $id => $name) {
            $counts = $table['counts'][$id] ?? [];
            $cells = array_map(fn ($key) => (int) ($counts[$key] ?? 0), array_keys($table['columns']));
            $rows[] = self::plainRow([$name, ...$cells, (int) array_sum($counts)]);
        }

        $rows[] = [
            __('Total'),
            ...array_map(fn ($key) => (int) ($table['totals'][$key] ?? 0), array_keys($table['columns'])),
            $table['grand'],
        ];

        return $rows;
    }

    /**
     * @param  StudentList  $list
     * @return list<list<string|int|float|null>>
     */
    private function studentRows(array $list): array
    {
        return $list['students']->map(function (Student $student) use ($list) {
            $enrollment = $student->currentEnrollment;
            $roll = $enrollment?->roll_no;

            $extra = array_map(
                fn (array $cells) => self::cell($cells[$student->id] ?? null),
                array_values($list['columns']),
            );

            return self::plainRow([
                $student->fullName(),
                $student->admission_no,
                $student->isRte() ? __('Yes') : __('No'),
                $enrollment?->schoolClass?->name,
                $enrollment?->section?->name,
                is_numeric($roll) && ctype_digit((string) $roll) ? (int) $roll : $roll,
                $list['label'],
                ...$extra,
            ]);
        })->values()->all();
    }

    /**
     * A list cell as the screen shows it, made a number when it is one:
     * "42", "87.5%", "₹4,500.00" and "−₹200.00" become 42, 87.5, 4500 and
     * -200. "—" (nothing to show) is an empty cell; "12 / 20" or a grade
     * stays text.
     */
    private static function cell(?string $text): string|int|float|null
    {
        if ($text === null || $text === '' || $text === '—') {
            return null;
        }

        if (preg_match('/^(−|-)?₹?([\d,]+(?:\.\d+)?)%?$/u', $text, $m) !== 1) {
            return $text;
        }

        $number = str_replace(',', '', $m[2]);
        $value = str_contains($number, '.') ? (float) $number : (int) $number;

        return $m[1] !== '' ? -$value : $value;
    }

    /**
     * A text cell that starts with = + - @ or a tab is written with an
     * apostrophe in front, so Excel never reads a typed name as a formula.
     *
     * @param  list<string|int|float|null>  $row
     * @return list<string|int|float|null>
     */
    private static function plainRow(array $row): array
    {
        return array_map(
            fn ($value) => is_string($value) && preg_match('/^[=+\-@\t]/', $value) === 1 ? "'".$value : $value,
            $row,
        );
    }
}
