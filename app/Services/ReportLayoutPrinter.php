<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\ReportLayout;
use App\Support\Context\SchoolContext;
use App\Support\Exams\LayoutFields;
use App\Support\Exams\LayoutPreviewData;
use App\Support\Printing\Letterhead;
use App\Support\Printing\PrintablePdf;
use App\Support\Printing\PrintFonts;
use App\Support\Printing\PrintImage;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\FontMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A report card printed from the school's layout: for each student, each
 * page of the layout - the uploaded picture underneath (plain paper) or not
 * (the school's printed stationery) - and every placed value in its box.
 *
 * Every figure is the engine's (ExamSheetService::sheet()); this only says
 * where it goes and how a blank reads. The two blanks are here and nowhere
 * else:
 *   - BLANK_MARK "-": a total or grade blanked by an AB or a missing mark,
 *     as the I-VIII cards print it (sophia-exam-reports.md §5.3);
 *   - NONE "--": a value that is not there (no grade typed, no rank, no
 *     percentage), as the IX-XII card prints it (§5.4).
 */
class ReportLayoutPrinter
{
    public const BLANK_MARK = '-';

    public const NONE = '--';

    /** The photo is printed no bigger than this many pixels a side. */
    private const PHOTO_PX = 600;

    /** The letterhead keeps this far off the paper's sides and top (mm), and this far off the room's foot. */
    public const LETTERHEAD_SIDE_MM = 10;

    public const LETTERHEAD_TOP_MM = 4;

    public const LETTERHEAD_FOOT_MM = 2;

    /** A value too long for its box shrinks to fit, down to this share of its size; past that it is cut. */
    public const SHRINK_FLOOR = 0.6;

    private ?FontMetrics $metrics = null;

    public function __construct(private readonly GradeScaleService $grades) {}

    /**
     * One sheet's students as a PDF.
     *
     * @param  array<string, mixed>  $sheet  ExamSheetService::sheet()
     * @param  list<array<string, mixed>>  $students  rows of $sheet['students']
     * @param  array{background?: bool, letterhead?: bool, guides?: bool, result_date?: ?string, reopen_date?: ?string}  $options
     */
    public function pdf(ReportLayout $layout, array $sheet, array $students, array $options): string
    {
        return $this->document($layout, $this->cards($layout, $sheet, $students, $options), $options)->output();
    }

    /**
     * @param  list<array<string, mixed>>  $cards  from cards(), any number of sheets
     * @param  array<string, mixed>  $options
     */
    public function document(ReportLayout $layout, array $cards, array $options): PrintablePdf
    {
        [$w, $h] = $layout->paperMm();

        // Points, so LETTER and a landscape page are exact.
        return Pdf::loadView('pdf.report-layout.card', $this->viewData($layout, $cards, $options))
            ->setPaper([0, 0, $w / 25.4 * 72, $h / 25.4 * 72]);
    }

    /**
     * @param  list<array<string, mixed>>  $cards
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function viewData(ReportLayout $layout, array $cards, array $options): array
    {
        return [
            'layout' => $layout,
            'paper' => $layout->paperMm(),
            'cards' => $cards,
            'guides' => (bool) ($options['guides'] ?? false),
            'letterheadRoom' => $layout->letterheadRoomMm(),
            'fit' => fn (string $text, float $widthMm, float $size, bool $bold) => $this->fit($text, $widthMm, $size, $bold),
            'fitHeader' => fn (string $text, float $widthMm, float $size, bool $bold, float $rowMm) => $this->fitHeader($text, $widthMm, $size, $bold, $rowMm),
        ];
    }

    /**
     * The font size (pt) at which one line of Noto Sans fits $widthMm - the
     * size asked for when it fits, else smaller, but not below SHRINK_FLOOR
     * of it (a name of forty letters in a 60 mm box still prints).
     */
    public function fit(string $text, float $widthMm, float $size, bool $bold): float
    {
        if ($text === '' || $widthMm <= 0) {
            return $size;
        }

        $this->metrics ??= PrintFonts::register(app('dompdf'))->getFontMetrics();
        $font = $this->metrics->getFont('Noto Sans', $bold ? 'bold' : 'normal');

        if ($font === null) {
            return $size;
        }

        $width = $this->metrics->getTextWidth($text, $font, $size);
        $room = $widthMm / 25.4 * 72;

        if ($width <= $room) {
            return $size;
        }

        return max(round($size * self::SHRINK_FLOOR, 1), floor($size * $room / $width * 10) / 10);
    }

    /**
     * A header cell: one line if it fits at SHRINK_FLOOR or better, else two
     * lines when two fit the row (a part title like "Subject Enrichment
     * (5)" over a 12 mm column) - {size pt, lines}.
     *
     * @return array{size: float, lines: int}
     */
    public function fitHeader(string $text, float $widthMm, float $size, bool $bold, float $rowMm): array
    {
        $one = $this->fit($text, $widthMm, $size, $bold);

        if ($one > round($size * self::SHRINK_FLOOR, 1) || ! str_contains(trim($text), ' ')) {
            return ['size' => $one, 'lines' => 1];
        }

        // Broken at the space nearest the middle; the longer half decides the size.
        $words = preg_split('/\s+/', trim($text)) ?: [];
        $best = null;

        for ($i = 1; $i < count($words); $i++) {
            $first = implode(' ', array_slice($words, 0, $i));
            $second = implode(' ', array_slice($words, $i));
            $fits = min($this->fit($first, $widthMm, $size, $bold), $this->fit($second, $widthMm, $size, $bold));
            $best = max($best ?? 0.0, $fits);
        }

        $two = (float) $best;

        if (2 * $two * 1.1 > $rowMm / 25.4 * 72) {
            return ['size' => $one, 'lines' => 1];
        }

        return ['size' => $two, 'lines' => 2];
    }

    /**
     * Each student's pages, every field worked out: [{name, pages: [{background, letterhead, items}]}].
     * `letterhead` (first page only) is the school's letterhead fitted in the
     * layout's room at the top - see letterhead().
     * An item: {field, label, kind: text|image|table, text, wrap, image, table}.
     *
     * @param  array<string, mixed>  $sheet
     * @param  list<array<string, mixed>>  $students
     * @param  array<string, mixed>  $options
     * @return list<array<string, mixed>>
     */
    public function cards(ReportLayout $layout, array $sheet, array $students, array $options): array
    {
        $background = (bool) ($options['background'] ?? $layout->print_background);
        $wanted = (bool) ($options['letterhead'] ?? $layout->print_letterhead);
        $letterhead = $this->letterhead($layout, $wanted);
        // No letterhead picture uploaded: the school's name and address in the room instead.
        $heading = $letterhead === null && $wanted && $layout->letterheadRoomMm() > 0 ? $this->schoolHeading() : null;
        $catalogue = LayoutFields::all();
        $pages = [];

        foreach (array_values((array) $layout->pages) as $i => $page) {
            $path = (string) ($page['path'] ?? '');
            // A sample being previewed before it is installed brings its own
            // file (`file`, absolute); a layout's pages are on the private disk.
            $file = isset($page['file']) && is_file((string) $page['file']) ? (string) $page['file'] : null;
            $pages[$i] = [
                // A file path, not a data URI: dompdf reads it once for the whole print.
                'background' => ! $background ? null : ($file ?? ($path !== '' && Storage::disk(ReportLayout::DISK)->exists($path)
                    ? Storage::disk(ReportLayout::DISK)->path($path) : null)),
                'letterhead' => $i === 0 ? $letterhead : null,
                'heading' => $i === 0 ? $heading : null,
                'fields' => [],
            ];
        }

        foreach ((array) $layout->fields as $field) {
            if (isset($pages[(int) $field['page']], $catalogue[$field['key']])) {
                $pages[(int) $field['page']]['fields'][] = $field;
            }
        }

        // Subject categories that have their own table are not repeated in
        // the co-scholastic one.
        $ownTables = collect((array) $layout->fields)->where('key', 'exam.category')->pluck('options.kind')->filter()->unique()->all();

        $out = [];

        foreach ($students as $student) {
            $card = ['name' => (string) $student['display_name'], 'pages' => []];

            foreach ($pages as $page) {
                $items = [];

                foreach ($page['fields'] as $field) {
                    $items[] = $this->item($field, $catalogue[$field['key']], $sheet, $student, $options, $ownTables);
                }

                $card['pages'][] = ['background' => $page['background'], 'letterhead' => $page['letterhead'], 'heading' => $page['heading'], 'items' => $items];
            }

            $out[] = $card;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $def
     * @param  array<string, mixed>  $sheet
     * @param  array<string, mixed>  $st
     * @param  array<string, mixed>  $options
     * @param  list<string>  $ownTables
     * @return array<string, mixed>
     */
    private function item(array $field, array $def, array $sheet, array $st, array $options, array $ownTables): array
    {
        $item = ['field' => $field, 'label' => $def['label'], 'kind' => $def['type'], 'text' => null, 'wrap' => false, 'image' => null, 'table' => null];

        $exam = null;

        if ($def['exam']) {
            $exam = $sheet['exams'][((int) $field['exam']) - 1] ?? null;

            // A slot beyond the exams picked prints nothing.
            if (! $exam instanceof Exam) {
                $item['kind'] = 'none';

                return $item;
            }
        }

        switch ($def['type']) {
            case LayoutFields::LABEL:
                $item['kind'] = LayoutFields::TEXT;
                $item['text'] = (string) ($field['options']['text'] ?? '');
                break;

            case LayoutFields::IMAGE:
                if ($field['key'] === 'card.letterhead') {
                    $item['image'] = $this->fitted(Letterhead::for(app(SchoolContext::class)->school())['image'], (float) $field['w'], (float) $field['h']);
                    if ($item['image'] === null) {
                        $item['kind'] = 'heading';
                        $item['heading'] = $this->schoolHeading();
                    }
                    break;
                }
                $item['image'] = $this->photo($st, (float) $field['w'], (float) $field['h']);
                break;

            case LayoutFields::TABLE:
                $item['table'] = $this->table($field, $sheet, $st, $exam, $ownTables);
                break;

            default:
                $item['text'] = $this->text($field, $sheet, $st, $exam, $options);
                $item['wrap'] = $field['key'] === 'card.remark';
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $sheet
     * @param  array<string, mixed>  $st
     * @param  array<string, mixed>  $options
     */
    private function text(array $field, array $sheet, array $st, ?Exam $exam, array $options): ?string
    {
        $format = (string) ($field['options']['format'] ?? 'd-m-Y');
        $number = fn ($v) => $v === null ? null : ExamSheetService::number((float) $v);
        $examRow = $exam ? ($st['exams'][$exam->id] ?? null) : null;
        // A number field: to the places the school picked, else as entered.
        $decimals = isset($field['options']['decimals']) ? (int) $field['options']['decimals'] : null;
        $figure = fn ($v) => $v === null ? null : self::figure((float) $v, $decimals);
        $sign = (bool) ($field['options']['percent_sign'] ?? false);
        $percent = fn ($v) => $v === null ? self::NONE : $figure($v).($sign ? ' %' : '');

        return match ($field['key']) {
            'student.name' => (string) $st['display_name'],
            'student.roll' => $st['roll'] === null ? null : (string) $st['roll'],
            'student.admission_no' => $st['admission_no'],
            'student.class_section' => $this->classSection($sheet, $st),
            'student.dob' => $st['dob'] ? $this->date(Carbon::parse($st['dob']), $format) : null,
            'student.father' => $this->title($st['father']),
            'student.mother' => $this->title($st['mother']),
            'student.attendance' => $st['attendance']['text'] ?? null,
            'student.height' => $number($st['note']['height_cm']),
            'student.weight' => $number($st['note']['weight_kg']),
            'student.blood_group' => $st['blood_group'],
            'student.aadhaar' => $st['aadhaar'],
            'student.pen' => $st['pen'],
            'student.apaar_id' => $st['apaar_id'],
            'student.house' => $st['house'],
            'student.stream' => $st['stream'],
            'card.session' => $this->session($sheet),
            'card.result_date' => $this->typedDate($options['result_date'] ?? null, $format),
            'card.reopen_date' => $this->typedDate($options['reopen_date'] ?? null, $format),
            'card.promoted_to' => $st['note']['promoted_to'],
            'card.remark' => $st['note']['remark'],
            'exam.name' => $exam?->name,
            'exam.total' => $examRow ? $figure($examRow['total']) : null,
            'exam.max' => $examRow ? $figure($examRow['max']) : null,
            'exam.percent' => $examRow ? $percent(self::examPercent($examRow)) : null,
            'exam.grade' => $examRow ? self::gradeOf($examRow) : null,
            'result.grand_total' => $figure($st['grand']),
            'result.max' => $figure($st['max']),
            'result.percent' => $percent($st['percent']),
            'result.grade' => self::gradeOf($st),
            'result.division' => $st['division'] ?? self::NONE,
            'result.rank' => $st['rank_label'] ?? self::NONE,
            default => null,
        };
    }

    /**
     * A figure to $decimals places ("95.40"), or as entered when null - up to
     * two places, trailing zeros dropped ("95.4"), as every sheet prints.
     */
    public static function figure(float $value, ?int $decimals): string
    {
        return $decimals === null
            ? ExamSheetService::number($value)
            : number_format(round($value, $decimals), $decimals, '.', '');
    }

    /**
     * An exam's percentage: the engine's when it gives one (null when the
     * student failed or a mark is missing), else the total over the maximum.
     *
     * @param  array<string, mixed>  $examRow
     */
    public static function examPercent(array $examRow): ?float
    {
        if (array_key_exists('percent', $examRow)) {
            return $examRow['percent'] === null ? null : (float) $examRow['percent'];
        }

        return (int) $examRow['max'] > 0 ? round((float) $examRow['total'] / (int) $examRow['max'] * 100, 2) : null;
    }

    /**
     * A grade the engine works out (an exam's, or the overall one): "--" when
     * it gives none, nothing at all while it does not give the key.
     *
     * @param  array<string, mixed>  $row
     */
    private static function gradeOf(array $row): ?string
    {
        if (! array_key_exists('grade', $row)) {
            return null;
        }

        return $row['grade'] === null || $row['grade'] === '' ? self::NONE : (string) $row['grade'];
    }

    /**
     * Header (or null) and rows, each a list of cells; `widths` in %; `aligns`.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $sheet
     * @param  array<string, mixed>  $st
     * @param  list<string>  $ownTables
     * @return array{header: ?list<string>, rows: list<list<string>>, widths: list<float>, aligns: list<string>, row_height: float}
     */
    private function table(array $field, array $sheet, array $st, ?Exam $exam, array $ownTables): array
    {
        if ($field['key'] === LayoutFields::CUSTOM) {
            return $this->customTable($field, $sheet, $st);
        }

        $options = (array) $field['options'];
        $parts = $exam ? array_values((array) ($sheet['parts'][$exam->id] ?? [])) : [];
        $subjects = collect($sheet['subjects']);

        // Columns with `parts` opened out, one a part of the exam. Each
        // column's share of the width: the school's (options.widths, `parts`'
        // share split between its parts), else the subject three, the rest one.
        $columns = [];
        $shares = array_values((array) ($options['widths'] ?? []));

        foreach (array_values((array) $options['columns']) as $i => $code) {
            $share = isset($shares[$i]) ? (float) $shares[$i] : ($code === 'subject' ? 3.0 : 1.0);

            if ($code === 'parts') {
                foreach ($parts as $part) {
                    $columns[] = ['code' => 'part', 'part' => $part, 'share' => isset($shares[$i]) ? $share / max(1, count($parts)) : 1.0];
                }
            } elseif (str_starts_with($code, 'part:')) {
                $part = $parts[((int) substr($code, 5)) - 1] ?? null;
                $columns[] = ['code' => 'part', 'part' => $part, 'share' => $share];
            } elseif (str_starts_with($code, 'part_max:')) {
                $part = $parts[((int) substr($code, 9)) - 1] ?? null;
                $columns[] = ['code' => 'part_max', 'part' => $part, 'share' => $share];
            } else {
                $columns[] = ['code' => $code, 'part' => null, 'share' => $share];
            }
        }

        $header = array_map(fn (array $c) => match ($c['code']) {
            'subject' => __('Subject'),
            'part' => $c['part'] ? $c['part']['title'].' ('.$c['part']['max'].')' : '',
            'total' => __('Total'),
            'max' => __('Max'),
            'grade' => __('Grade'),
            'theory' => __('Theory'),
            'practical' => __('Practical'),
            'part_max' => $c['part'] ? __(':part M.M', ['part' => $c['part']['title']]) : '',
            'theory_max' => __('Theory M.M'),
            'practical_max' => __('Practical M.M'),
            'percent' => '%',
            default => '',
        }, $columns);

        $rows = [];
        $partRows = (bool) ($options['parts_as_rows'] ?? false);
        $empty = (string) ($options['empty'] ?? self::BLANK_MARK);

        if ($field['key'] === 'result.combined') {
            $rows = $this->combinedRows($sheet, $st, $columns);
        } else {
            $results = (array) ($st['exams'][$exam?->id]['subjects'] ?? []);

            foreach ($subjects as $s) {
                $r = $results[$s['id']] ?? null;

                if ($r === null) {
                    continue;
                }

                // A marks-or-grade student given a grade stays in the
                // subject's own marks table, the grade printed in its Total
                // (marks-or-grade-plan.md 2b).
                $direct = (bool) ($r['direct'] ?? false);
                $wanted = match ($field['key']) {
                    'exam.marks' => (! $r['graded'] || $direct) && ! $s['shows_grade'],
                    'exam.coscholastic' => (($r['graded'] && ! $direct) || $s['shows_grade']) && ! in_array($s['kind'], $ownTables, true),
                    'exam.category' => $s['kind'] === ($options['kind'] ?? null),
                    default => false,
                };

                if ($wanted) {
                    $rows[] = array_map(fn (array $c) => $this->cell($c, $s, $r), $columns);

                    // Each part on a row of its own under the subject: its
                    // marks under Total, what it is out of under Max.
                    if ($partRows && $field['key'] === 'exam.marks') {
                        foreach ($this->subjectParts($parts, $r) as $part) {
                            $rows[] = array_map(fn (array $c) => match ($c['code']) {
                                'subject' => (string) $part['title'],
                                'total' => self::orEmpty((string) ($r['parts'][$part['id']] ?? ''), $empty),
                                'max' => (string) $part['max'],
                                default => $empty,
                            }, $columns);
                        }
                    }
                }
            }
        }

        $weights = array_column($columns, 'share');
        $sum = max(0.0001, array_sum($weights));
        $align = (string) ($field['align'] ?? 'center');

        return [
            'header' => ($options['header'] ?? true) ? $header : null,
            'rows' => $rows,
            'widths' => array_map(fn (float $w) => round($w / $sum * 100, 3), $weights),
            'aligns' => array_map(fn (array $c) => $c['code'] === 'subject' ? 'left' : $align, $columns),
            'row_height' => (float) ($options['row_height'] ?? 6),
        ];
    }

    /**
     * One cell of an exam's table.
     *
     * @param  array{code: string, part: ?array<string, mixed>, share: float}  $column
     * @param  array<string, mixed>  $s
     * @param  array<string, mixed>  $r
     */
    private function cell(array $column, array $s, array $r): string
    {
        $blank = $r['blank'] !== null;
        $n = fn ($v) => $v === null ? self::BLANK_MARK : (string) ExamSheetService::number((float) $v);

        return match ($column['code']) {
            'subject' => (string) $s['name'],
            // As typed - "AB" stays AB; a part the subject is not marked in is empty.
            'part' => $column['part'] ? (string) ($r['parts'][$column['part']['id']] ?? '') : '',
            'total' => $r['graded'] ? (($r['direct'] ?? false) ? (string) ($r['letter'] ?? self::NONE) : '') : $n($r['total']),
            'max' => $r['graded'] ? '' : (string) $r['max'],
            'grade' => $r['graded']
                ? ($r['letter'] ?? self::NONE)
                : ($r['grade'] ?? ($blank ? self::BLANK_MARK : self::NONE)),
            'theory' => $r['graded'] ? '' : $n($r['theory']),
            'practical' => $r['graded'] ? '' : ($r['practical_max'] > 0 ? $n($r['practical']) : ''),
            'part_max' => $column['part'] && isset($r['max_parts'][$column['part']['id']]) ? (string) $r['max_parts'][$column['part']['id']] : '',
            'theory_max' => $r['graded'] || (int) $r['theory_max'] <= 0 ? '' : (string) $r['theory_max'],
            'practical_max' => $r['graded'] || (int) $r['practical_max'] <= 0 ? '' : (string) $r['practical_max'],
            'percent' => $r['graded'] ? '' : $n($r['percent'] ?? null),
            default => '',
        };
    }

    /**
     * The parts a subject is marked in, in the exam's order - none when it is
     * marked in one part only (a subject with no parts has no part rows).
     *
     * @param  list<array<string, mixed>>  $examParts
     * @param  ?array<string, mixed>  $r
     * @return list<array{id: int, title: string, max: int}>
     */
    private function subjectParts(array $examParts, ?array $r): array
    {
        if ($r === null || $r['graded'] || count((array) $r['max_parts']) < 2) {
            return [];
        }

        $out = [];

        foreach ($examParts as $part) {
            if (isset($r['max_parts'][$part['id']])) {
                $out[] = ['id' => (int) $part['id'], 'title' => (string) $part['title'], 'max' => (int) $r['max_parts'][$part['id']]];
            }
        }

        return $out;
    }

    private static function orEmpty(string $value, string $empty): string
    {
        return $value === '' ? $empty : $value;
    }

    /**
     * "Your own table" (LayoutFields::CUSTOM): the columns the school built,
     * each from an exam slot or from every exam on the card added; a row a
     * marked subject the student has in any of them, in the sheet's subject
     * order - and, with parts_as_rows, a row a part under each subject, the
     * parts those of the first slot (in column order) the subject has parts
     * in. A part row's part is found in another slot by its title, else by
     * its place among the subject's parts there. Only Total and Max fill on
     * a part row; every other cell, and any cell with no value, prints the
     * table's `empty`.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $sheet
     * @param  array<string, mixed>  $st
     * @return array{header: ?list<string>, rows: list<list<string>>, widths: list<float>, aligns: list<string>, row_height: float}
     */
    private function customTable(array $field, array $sheet, array $st): array
    {
        $options = (array) $field['options'];
        $empty = (string) ($options['empty'] ?? self::BLANK_MARK);
        $exams = collect($sheet['exams'])->values();
        $columns = [];

        foreach (array_values((array) ($options['columns'] ?? [])) as $c) {
            $c = (array) $c;
            $source = (string) ($c['source'] ?? 'subject');
            $value = (string) ($c['value'] ?? '');
            $exam = ctype_digit($source) ? $exams->get(((int) $source) - 1) : null;
            $exam = $exam instanceof Exam ? $exam : null;
            $parts = $exam ? array_values((array) ($sheet['parts'][$exam->id] ?? [])) : [];
            $part = null;

            if (preg_match('/^part(_max)?:(\d)$/', $value, $m)) {
                $part = $parts[((int) $m[2]) - 1] ?? null;
            }

            $columns[] = [
                'source' => $source,
                'value' => $value,
                'exam' => $exam,
                'parts' => $parts,
                'part' => $part,
                'decimals' => isset($c['decimals']) ? (int) $c['decimals'] : null,
                'header' => isset($c['header']) && trim((string) $c['header']) !== '' ? (string) $c['header'] : $this->customHeader($source, $value, $part),
                'share' => isset($c['width']) ? (float) $c['width'] : ($source === 'subject' ? 3.0 : 1.0),
            ];
        }

        $slotColumns = array_values(array_filter($columns, fn (array $c) => $c['exam'] !== null));
        $wantsAll = collect($columns)->contains('source', 'all');
        $partRows = (bool) ($options['parts_as_rows'] ?? false);
        $rows = [];

        foreach ($sheet['subjects'] as $s) {
            if ($s['graded'] || $s['shows_grade']) {
                continue;
            }

            $result = fn (array $c): ?array => $c['exam'] ? ($st['exams'][$c['exam']->id]['subjects'][$s['id']] ?? null) : null;
            $combined = $wantsAll ? $this->combined($sheet, $st, $s) : null;

            if ($combined === null && ! collect($slotColumns)->contains(fn (array $c) => $result($c) !== null)) {
                continue;
            }

            $rows[] = array_map(fn (array $c) => match (true) {
                $c['source'] === 'subject' => (string) $s['name'],
                $c['source'] === 'all' => $this->combinedCell($c, $s, $sheet, $combined, $empty),
                default => $this->customCell($c, $result($c), $empty),
            }, $columns);

            if (! $partRows) {
                continue;
            }

            // The parts of the first slot the subject has parts in.
            $own = [];

            foreach ($slotColumns as $c) {
                $own = $this->subjectParts($c['parts'], $result($c));

                if ($own !== []) {
                    break;
                }
            }

            foreach ($own as $j => $part) {
                $rows[] = array_map(function (array $c) use ($part, $j, $result, $empty): string {
                    if ($c['source'] === 'subject') {
                        return $part['title'];
                    }

                    if ($c['exam'] === null || ! in_array($c['value'], ['total', 'max'], true)) {
                        return $empty;
                    }

                    $r = $result($c);
                    $theirs = $this->subjectParts($c['parts'], $r);
                    $title = mb_strtolower(trim($part['title']));
                    $match = collect($theirs)->first(fn (array $p) => mb_strtolower(trim($p['title'])) === $title) ?? ($theirs[$j] ?? null);

                    if ($match === null || $r === null) {
                        return $empty;
                    }

                    if ($c['value'] === 'max') {
                        return (string) $match['max'];
                    }

                    return self::orEmpty($this->typed((string) ($r['parts'][$match['id']] ?? ''), $c['decimals']), $empty);
                }, $columns);
            }
        }

        $weights = array_column($columns, 'share');
        $sum = max(0.0001, array_sum($weights));
        $align = (string) ($field['align'] ?? 'center');

        return [
            'header' => ($options['header'] ?? true) ? array_column($columns, 'header') : null,
            'rows' => $rows,
            'widths' => array_map(fn (float $w) => round($w / $sum * 100, 3), $weights),
            'aligns' => array_map(fn (array $c) => $c['source'] === 'subject' ? 'left' : $align, $columns),
            'row_height' => (float) ($options['row_height'] ?? 6),
        ];
    }

    /**
     * A column's heading when the school typed none.
     *
     * @param  ?array<string, mixed>  $part
     */
    private function customHeader(string $source, string $value, ?array $part): string
    {
        if ($source === 'subject') {
            return __('Subject');
        }

        if (str_starts_with($value, 'part:')) {
            return $part ? $part['title'].' ('.$part['max'].')' : '';
        }

        if (str_starts_with($value, 'part_max:')) {
            return $part ? __(':part M.M', ['part' => $part['title']]) : '';
        }

        return match ($value) {
            'total' => __('Total'),
            'max' => __('Max'),
            'grade' => __('Grade'),
            'percent' => '%',
            'theory' => __('Theory'),
            'theory_max' => __('Theory M.M'),
            'practical' => __('Practical'),
            'practical_max' => __('Practical M.M'),
            default => '',
        };
    }

    /** A mark as typed ("AB" stays AB), to the column's places when it is a number. */
    private function typed(string $cell, ?int $decimals): string
    {
        return $decimals !== null && is_numeric($cell) ? self::figure((float) $cell, $decimals) : $cell;
    }

    /**
     * One exam slot's cell of "Your own table".
     *
     * @param  array<string, mixed>  $c
     * @param  ?array<string, mixed>  $r
     */
    private function customCell(array $c, ?array $r, string $empty): string
    {
        if ($r === null || $r['graded']) {
            return $empty;
        }

        // A figure blanked by an AB or a missing mark prints "-", as the cards do.
        $n = fn ($v) => $v === null ? self::BLANK_MARK : self::figure((float) $v, $c['decimals']);
        $positive = fn ($v) => (int) $v > 0 ? (string) $v : $empty;
        $partId = $c['part']['id'] ?? null;

        $value = match (true) {
            str_starts_with($c['value'], 'part:') => $partId === null ? '' : $this->typed((string) ($r['parts'][$partId] ?? ''), $c['decimals']),
            str_starts_with($c['value'], 'part_max:') => $partId === null || ! isset($r['max_parts'][$partId]) ? '' : (string) $r['max_parts'][$partId],
            $c['value'] === 'total' => $n($r['total']),
            $c['value'] === 'max' => (string) $r['max'],
            $c['value'] === 'grade' => (string) ($r['grade'] ?? ($r['blank'] !== null ? self::BLANK_MARK : self::NONE)),
            $c['value'] === 'percent' => $n($r['percent'] ?? null),
            $c['value'] === 'theory' => (int) $r['theory_max'] > 0 ? $n($r['theory']) : $empty,
            $c['value'] === 'theory_max' => $positive($r['theory_max']),
            $c['value'] === 'practical' => (int) $r['practical_max'] > 0 ? $n($r['practical']) : $empty,
            $c['value'] === 'practical_max' => $positive($r['practical_max']),
            default => '',
        };

        return self::orEmpty($value, $empty);
    }

    /**
     * An "All exams added" cell.
     *
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $s
     * @param  array<string, mixed>  $sheet
     * @param  ?array{theory: float, practical: float, total: float, max: int}  $combined
     */
    private function combinedCell(array $c, array $s, array $sheet, ?array $combined, string $empty): string
    {
        if ($combined === null) {
            return $empty;
        }

        $n = fn (float $v) => self::figure(round($v, 2), $c['decimals']);

        return match ($c['value']) {
            'total' => $n($combined['total']),
            'max' => (string) $combined['max'],
            'theory' => $n($combined['theory']),
            'practical' => $n($combined['practical']),
            'grade' => $this->combinedGrade($s, $sheet, $combined['total'], $combined['max']),
            default => $empty,
        };
    }

    /**
     * Every exam printed, added subject by subject (the XI-XII card's Grand
     * Total columns): AB and a missing mark count 0, as the engine's
     * total_zero does (§3.6). Theory is the written parts' sum; practical the
     * rest. The grade is on the added total's percentage, from the scale the
     * engine grades the last exam on.
     *
     * @param  array<string, mixed>  $sheet
     * @param  array<string, mixed>  $st
     * @param  list<array{code: string, part: ?array<string, mixed>, share: float}>  $columns
     * @return list<list<string>>
     */
    private function combinedRows(array $sheet, array $st, array $columns): array
    {
        $rows = [];

        foreach ($sheet['subjects'] as $s) {
            if ($s['graded'] || $s['shows_grade']) {
                continue;
            }

            $combined = $this->combined($sheet, $st, $s);

            if ($combined === null) {
                continue;
            }

            ['theory' => $theory, 'practical' => $practical, 'total' => $total, 'max' => $max] = $combined;

            $rows[] = array_map(fn (array $c) => match ($c['code']) {
                'subject' => (string) $s['name'],
                'theory' => (string) ExamSheetService::number(round($theory, 2)),
                'practical' => (string) ExamSheetService::number(round($practical, 2)),
                'total' => (string) ExamSheetService::number(round($total, 2)),
                'grade' => $this->combinedGrade($s, $sheet, $total, $max),
                default => '',
            }, $columns);
        }

        return $rows;
    }

    /**
     * One subject over every exam on the card, AB and a missing mark as 0 -
     * null when the student has it in none of them.
     *
     * @param  array<string, mixed>  $sheet
     * @param  array<string, mixed>  $st
     * @param  array<string, mixed>  $s
     * @return ?array{theory: float, practical: float, total: float, max: int}
     */
    private function combined(array $sheet, array $st, array $s): ?array
    {
        $theory = 0.0;
        $practical = 0.0;
        $max = 0;
        $seen = false;

        foreach ($sheet['exams'] as $exam) {
            $r = $st['exams'][$exam->id]['subjects'][$s['id']] ?? null;

            if ($r === null || $r['graded']) {
                continue;
            }

            $seen = true;
            $written = collect($sheet['parts'][$exam->id] ?? [])->where('written', true)->pluck('id')->all();
            $t = 0.0;

            foreach ((array) $r['raw'] as $partId => $value) {
                if (in_array((int) $partId, $written, true)) {
                    $t += (float) $value;
                }
            }

            $theory += $t;
            $practical += (float) $r['total_zero'] - $t;
            $max += (int) $r['max'];
        }

        return $seen ? ['theory' => $theory, 'practical' => $practical, 'total' => $theory + $practical, 'max' => $max] : null;
    }

    /**
     * @param  array<string, mixed>  $s
     * @param  array<string, mixed>  $sheet
     */
    private function combinedGrade(array $s, array $sheet, float $total, int $max): string
    {
        if ($max <= 0) {
            return self::NONE;
        }

        // A preview's made-up subjects have no grade scale behind them.
        if ($sheet['preview'] ?? false) {
            return LayoutPreviewData::nineGrade(round($total / $max * 100, 2));
        }

        // The class's marks scale of the last exam, as the engine grades the
        // overall result on (sheet['scale']); worked out here for a sheet without it.
        if (array_key_exists('scale', $sheet)) {
            $version = $sheet['scale'];
        } else {
            $version = $this->grades->totalVersionFor($s['subject'], $sheet['class'], $sheet['exams']->last());
            $version?->loadMissing('bands');
        }

        // Through the engine's one grader, so the school's rounding rule
        // (round_before_grade: 90.6 % is A1) applies here too.
        return ExamSheetService::gradeOn($version, round($total / $max * 100, 2), (array) ($sheet['settings'] ?? [])) ?? self::NONE;
    }

    /**
     * The school's letterhead (Settings -> School details, "Print header")
     * fitted in the room the layout keeps at the top of its first page: inside
     * the paper's side margins, its shape kept, centred across and down -
     * {src, left, top, width, height} in mm from the page's top left.
     *
     * Null - nothing prints - when the layout has no room, printing it is
     * switched off, or the school has uploaded no letterhead.
     *
     * @return ?array{src: string, left: float, top: float, width: float, height: float}
     */
    public function letterhead(ReportLayout $layout, bool $wanted): ?array
    {
        $room = $layout->letterheadRoomMm();

        if (! $wanted || $room <= 0) {
            return null;
        }

        $src = Letterhead::for(app(SchoolContext::class)->school())['image'];

        if ($src === null) {
            return null;
        }

        $size = @getimagesizefromstring((string) base64_decode(substr($src, strlen('data:image/png;base64,'))));

        if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
            return null;
        }

        [$pw] = $layout->paperMm();
        $w = $pw - 2 * self::LETTERHEAD_SIDE_MM;
        // A small room still holds the letterhead: the margins give way first.
        $top = min((float) self::LETTERHEAD_TOP_MM, $room * 0.15);
        $h = $room - $top - min((float) self::LETTERHEAD_FOOT_MM, $room * 0.1);

        if ($w <= 0 || $h <= 0) {
            return null;
        }

        $scale = min($w / $size[0], $h / $size[1]);
        $iw = $size[0] * $scale;
        $ih = $size[1] * $scale;

        return [
            'src' => $src,
            'left' => round(self::LETTERHEAD_SIDE_MM + ($w - $iw) / 2, 2),
            'top' => round($top + ($h - $ih) / 2, 2),
            'width' => round($iw, 2),
            'height' => round($ih, 2),
        ];
    }

    /**
     * The photo fitted inside its box, centred, its shape kept (dompdf has
     * no object-fit): {src, left, top, width, height} in mm within the box.
     *
     * @param  array<string, mixed>  $st
     * @return ?array{src: string, left: float, top: float, width: float, height: float}
     */
    private function photo(array $st, float $w, float $h): ?array
    {
        $photo = $st['photo'] ?? null;
        // A preview's placeholder comes ready (LayoutPreviewData).
        $src = $st['photo_src'] ?? ($photo ? PrintImage::png($photo->disk, $photo->path, self::PHOTO_PX) : null);

        return $this->fitted($src, $w, $h);
    }

    /**
     * The school's name and address, printed where its letterhead goes when
     * no letterhead picture is uploaded - so a card is never headless.
     *
     * @return ?array{name: string, lines: list<string>}
     */
    public function schoolHeading(): ?array
    {
        $school = app(SchoolContext::class)->school();
        if ($school === null || trim((string) $school->name) === '') {
            return null;
        }

        return ['name' => (string) $school->name, 'lines' => array_slice(Letterhead::lines($school), 0, 2)];
    }

    /**
     * A PNG data URI fitted inside a w x h box, centred, its shape kept.
     *
     * @return ?array{src: string, left: float, top: float, width: float, height: float}
     */
    private function fitted(?string $src, float $w, float $h): ?array
    {
        if ($src === null) {
            return null;
        }

        $size = @getimagesizefromstring((string) base64_decode(substr($src, strlen('data:image/png;base64,'))));

        if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
            return null;
        }

        $scale = min($w / $size[0], $h / $size[1]);
        $iw = $size[0] * $scale;
        $ih = $size[1] * $scale;

        return ['src' => $src, 'left' => round(($w - $iw) / 2, 2), 'top' => round(($h - $ih) / 2, 2), 'width' => round($iw, 2), 'height' => round($ih, 2)];
    }

    /**
     * "VI - A", "XI - Science": the class's code and the section.
     *
     * @param  array<string, mixed>  $sheet
     * @param  array<string, mixed>  $st
     */
    private function classSection(array $sheet, array $st): string
    {
        $class = (string) ($sheet['class']->code ?: $sheet['class']->name);
        $section = $st['section']?->name;

        return $section ? $class.' - '.$section : $class;
    }

    /** "2026-2027", as the old cards head themselves. @param array<string, mixed> $sheet */
    private function session(array $sheet): string
    {
        $session = $sheet['session'];

        return $session->starts_on && $session->ends_on
            ? $session->starts_on->format('Y').'-'.$session->ends_on->format('Y')
            : (string) $session->name;
    }

    private function title(?string $name): ?string
    {
        return $name === null || trim($name) === '' ? null : ExamSheetService::titleCase(trim($name));
    }

    /** A date typed dd-mm-yyyy, in the field's format. */
    private function typedDate(?string $typed, string $format): ?string
    {
        if ($typed === null || $typed === '') {
            return null;
        }

        return $this->date(Carbon::createFromFormat('!d-m-Y', $typed), $format);
    }

    private function date(Carbon $date, string $format): string
    {
        return $format === 'long' ? $date->format('jS F, Y') : $date->format($format === 'd/m/Y' ? 'd/m/Y' : 'd-m-Y');
    }
}
