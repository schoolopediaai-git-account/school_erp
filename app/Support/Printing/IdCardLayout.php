<?php

namespace App\Support\Printing;

use App\Models\IdCardSetting;

/**
 * What an identity card can print (M14-05). A card is single-sided, portrait,
 * 54 × 85.6 mm - the size of every card printer and card holder - with the
 * school at the top, the photograph, the name, a few details and the
 * signature at the foot.
 *
 * The details are the renderer's to know, so they are code; which of them a
 * school prints, and in what order, is its setting. normalise() is the gate on
 * the way in and the way out.
 */
final class IdCardLayout
{
    /** mm - ISO/IEC 7810 ID-1, portrait. */
    public const WIDTH_MM = 54;

    public const HEIGHT_MM = 85.6;

    /**
     * A card has room for this many detail lines under the name, at a size
     * that reads at arm's length. The class (students) or the designation
     * (staff) prints under the name instead of as a line, so it does not count.
     */
    public const MAX_LINES = 6;

    /** The detail that prints under the name, not as a line. */
    public const SUBTITLE = [IdCardSetting::STUDENT => 'class', IdCardSetting::STAFF => 'designation'];

    /**
     * The barcode is an element like a detail: switched on and moved up or
     * down the same way. It is a Code 128 of the admission number (students)
     * or the employee code (staff) - the library card (LIBRARY_PLAN.md §6) -
     * and takes the room of BARCODE_LINES lines, so it stays tall enough
     * for a hand scanner.
     */
    public const BARCODE = 'barcode';

    public const BARCODE_LINES = 2;

    /** mm across the card the barcode may use - the card less its 3 mm margins. */
    public const BARCODE_MAX_MM = 48;

    /** mm a bar module is printed at, at most: wider reads no better and needs more room. */
    public const BARCODE_MODULE_MM = 0.33;

    public const STUDENT_FIELDS = ['class', 'roll', 'admission_no', 'dob', 'blood_group', 'father', 'mother', 'phone', 'address', 'house', self::BARCODE];

    public const STAFF_FIELDS = ['designation', 'department', 'employee_code', 'dob', 'blood_group', 'phone', 'emergency', 'joined_on', 'address', self::BARCODE];

    public const DEFAULT_ACCENT = '#8a4b1f';

    /** Text sizes a school can choose, in points. */
    // 9 pt is the largest where a date still fits beside its label.
    public const DETAIL_SIZES = [6.5, 7.0, 7.5, 8.0, 8.5, 9.0];

    public const NAME_SIZES = [8.5, 9.5, 10.5, 11.5];

    public const DEFAULT_DETAIL_SIZE = 7.0;

    public const DEFAULT_NAME_SIZE = 9.5;

    /** mm the detail lines have between the name and the signature. */
    private const DETAILS_BAND_MM = 20.4;

    /** A detail line's height for a text size: 7 pt is 3.4 mm. */
    public static function lineHeight(float $size): float
    {
        return round($size * 3.4 / 7, 2);
    }

    /** How many detail lines fit at a text size - six at 7 pt, four at 9. */
    public static function linesAt(float $size): int
    {
        return min(self::MAX_LINES, (int) floor(self::DETAILS_BAND_MM / self::lineHeight($size) + 0.001));
    }

    /** The label column grows with the text, so "Admission no." stays on its line. */
    public static function labelWidth(float $size): float
    {
        return round(18.5 * $size / 7, 1);
    }

    /**
     * Characters of a value that fit beside the label - a bold character is
     * about a fifth of the size wide - less one for the ellipsis. Too long a
     * value would wrap under its line and vanish; cut short, it shows.
     */
    public static function valueChars(float $size): int
    {
        return (int) floor((48 - self::labelWidth($size)) / ($size * 0.2)) - 1;
    }

    /** @return array<string, string> size => what the designer says about it */
    public static function detailSizeLabels(): array
    {
        return collect(self::DETAIL_SIZES)->mapWithKeys(fn ($s) => [
            self::sizeKey($s) => trans_choice('{1}:size pt — 1 line|[2,*]:size pt — :n lines', self::linesAt($s), ['size' => self::sizeKey($s), 'n' => self::linesAt($s)]),
        ])->all();
    }

    /** @return array<string, string> */
    public static function nameSizeLabels(): array
    {
        return collect(self::NAME_SIZES)->mapWithKeys(fn ($s) => [self::sizeKey($s) => __(':size pt', ['size' => self::sizeKey($s)])])->all();
    }

    /** A size as a form value: "7", "7.5". */
    public static function sizeKey(float $size): string
    {
        return rtrim(rtrim(number_format($size, 1, '.', ''), '0'), '.');
    }

    public static function subtitle(string $type): string
    {
        return self::SUBTITLE[$type === IdCardSetting::STAFF ? IdCardSetting::STAFF : IdCardSetting::STUDENT];
    }

    /** The lines a field takes: none for the one under the name, two for the barcode. */
    public static function weight(string $type, string $field): int
    {
        return match (true) {
            $field === self::subtitle($type) => 0,
            $field === self::BARCODE => self::BARCODE_LINES,
            default => 1,
        };
    }

    /** How many lines these fields take under the name. @param list<string> $fields */
    public static function lineCount(string $type, array $fields): int
    {
        return array_sum(array_map(fn (string $f) => self::weight($type, $f), $fields));
    }

    /** The barcode's height on the card, mm: the room of its lines at the chosen size. */
    public static function barcodeHeight(float $size): float
    {
        return round(self::BARCODE_LINES * self::lineHeight($size), 2);
    }

    /** @return list<string> */
    public static function fields(string $type): array
    {
        return $type === IdCardSetting::STAFF ? self::STAFF_FIELDS : self::STUDENT_FIELDS;
    }

    /** @return array<string, string> */
    public static function fieldLabels(string $type): array
    {
        return $type === IdCardSetting::STAFF
            ? [
                'designation' => __('Designation'),
                'department' => __('Department'),
                'employee_code' => __('Employee code'),
                'dob' => __('Date of birth'),
                'blood_group' => __('Blood group'),
                'phone' => __('Mobile'),
                'emergency' => __('Emergency'),
                'joined_on' => __('Joined'),
                'address' => __('Address'),
                self::BARCODE => __('Barcode (library card)'),
            ]
            : [
                'class' => __('Class'),
                'roll' => __('Roll no.'),
                'admission_no' => __('Admission no.'),
                'dob' => __('Date of birth'),
                'blood_group' => __('Blood group'),
                'father' => __('Father'),
                'mother' => __('Mother'),
                'phone' => __('Phone'),
                'address' => __('Address'),
                'house' => __('House'),
                self::BARCODE => __('Barcode (library card)'),
            ];
    }

    /** @return array{accent: string, fields: list<string>, validity: string, signatory: string, signature: ?string, detail_size: string, name_size: string} */
    public static function default(string $type): array
    {
        return [
            'accent' => self::DEFAULT_ACCENT,
            'detail_size' => self::sizeKey(self::DEFAULT_DETAIL_SIZE),
            'name_size' => self::sizeKey(self::DEFAULT_NAME_SIZE),
            // The barcode (two lines) is on for a new design: it is the library card.
            'fields' => $type === IdCardSetting::STAFF
                ? ['designation', 'department', 'employee_code', 'blood_group', 'phone', self::BARCODE]
                : ['class', 'roll', 'admission_no', 'blood_group', 'phone', self::BARCODE],
            // Empty: the student card says the session; the staff card says nothing.
            'validity' => '',
            'signatory' => __('Principal'),
            'signature' => null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $settings
     * @return array{accent: string, detail_size: string, name_size: string, fields: list<string>, validity: string, signatory: string, signature: ?string}
     */
    public static function normalise(string $type, ?array $settings): array
    {
        $s = (array) $settings;
        $default = self::default($type);
        $accent = (string) ($s['accent'] ?? '');
        $signature = $s['signature'] ?? null;

        $fields = array_values(array_unique(array_filter(
            (array) ($s['fields'] ?? $default['fields']),
            fn ($f) => is_string($f) && in_array($f, self::fields($type), true),
        )));

        $size = fn (mixed $v, array $allowed, float $default) => in_array((float) $v, $allowed, true) ? (float) $v : $default;
        $detailSize = $size($s['detail_size'] ?? null, self::DETAIL_SIZES, self::DEFAULT_DETAIL_SIZE);
        $nameSize = $size($s['name_size'] ?? null, self::NAME_SIZES, self::DEFAULT_NAME_SIZE);

        // As many lines as fit at the chosen size, plus the one under the name.
        $room = self::linesAt($detailSize);
        $lines = 0;
        $fields = array_values(array_filter($fields, function (string $f) use ($type, $room, &$lines) {
            $weight = self::weight($type, $f);

            if ($lines + $weight > $room) {
                return false;
            }

            $lines += $weight;

            return true;
        }));

        return [
            'accent' => preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? strtolower($accent) : self::DEFAULT_ACCENT,
            'detail_size' => self::sizeKey($detailSize),
            'name_size' => self::sizeKey($nameSize),
            'fields' => $fields,
            'validity' => mb_substr(trim((string) ($s['validity'] ?? '')), 0, 60),
            'signatory' => mb_substr(trim((string) ($s['signatory'] ?? $default['signatory'])), 0, 30),
            // Only a file this application stored (IdCardService::storeSignature).
            'signature' => is_string($signature) && preg_match('#^id-cards/signatures/[A-Za-z0-9/_-]+\.png$#', $signature) ? $signature : null,
        ];
    }
}
