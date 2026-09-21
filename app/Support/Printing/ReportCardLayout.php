<?php

namespace App\Support\Printing;

/**
 * What a report card design can say (M12-06): the blocks, what each block's
 * settings may be, and the page around them.
 *
 * These are the renderer's capabilities, not the school's vocabulary - a new
 * block needs a new partial in resources/views/pdf/report-card/ - so they are
 * code, like the queue tiers or the result statuses.
 *
 * normalise() is the one gate a design passes through, both when it is saved
 * and when it is printed: unknown blocks and options are dropped, missing
 * blocks are added switched off, numbers are kept in range. So a design saved
 * by an older version still prints, and nothing typed into the designer can
 * reach the PDF as anything but a known setting.
 *
 * default() is the card as it was printed before designs existed: the same
 * blocks, in the same order, with the same columns. A result with no design
 * prints that.
 */
final class ReportCardLayout
{
    public const BLOCKS = ['letterhead', 'title', 'student', 'marks', 'coscholastic', 'summary', 'remark', 'signatures', 'note'];

    public const STUDENT_FIELDS = ['name', 'admission_no', 'class', 'roll', 'father', 'mother', 'dob', 'attendance', 'gender', 'house', 'address'];

    public const MARK_COLUMNS = ['exams', 'total', 'grade', 'result', 'remark'];

    public const COSCHOLASTIC_COLUMNS = ['grade', 'remark'];

    public const SUMMARY_ITEMS = ['total', 'percent', 'grade', 'rank', 'section_rank', 'attendance', 'result'];

    public const FONTS = ['small' => 9, 'normal' => 10, 'large' => 11];

    public const PAPERS = ['a4', 'letter'];

    public const ORIENTATIONS = ['portrait', 'landscape'];

    public const MAX_SIGNATURES = 4;

    public const DEFAULT_ACCENT = '#8a4b1f';

    /** @return array<string, string> block => what the designer calls it */
    public static function blockLabels(): array
    {
        return [
            'letterhead' => __('Letterhead'),
            'title' => __('Title'),
            'student' => __('Student details'),
            'marks' => __('Marks'),
            'coscholastic' => __('Co-scholastic grades'),
            'summary' => __('Result summary'),
            'remark' => __('Class teacher’s remark'),
            'signatures' => __('Signatures'),
            'note' => __('Note at the foot'),
        ];
    }

    /** @return array<string, string> */
    public static function studentFieldLabels(): array
    {
        return [
            'name' => __('Student'),
            'admission_no' => __('Admission no.'),
            'class' => __('Class'),
            'roll' => __('Roll no.'),
            'father' => __('Father'),
            'mother' => __('Mother'),
            'dob' => __('Date of birth'),
            'attendance' => __('Attendance'),
            'gender' => __('Gender'),
            'house' => __('House'),
            'address' => __('Address'),
        ];
    }

    /** @return array<string, string> */
    public static function markColumnLabels(): array
    {
        return [
            'exams' => __('Marks in each exam'),
            'total' => __('Total of the exams'),
            'grade' => __('Grade'),
            'result' => __('Passed or not'),
            'remark' => __('Grade remark'),
        ];
    }

    /** @return array<string, string> */
    public static function coscholasticColumnLabels(): array
    {
        return ['grade' => __('Grade'), 'remark' => __('Remark')];
    }

    /** @return array<string, string> */
    public static function summaryItemLabels(): array
    {
        return [
            'total' => __('Total'),
            'percent' => __('Percentage'),
            'grade' => __('Grade'),
            'rank' => __('Rank'),
            'section_rank' => __('Section rank'),
            'attendance' => __('Attendance'),
            'result' => __('Result'),
        ];
    }

    /** @return array<string, string> */
    public static function fontLabels(): array
    {
        return ['small' => __('Small'), 'normal' => __('Normal'), 'large' => __('Large')];
    }

    /** @return array<string, string> */
    public static function paperLabels(): array
    {
        return ['a4' => __('A4'), 'letter' => __('Letter')];
    }

    /** @return array<string, string> */
    public static function orientationLabels(): array
    {
        return ['portrait' => __('Portrait'), 'landscape' => __('Landscape')];
    }

    /**
     * The card as it was printed before designs existed.
     *
     * @return array{layout: list<array<string, mixed>>, settings: array<string, mixed>}
     */
    public static function default(): array
    {
        return [
            'layout' => [
                ['type' => 'letterhead', 'on' => true],
                ['type' => 'title', 'on' => true, 'text' => '', 'session' => true],
                ['type' => 'student', 'on' => true, 'title' => '', 'photo' => false,
                    'fields' => ['name', 'admission_no', 'class', 'roll', 'father', 'mother', 'dob', 'attendance']],
                ['type' => 'marks', 'on' => true, 'title' => '', 'out_of' => true, 'columns' => ['exams', 'total', 'grade']],
                ['type' => 'coscholastic', 'on' => true, 'title' => '', 'columns' => ['grade', 'remark']],
                ['type' => 'summary', 'on' => true, 'items' => ['total', 'percent', 'grade', 'rank', 'result']],
                ['type' => 'remark', 'on' => true, 'title' => ''],
                ['type' => 'signatures', 'on' => true, 'slots' => [
                    ['label' => __('Class teacher'), 'name' => '', 'principal' => false, 'image' => null],
                    ['label' => __('Principal'), 'name' => '', 'principal' => true, 'image' => null],
                ]],
                ['type' => 'note', 'on' => true, 'text' => ''],
            ],
            'settings' => [
                'accent' => self::DEFAULT_ACCENT,
                'font' => 'normal',
                'paper' => 'a4',
                'orientation' => 'portrait',
                'watermark' => '',
            ],
        ];
    }

    /**
     * A design as the renderer may print it: known blocks and settings only,
     * every block once, in the order given.
     *
     * @param  array<int, mixed>|null  $layout
     * @param  array<string, mixed>|null  $settings
     * @return array{layout: list<array<string, mixed>>, settings: array<string, mixed>}
     */
    public static function normalise(?array $layout, ?array $settings): array
    {
        $defaults = collect(self::default()['layout'])->keyBy('type');
        $clean = [];

        foreach ((array) $layout as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;

            if (! in_array($type, self::BLOCKS, true) || isset($clean[$type])) {
                continue;
            }

            $clean[$type] = self::block($type, $block, $defaults[$type]);
        }

        // A block the design does not mention is there, switched off, at the
        // end - so the designer can always turn it on.
        foreach (self::BLOCKS as $type) {
            if (! isset($clean[$type])) {
                $clean[$type] = ['on' => false] + $defaults[$type];
            }
        }

        return [
            'layout' => array_values($clean),
            'settings' => self::settings($settings),
        ];
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $default
     * @return array<string, mixed>
     */
    private static function block(string $type, array $block, array $default): array
    {
        $out = ['type' => $type, 'on' => (bool) ($block['on'] ?? false)];
        $text = fn (string $key, int $max) => mb_substr(trim((string) ($block[$key] ?? $default[$key] ?? '')), 0, $max);
        $pick = fn (string $key, array $allowed) => array_values(array_unique(array_filter(
            (array) ($block[$key] ?? $default[$key] ?? []),
            fn ($v) => is_string($v) && in_array($v, $allowed, true),
        )));

        return $out + match ($type) {
            'letterhead' => [],
            'title' => ['text' => $text('text', 120), 'session' => (bool) ($block['session'] ?? true)],
            'student' => [
                'title' => $text('title', 60),
                'photo' => (bool) ($block['photo'] ?? false),
                'fields' => $pick('fields', self::STUDENT_FIELDS),
            ],
            'marks' => [
                'title' => $text('title', 60),
                'out_of' => (bool) ($block['out_of'] ?? true),
                'columns' => $pick('columns', self::MARK_COLUMNS),
            ],
            'coscholastic' => ['title' => $text('title', 60), 'columns' => $pick('columns', self::COSCHOLASTIC_COLUMNS)],
            'summary' => ['items' => $pick('items', self::SUMMARY_ITEMS)],
            'remark' => ['title' => $text('title', 60)],
            'signatures' => ['slots' => self::slots($block['slots'] ?? [])],
            'note' => ['text' => $text('text', 300)],
        };
    }

    /**
     * One to four people who sign, each with the words under the line, a name
     * if the school wants one printed, and a scanned signature if it has one.
     *
     * @return list<array{label: string, name: string, principal: bool, image: ?string}>
     */
    private static function slots(mixed $slots): array
    {
        $out = [];

        foreach (array_slice(array_values((array) $slots), 0, self::MAX_SIGNATURES) as $slot) {
            if (! is_array($slot)) {
                continue;
            }

            $image = $slot['image'] ?? null;

            $out[] = [
                'label' => mb_substr(trim((string) ($slot['label'] ?? '')), 0, 40),
                'name' => mb_substr(trim((string) ($slot['name'] ?? '')), 0, 60),
                'principal' => (bool) ($slot['principal'] ?? false),
                // Only a file this application stored: see ReportCardTemplateService::storeSignature().
                'image' => is_string($image) && preg_match('#^report-cards/signatures/[A-Za-z0-9/_-]+\.png$#', $image) ? $image : null,
            ];
        }

        return $out === [] ? [['label' => __('Principal'), 'name' => '', 'principal' => true, 'image' => null]] : $out;
    }

    /**
     * @param  array<string, mixed>|null  $settings
     * @return array{accent: string, font: string, paper: string, orientation: string, watermark: string}
     */
    private static function settings(?array $settings): array
    {
        $s = (array) $settings;
        $accent = (string) ($s['accent'] ?? '');

        return [
            'accent' => preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? strtolower($accent) : self::DEFAULT_ACCENT,
            'font' => array_key_exists($s['font'] ?? '', self::FONTS) ? $s['font'] : 'normal',
            'paper' => in_array($s['paper'] ?? '', self::PAPERS, true) ? $s['paper'] : 'a4',
            'orientation' => in_array($s['orientation'] ?? '', self::ORIENTATIONS, true) ? $s['orientation'] : 'portrait',
            'watermark' => mb_substr(trim((string) ($s['watermark'] ?? '')), 0, 40),
        ];
    }
}
