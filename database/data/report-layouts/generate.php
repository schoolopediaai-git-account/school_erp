<?php

/*
| The three built-in report card samples a school can start a layout from
| (owner, 2026-09-30: "3 sample report ka layout vi generate kardo class range
| ke hisab se" - starting from Nursery):
|
|   pre-primary     Nursery, Lower KG, Upper KG     A4 portrait, 1 page
|   primary-middle  Classes I - VIII                A4 landscape, 2 pages (a folded card)
|   senior          Classes IX - XII                A4 portrait, 1 page, top left for letterhead
|
| This script is the one source of both halves of a sample: it draws each
| page picture (frame, headings, labels, table rulings, signature lines - no
| values) with GD, and writes the field placements that sit in those boxes
| to database/data/report-layouts.php. Every box is laid out in mm here, so
| a value lands exactly where its box is drawn.
|
| Run from the repository root:  php database/data/report-layouts/generate.php
| Pictures are 150 dpi PNG (A4 portrait 1240 x 1754 px, landscape 1754 x 1240).
*/

const DPI = 150;

$root = dirname(__DIR__, 3);
// The ERP's two fonts (owner, 2026-12-04: "max 2 font", standard Google
// fonts): Noto Sans for labels, Poppins for titles and headings - the same
// files the PDFs use (public/fonts, PrintFonts), so a value printed on the
// card matches the label drawn under it.
$fonts = $root.'/public/fonts/';
define('SANS', $fonts.'NotoSans-Regular.ttf');
define('SANS_BOLD', $fonts.'Poppins-SemiBold.ttf');

foreach ([SANS, SANS_BOLD] as $font) {
    if (! is_file($font)) {
        fwrite(STDERR, "Font missing: {$font}
");
        exit(1);
    }
}

function px(float $mm): int
{
    return (int) round($mm / 25.4 * DPI);
}

/** GD's TrueType size assumes 96 dpi; this is `pt` at our 150 dpi. */
function gdSize(float $pt): float
{
    return $pt * DPI / 96;
}

/** One page picture being drawn, plus the fields placed on it. */
final class Sheet
{
    public GdImage $im;

    /** @var array<string, int> */
    public array $c = [];

    public function __construct(public float $wMm, public float $hMm)
    {
        $this->im = imagecreatetruecolor(px($wMm), px($hMm));
        imageantialias($this->im, false);
        imagealphablending($this->im, true);
        foreach ([
            'white' => [255, 255, 255],
            'ink' => [26, 26, 26],
            'grey' => [96, 96, 96],
            'rule' => [150, 150, 150],
            'faint' => [200, 200, 200],
            'tint' => [236, 236, 236],
            'band' => [222, 222, 222],
        ] as $name => [$r, $g, $b]) {
            $this->c[$name] = imagecolorallocate($this->im, $r, $g, $b);
        }
        imagefilledrectangle($this->im, 0, 0, px($wMm) - 1, px($hMm) - 1, $this->c['white']);
    }

    public function fill(float $x, float $y, float $w, float $h, string $color = 'tint'): void
    {
        imagefilledrectangle($this->im, px($x), px($y), px($x + $w) - 1, px($y + $h) - 1, $this->c[$color]);
    }

    /** A horizontal line; $t in px. */
    public function hline(float $x1, float $x2, float $y, int $t = 2, string $color = 'ink'): void
    {
        $py = px($y) - intdiv($t, 2);
        imagefilledrectangle($this->im, px($x1), $py, px($x2) - 1, $py + $t - 1, $this->c[$color]);
    }

    public function vline(float $x, float $y1, float $y2, int $t = 2, string $color = 'ink'): void
    {
        $pxx = px($x) - intdiv($t, 2);
        imagefilledrectangle($this->im, $pxx, px($y1), $pxx + $t - 1, px($y2) - 1, $this->c[$color]);
    }

    public function box(float $x, float $y, float $w, float $h, int $t = 2, string $color = 'ink'): void
    {
        $this->hline($x, $x + $w, $y, $t, $color);
        $this->hline($x, $x + $w, $y + $h, $t, $color);
        $this->vline($x, $y - $t / 2 / DPI * 25.4, $y + $h + $t / 2 / DPI * 25.4, $t, $color);
        $this->vline($x + $w, $y - $t / 2 / DPI * 25.4, $y + $h + $t / 2 / DPI * 25.4, $t, $color);
    }

    public function dashedBox(float $x, float $y, float $w, float $h): void
    {
        $this->dashed($x, $x + $w, $y, true);
        $this->dashed($x, $x + $w, $y + $h, true);
        $this->dashed($y, $y + $h, $x, false);
        $this->dashed($y, $y + $h, $x + $w, false);
    }

    /** Dashes 2 mm on, 1.2 mm off, along x (horizontal) or y. */
    public function dashed(float $from, float $to, float $at, bool $horizontal, string $color = 'rule'): void
    {
        for ($p = $from; $p < $to; $p += 3.2) {
            $end = min($p + 2, $to);
            $horizontal ? $this->hline($p, $end, $at, 2, $color) : $this->vline($at, $p, $end, 2, $color);
        }
    }

    /** The dotted line a value is written on. */
    public function dotted(float $x1, float $x2, float $y): void
    {
        $py = px($y);
        for ($p = px($x1); $p < px($x2); $p += 6) {
            imagefilledrectangle($this->im, $p, $py - 1, $p + 1, $py, $this->c['rule']);
        }
    }

    public function width(string $text, float $pt, string $font): float
    {
        $bb = imagettfbbox(gdSize($pt), 0, $font, $text);

        return ($bb[2] - $bb[0]) / DPI * 25.4;
    }

    /** Text vertically centred in the band y..y+h, aligned in x..x+w. */
    public function text(string $text, float $x, float $y, float $w, float $h, float $pt, string $font = SANS, string $align = 'left', string $color = 'ink'): float
    {
        $tw = $this->width($text, $pt, $font);
        $capH = -imagettfbbox(gdSize($pt), 0, $font, 'H')[7] / DPI * 25.4;
        $left = match ($align) {
            'center' => $x + ($w - $tw) / 2,
            'right' => $x + $w - $tw,
            default => $x,
        };
        $baseline = $y + $h / 2 + $capH / 2;
        imagettftext($this->im, gdSize($pt), 0, px($left), px($baseline), $this->c[$color], $font, $text);

        return $left + $tw;
    }

    /** Capitals spread out by $gap mm between letters, centred in x..x+w. */
    public function spaced(string $text, float $x, float $y, float $w, float $h, float $pt, float $gap, string $font = SANS_BOLD, string $color = 'ink'): void
    {
        $chars = mb_str_split($text);
        $widths = array_map(fn ($c) => $c === ' ' ? $this->width('n', $pt, $font) : $this->width($c, $pt, $font), $chars);
        $left = $x + ($w - array_sum($widths) - $gap * (count($chars) - 1)) / 2;
        foreach ($chars as $i => $c) {
            if ($c !== ' ') {
                $this->text($c, $left, $y, 0, $h, $pt, $font, 'left', $color);
            }
            $left += $widths[$i] + $gap;
        }
    }

    public function save(string $path): void
    {
        // 150 dpi in the file too, so a print dialog sizes it as A4.
        imageresolution($this->im, DPI, DPI);
        imagepng($this->im, $path, 9);
    }
}

/** Collects one sample's field placements. */
final class Fields
{
    /** @var list<array<string, mixed>> */
    public array $list = [];

    private int $n = 0;

    public function __construct(private string $prefix) {}

    /**
     * $page is the page as people count it (1 = the first); it is stored
     * 0-based, as ReportLayoutService keeps pages.
     *
     * @param  array<string, mixed>  $options
     */
    public function add(string $key, int $page, float $x, float $y, float $w, float $h, float $size = 10, string $align = 'left', bool $bold = false, ?int $exam = null, array $options = []): void
    {
        $this->list[] = [
            'id' => $this->prefix.'-'.(++$this->n),
            'key' => $key,
            'page' => $page - 1,
            'x' => round($x, 1),
            'y' => round($y, 1),
            'w' => round($w, 1),
            'h' => round($h, 1),
            'size' => $size,
            'align' => $align,
            'bold' => $bold,
            'exam' => $exam,
            'options' => $options,
        ];
    }
}

// ---- shared pieces ------------------------------------------------------------

/** A label, then a dotted line to $x2 with the value's box on it (8 mm row). */
function lineField(Sheet $s, Fields $f, int $page, string $label, string $key, float $x, float $x2, float $y, array $options = [], float $size = 11, bool $bold = false, string $align = 'left'): void
{
    $end = $s->text($label, $x, $y + 1.8, 0, 5.2, 9, SANS, 'left', 'grey');
    $s->dotted($end + 1.5, $x2, $y + 7);
    $f->add($key, $page, $end + 2, $y + 1, $x2 - $end - 2.5, 5.8, $size, $align, $bold, null, $options);
}

/** A shaded heading band. */
function band(Sheet $s, string $title, float $x, float $y, float $w, float $h = 7): void
{
    $s->fill($x, $y, $w, $h, 'band');
    $s->box($x, $y, $w, $h, 2);
    $s->text($title, $x + 2.5, $y, $w - 5, $h, 8.5, SANS_BOLD);
}

/**
 * A ruled table: a shaded header row, then a hairline per row. The columns are
 * the printer's (their headings print with the values), so no column rulings.
 */
function rows(Sheet $s, float $x, float $y, float $w, int $rows, float $rh): float
{
    $s->fill($x, $y, $w, $rh, 'tint');
    for ($i = 1; $i < $rows; $i++) {
        $s->hline($x, $x + $w, $y + $i * $rh, $i === 1 ? 2 : 1, $i === 1 ? 'ink' : 'faint');
    }
    $s->box($x, $y, $w, $rows * $rh, 2);

    return $y + $rows * $rh;
}

function photo(Sheet $s, Fields $f, int $page, float $x, float $y, float $w = 30, float $h = 36): void
{
    $s->box($x, $y, $w, $h, 1, 'rule');
    $s->text('Photograph', $x, $y, $w, $h, 7.5, SANS, 'center', 'rule');
    $f->add('student.photo', $page, $x + 0.5, $y + 0.5, $w - 1, $h - 1);
}

function signature(Sheet $s, string $who, float $x, float $w, float $y): void
{
    $s->hline($x, $x + $w, $y, 1, 'ink');
    $s->text($who, $x, $y + 1, $w, 5, 8.5, SANS, 'center', 'grey');
}

/**
 * The card's title and its session, centred over x..x+w: the title spaced
 * out, a short rule under it, then "Academic session" and its value.
 */
function title(Sheet $s, Fields $f, string $title, float $x, float $w, float $y, ?string $sub = null): float
{
    $s->spaced($title, $x, $y, $w, 8, 15, 1.1);
    $s->hline($x + $w / 2 - 14, $x + $w / 2 + 14, $y + 10, 2);
    $y += 12;
    if ($sub !== null) {
        $s->text($sub, $x, $y, $w, 5, 8.5, SANS, 'center', 'grey');
        $y += 5.5;
    }
    // Label and value centred together as one line.
    $label = 'Academic session';
    $lw = $s->width($label, 9, SANS);
    $start = $x + ($w - ($lw + 2 + 36)) / 2;
    lineField($s, $f, 1, $label, 'card.session', $start, $start + $lw + 2 + 36, $y, [], 11, true, 'center');

    return $y + 8;
}

/** A row of labelled cells, each value centred under its label. */
function cells(Sheet $s, Fields $f, int $page, float $x, float $y, float $w, float $h, array $cells): void
{
    $cw = $w / count($cells);
    foreach (array_values($cells) as $i => [$label, $key]) {
        $cx = $x + $i * $cw;
        if ($i > 0) {
            $s->vline($cx, $y, $y + $h, 1, 'rule');
        }
        $s->text($label, $cx + 1.5, $y + 1, $cw - 3, 4.5, 7.5, SANS, 'center', 'grey');
        $f->add($key, $page, $cx + 1.5, $y + $h - 7.5, $cw - 3, 6.5, 11, 'center');
    }
    $s->box($x, $y, $w, $h, 2);
}

$out = __DIR__;
$samples = [];

// =============================================================================
// 1. Pre-primary: Nursery, Lower KG, Upper KG - A4 portrait, one page.
// =============================================================================
$s = new Sheet(210, 297);
$f = new Fields('pp');
// The top 32 mm is the school's letterhead; the card's frame starts under it.
$s->box(7, 33, 196, 257, 3);
$s->box(8.8, 34.8, 192.4, 253.4, 1, 'rule');

title($s, $f, 'PROGRESS REPORT', 14, 182, 38, 'Nursery  ·  Lower KG  ·  Upper KG');

photo($s, $f, 1, 166, 68);
lineField($s, $f, 1, 'Name of the child', 'student.name', 14, 160, 68, [], 12, true);
lineField($s, $f, 1, 'Class & section', 'student.class_section', 14, 84, 76);
lineField($s, $f, 1, 'Roll no', 'student.roll', 90, 160, 76);
lineField($s, $f, 1, 'Admission no', 'student.admission_no', 14, 84, 84);
lineField($s, $f, 1, 'Date of birth', 'student.dob', 90, 160, 84, ['format' => 'd/m/Y']);
lineField($s, $f, 1, 'Father’s name', 'student.father', 14, 160, 92);
lineField($s, $f, 1, 'Mother’s name', 'student.mother', 14, 160, 100);

foreach ([1 => [14, 'TERM I  ·  GRADES'], 2 => [107, 'TERM II  ·  GRADES']] as $slot => [$x, $title]) {
    band($s, $title, $x, 112, 89);
    rows($s, $x, 119, 89, 15, 6.5);
    $f->add('exam.coscholastic', 1, $x, 119, 89, 15 * 6.5, 9.5, 'center', false, $slot,
        ['columns' => ['subject', 'grade'], 'row_height' => 6.5, 'header' => true]);
}

band($s, 'ATTENDANCE & HEALTH', 14, 222, 182, 6);
cells($s, $f, 1, 14, 228, 182, 13, [
    ['Attendance (present / days)', 'student.attendance'],
    ['Height (cm)', 'student.height'],
    ['Weight (kg)', 'student.weight'],
    ['Blood group', 'student.blood_group'],
]);

band($s, 'CLASS TEACHER’S REMARK', 14, 245, 182, 6);
$s->box(14, 251, 182, 14, 2);
$f->add('card.remark', 1, 16, 252, 178, 12, 10);

lineField($s, $f, 1, 'Promoted to', 'card.promoted_to', 14, 72, 267, [], 11, true);
lineField($s, $f, 1, 'Result date', 'card.result_date', 76, 132, 267, ['format' => 'd/m/Y']);
lineField($s, $f, 1, 'School reopens on', 'card.reopen_date', 136, 196, 267, ['format' => 'd/m/Y']);

signature($s, 'Class Teacher', 16, 50, 283);
signature($s, 'Parent / Guardian', 80, 50, 283);
signature($s, 'Principal', 144, 50, 283);

$s->save($out.'/pre-primary-1.png');
$samples['pre-primary'] = [
    'name' => 'Pre-primary (Nursery – Upper KG)',
    'classes' => ['NUR', 'LKG', 'UKG'],
    'paper' => 'A4',
    'orientation' => 'portrait',
    'pages' => ['pre-primary-1.png'],
    // The blank top band: the school's letterhead prints here.
    'letterhead_mm' => 32.0,
    'fields' => $f->list,
];

// =============================================================================
// 2. Classes I - VIII: the folded card - A4 landscape, two pages printed back
//    to back and folded down the middle to A5.
//    Page 1 (outside): back cover on the left, front cover on the right.
//    Page 2 (inside):  Term I on the left, Term II on the right.
// =============================================================================
$f = new Fields('pm');
$L = 14;              // left panel x
$R = 156.5;           // right panel x
$PW = 126.5;          // panel width

$frame = function (Sheet $s): void {
    $s->box(7, 7, 283, 196, 3);
    $s->box(8.8, 8.8, 279.4, 192.4, 1, 'rule');
    $s->dashed(8.8, 20, 148.5, false, 'faint');   // fold marks
    $s->dashed(190, 201.2, 148.5, false, 'faint');
};

// ---- page 1: outside --------------------------------------------------------
$s = new Sheet(297, 210);
$frame($s);

// back cover (left)
band($s, 'ATTENDANCE & HEALTH', $L, 16, $PW);
cells($s, $f, 1, $L, 23, $PW, 14, [
    ['Attendance', 'student.attendance'],
    ['Height (cm)', 'student.height'],
    ['Weight (kg)', 'student.weight'],
    ['Blood group', 'student.blood_group'],
]);

band($s, 'CLASS TEACHER’S REMARK', $L, 45, $PW);
$s->box($L, 52, $PW, 26, 2);
$f->add('card.remark', 1, $L + 2, 53, $PW - 4, 24, 10);

band($s, 'PARENT’S SIGNATURE', $L, 86, $PW);
$s->box($L, 93, $PW, 22, 2);
$s->vline($L + $PW / 2, 93, 115, 1, 'rule');
$s->text('Term I', $L + 2, 94, 40, 5, 7.5, SANS, 'left', 'grey');
$s->text('Term II', $L + $PW / 2 + 2, 94, 40, 5, 7.5, SANS, 'left', 'grey');

band($s, 'NOTE FOR PARENTS', $L, 123, $PW);
$s->box($L, 130, $PW, 60, 2);
foreach ([
    'Please go through this report with your child.',
    'Sign it and return it to the class teacher',
    'within three days of receiving it.',
] as $i => $line) {
    $s->text($line, $L + 3, 133 + $i * 6, $PW - 6, 5, 9, SANS, 'left', 'grey');
}

// front cover (right)
// The school's letterhead across the front cover, fitted in its box.
$f->add('card.letterhead', 1, $R, 13, $PW, 26);
$s->hline($R, $R + $PW, 41, 2);
title($s, $f, 'REPORT CARD', $R, $PW, 44);

photo($s, $f, 1, $R + ($PW - 30) / 2, 66);
lineField($s, $f, 1, 'Name of student', 'student.name', $R, $R + $PW, 108, [], 12, true);
lineField($s, $f, 1, 'Class & section', 'student.class_section', $R, $R + 70, 117);
lineField($s, $f, 1, 'Roll no', 'student.roll', $R + 74, $R + $PW, 117);
lineField($s, $f, 1, 'Admission no', 'student.admission_no', $R, $R + 70, 126);
lineField($s, $f, 1, 'Date of birth', 'student.dob', $R + 74, $R + $PW, 126, ['format' => 'd-m-Y']);
lineField($s, $f, 1, 'Father’s name', 'student.father', $R, $R + $PW, 135);
lineField($s, $f, 1, 'Mother’s name', 'student.mother', $R, $R + $PW, 144);
lineField($s, $f, 1, 'PEN', 'student.pen', $R, $R + 60, 153);
lineField($s, $f, 1, 'APAAR ID', 'student.apaar_id', $R + 64, $R + $PW, 153);
lineField($s, $f, 1, 'House', 'student.house', $R, $R + 60, 162);
$s->save($out.'/primary-middle-1.png');

// ---- page 2: inside -----------------------------------------------------------
$s = new Sheet(297, 210);
$frame($s);

foreach ([1 => [$L, 'TERM I'], 2 => [$R, 'TERM II']] as $slot => [$x, $term]) {
    band($s, $term.'  ·  PART I  ·  SCHOLASTIC AREAS', $x, 15, $PW);
    rows($s, $x, 22, $PW, 11, 6.5);
    $f->add('exam.marks', 2, $x, 22, $PW, 11 * 6.5, 9, 'center', false, $slot,
        ['columns' => ['subject', 'parts', 'total', 'grade'], 'row_height' => 6.5, 'header' => true]);

    band($s, $term.'  ·  PART II  ·  CO-SCHOLASTIC AREAS', $x, 99, $PW);
    rows($s, $x, 106, $PW, 6, 6.5);
    $f->add('exam.coscholastic', 2, $x, 106, $PW, 6 * 6.5, 9, 'center', false, $slot,
        ['columns' => ['subject', 'grade'], 'row_height' => 6.5, 'header' => true]);
}

lineField($s, $f, 2, 'Result date', 'card.result_date', $L, $L + $PW, 150, ['format' => 'd-m-Y']);
lineField($s, $f, 2, 'Promoted to', 'card.promoted_to', $L, $L + $PW, 159, [], 11, true);
lineField($s, $f, 2, 'School reopens on', 'card.reopen_date', $R, $R + $PW, 150, ['format' => 'd-m-Y']);

signature($s, 'Class Teacher', $L + 30, 66, 188);
signature($s, 'Principal', $R + 30, 66, 188);
$s->save($out.'/primary-middle-2.png');

$samples['primary-middle'] = [
    'name' => 'Classes I – VIII',
    'classes' => ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII'],
    'paper' => 'A4',
    'orientation' => 'landscape',
    'pages' => ['primary-middle-1.png', 'primary-middle-2.png'],
    'fields' => $f->list,
];

// =============================================================================
// 3. Classes IX - XII: A4 portrait on the school's letterhead - the top 35 mm
//    stays blank for the printed heading.
// =============================================================================
$s = new Sheet(210, 297);
$f = new Fields('sr');
$X = 14;
$W = 182;

title($s, $f, 'REPORT CARD', $X, $W, 37);

// The photo beside the particulars, the same height, never over them.
photo($s, $f, 1, 168, 60, 28, 32);

// Particulars: label | value | label | value, 8 mm rows.
$grid = [
    [['Student name', 'student.name', [], true], ['Roll no', 'student.roll', [], false]],
    [['Father’s name', 'student.father', [], false], ['Admission no', 'student.admission_no', [], false]],
    [['Mother’s name', 'student.mother', [], false], ['Date of birth', 'student.dob', ['format' => 'd/m/Y'], false]],
    [['Class & section', 'student.class_section', [], false], ['Attendance', 'student.attendance', [], false]],
];
$gy = 60;
$cols = [[$X, 27, 49], [$X + 76, 26, 48]];   // [x, label w, value w]
$gw = 150;
foreach ($grid as $r => $pair) {
    $y = $gy + $r * 8;
    foreach ($pair as $i => [$label, $key, $options, $bold]) {
        [$cx, $lw, $vw] = $cols[$i];
        $s->fill($cx, $y, $lw, 8, 'tint');
        $s->text($label, $cx + 2, $y, $lw - 3, 8, 8, SANS, 'left', 'grey');
        $s->vline($cx + $lw, $y, $y + 8, 1, 'rule');
        $f->add($key, 1, $cx + $lw + 1.5, $y + 1, $vw - 3, 6, 10, 'left', $bold, null, $options);
        if ($i > 0) {
            $s->vline($cx, $y, $y + 8, 2);
        }
    }
    if ($r > 0) {
        $s->hline($X, $X + $gw, $y, 1, 'rule');
    }
}
$s->box($X, $gy, $gw, 32, 2);

// The marks of the first exam picked.
band($s, 'SCHOLASTIC AREAS', $X, 97, $W, 6);
rows($s, $X, 103, $W, 10, 6);
$f->add('exam.marks', 1, $X, 103, $W, 60, 9, 'center', false, 1,
    ['columns' => ['subject', 'parts', 'total', 'grade'], 'row_height' => 6, 'header' => true]);

band($s, 'CO-SCHOLASTIC AREAS', $X, 167, 88, 6);
rows($s, $X, 173, 88, 4, 6);
$f->add('exam.coscholastic', 1, $X, 173, 88, 24, 9, 'center', false, 1,
    ['columns' => ['subject', 'grade'], 'row_height' => 6, 'header' => true]);

band($s, 'RESULT', 108, 167, 88, 6);
foreach ([['Total', 'result.grand_total'], ['Percentage', 'result.percent'], ['Division', 'result.division'], ['Rank', 'result.rank']] as $i => [$label, $key]) {
    $y = 173 + $i * 6;
    $s->fill(108, $y, 40, 6, 'tint');
    $s->text($label, 110, $y, 36, 6, 8.5, SANS, 'left', 'grey');
    if ($i > 0) {
        $s->hline(108, 196, $y, 1, 'rule');
    }
    $f->add($key, 1, 150, $y + 0.5, 44, 5, 10, 'left', true);
}
$s->vline(148, 173, 197, 1, 'rule');
$s->box(108, 173, 88, 24, 2);

// XI - XII: theory and practical, every exam printed added up.
band($s, 'THEORY AND PRACTICAL  ·  ALL EXAMS ADDED  (XI – XII)', $X, 201, $W, 6);
rows($s, $X, 207, $W, 8, 6);
$f->add('result.combined', 1, $X, 207, $W, 48, 9, 'center', false, null,
    ['columns' => ['subject', 'theory', 'practical', 'total', 'grade'], 'row_height' => 6, 'header' => true]);

$s->text('Remark', $X, 257, 30, 5, 8.5, SANS_BOLD);
$s->box($X, 262, $W, 9, 2);
$f->add('card.remark', 1, $X + 2, 262.5, $W - 4, 8, 9.5);

lineField($s, $f, 1, 'Result date', 'card.result_date', $X, 76, 272, ['format' => 'long'], 10);
lineField($s, $f, 1, 'Promoted to', 'card.promoted_to', 80, 132, 272, [], 10, true);
lineField($s, $f, 1, 'Reopens on', 'card.reopen_date', 136, 196, 272, ['format' => 'long'], 10);

signature($s, 'Signature of Class Teacher', 16, 58, 286);
signature($s, 'Signature of Principal', 136, 58, 286);
$s->save($out.'/senior-1.png');

$samples['senior'] = [
    'name' => 'Classes IX – XII',
    'classes' => ['IX', 'X', 'XI', 'XII'],
    'paper' => 'A4',
    'orientation' => 'portrait',
    'pages' => ['senior-1.png'],
    // The blank top band: the school's letterhead prints here (Report layouts).
    'letterhead_mm' => 35.0,
    'fields' => $f->list,
];

// ---- write the data file -----------------------------------------------------------
function export(mixed $v): string
{
    if (is_array($v)) {
        if ($v === []) {
            return '[]';
        }
        $list = array_is_list($v);
        $parts = [];
        foreach ($v as $k => $item) {
            $parts[] = ($list ? '' : var_export($k, true).' => ').export($item);
        }

        return '['.implode(', ', $parts).']';
    }
    if (is_float($v)) {
        return floor($v) == $v ? number_format($v, 1, '.', '') : (string) $v;
    }

    return $v === null ? 'null' : var_export($v, true);
}

$php = "<?php\n\n"
    ."/*\n"
    ."| The built-in report card samples a school can start a layout from\n"
    ."| (ReportLayoutService::samples() / installSample()). GENERATED by\n"
    ."| database/data/report-layouts/generate.php together with the page pictures\n"
    ."| beside it - change the generator and run it again, not this file.\n"
    ."|\n"
    ."| key => [name, classes (class codes), paper, orientation, pages (files in\n"
    ."| database/data/report-layouts/), letterhead_mm (the blank room at the top\n"
    ."| of page 1 the school's letterhead prints in, if any), fields (App\\Support\\Exams\\LayoutFields\n"
    ."| placements: mm from the page's top left, page 0-based, size in pt)]\n"
    ."*/\n\n"
    ."return [\n";
foreach ($samples as $key => $sample) {
    $php .= '    '.var_export($key, true)." => [\n";
    foreach (['name', 'classes', 'paper', 'orientation', 'pages'] as $k) {
        $php .= "        '{$k}' => ".export($sample[$k]).",\n";
    }
    if (isset($sample['letterhead_mm'])) {
        $php .= "        'letterhead_mm' => ".export($sample['letterhead_mm']).",\n";
    }
    $php .= "        'fields' => [\n";
    foreach ($sample['fields'] as $field) {
        $php .= '            '.export($field).",\n";
    }
    $php .= "        ],\n    ],\n";
}
$php .= "];\n";
file_put_contents(dirname(__DIR__).'/report-layouts.php', $php);

foreach ($samples as $key => $sample) {
    echo $key.': '.count($sample['pages']).' page(s), '.count($sample['fields'])." fields\n";
}
