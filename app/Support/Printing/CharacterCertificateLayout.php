<?php

namespace App\Support\Printing;

/**
 * What a character certificate can print, and how the school's own wording
 * becomes the printed text (M14-04).
 *
 * The school writes the certificate itself on Students -> Character
 * certificates -> Template: a title, the body with {tokens}, a closing line,
 * the place, who signs, and a few choices of look. normalise() is the gate on
 * the way in and on the way out, so what is stored and what is printed are
 * always a design the renderer knows.
 *
 * The body is the school's typing and never becomes HTML. It knows two things
 * only: a blank line starts a new paragraph, and **two stars** round a phrase
 * make it bold. compose() turns it into paragraphs -> lines -> runs of plain
 * text, each run bold or not, and the print escapes every run - so a "<b>" or
 * a "<script>" typed into the template prints as those characters.
 *
 * Nothing here asks which board the school follows (ADR-019): the wording is
 * the school's.
 */
final class CharacterCertificateLayout
{
    public const BORDERS = ['none', 'single', 'double', 'thick'];

    public const FONT_SIZES = ['small', 'normal', 'large'];

    /** Point sizes of the body text, by font size. */
    public const POINTS = ['small' => 11.0, 'normal' => 12.5, 'large' => 14.0];

    public const MAX_TITLE = 80;

    /** About a page of A4 at the normal size; longer runs onto a second page. */
    public const MAX_BODY = 2000;

    public const MAX_CLOSING = 400;

    public const MAX_PLACE = 120;

    public const MAX_LABEL = 40;

    public const MAX_SIGNATORIES = 2;

    /** What a value with nothing on the record prints: a line to fill by hand. */
    public const BLANK = '__________';

    /**
     * Every token the wording may use, and what it stands for. The order is
     * the order the template screen offers them in.
     *
     * @return array<string, string>
     */
    public static function tokens(): array
    {
        return [
            'student_name' => __('Student’s full name'),
            'father_name' => __('Father’s name'),
            'mother_name' => __('Mother’s name'),
            'admission_no' => __('Admission number'),
            'dob' => __('Date of birth, 26/06/2012'),
            'dob_words' => __('Date of birth in words'),
            'class' => __('Class, as the school names it'),
            'section' => __('Section'),
            'session' => __('Session, 2026-27'),
            'roll_no' => __('Roll number'),
            'date_of_admission' => __('Date of admission'),
            'date_of_leaving' => __('Date of leaving — from the TC, or typed when issuing'),
            'study_period' => __('“from 12/04/2019 to 31/03/2026”, or “since 12/04/2019” while still on the roll'),
            'conduct' => __('Conduct, picked when issuing'),
            'school_name' => __('School name'),
            'school_place' => __('School’s city'),
            'today' => __('Date of issue'),
            'he_she' => __('he / she'),
            'He_She' => __('He / She, at the start of a sentence'),
            'his_her' => __('his / her'),
            'His_Her' => __('His / Her, at the start of a sentence'),
            'him_her' => __('him / her'),
            'son_daughter' => __('son / daughter'),
        ];
    }

    /**
     * The words each pronoun token prints, by the gender on the record. A
     * student whose gender is not recorded, or is neither, is "the student" -
     * which reads correctly in every sentence the default wording has.
     *
     * @return array<string, string>
     */
    public static function pronouns(?string $gender): array
    {
        return match ($gender) {
            'M' => ['he_she' => 'he', 'He_She' => 'He', 'his_her' => 'his', 'His_Her' => 'His', 'him_her' => 'him', 'son_daughter' => 'son'],
            'F' => ['he_she' => 'she', 'He_She' => 'She', 'his_her' => 'her', 'His_Her' => 'Her', 'him_her' => 'her', 'son_daughter' => 'daughter'],
            default => [
                'he_she' => 'the student', 'He_She' => 'The student',
                'his_her' => 'the student’s', 'His_Her' => 'The student’s',
                'him_her' => 'the student', 'son_daughter' => 'child',
            ],
        };
    }

    /**
     * The wording a school starts with: English, as Indian schools print it,
     * right for a boy, a girl and a student whose gender is not recorded.
     *
     * @return array<string, mixed>
     */
    public static function default(): array
    {
        return [
            'title' => 'CHARACTER CERTIFICATE',
            'body' => implode("\n\n", [
                'This is to certify that **{student_name}**, {son_daughter} of {father_name}, Admission No. {admission_no}, has been a student of this school {study_period}, and was in {class} during the session {session}.',
                '{His_Her} date of birth, as recorded in the admission register of the school, is {dob} ({dob_words}).',
                'To the best of my knowledge, {he_she} bears a good moral character. {His_Her} conduct during {his_her} stay in this school has been **{conduct}**.',
            ]),
            'closing' => 'We wish {him_her} every success in life.',
            'place' => '{school_place}',
            'signatories' => [
                ['label' => 'Class Teacher', 'image' => null],
                ['label' => 'Principal', 'image' => null],
            ],
            'show_photo' => false,
            'show_letterhead' => true,
            'border' => 'double',
            'font_size' => 'normal',
        ];
    }

    /**
     * A design the renderer knows: every key present, every text trimmed and
     * bounded, every choice one of its own. Text is cut to length rather than
     * refused here; the service refuses too long a text before it gets this
     * far, and a stored design that somehow is longer still prints.
     *
     * @param  array<string, mixed>|null  $design
     * @return array{title: string, body: string, closing: string, place: string, signatories: list<array{label: string, image: ?string}>, show_photo: bool, show_letterhead: bool, border: string, font_size: string}
     */
    public static function normalise(?array $design): array
    {
        $default = self::default();
        $design ??= $default;

        $title = self::line($design['title'] ?? null, self::MAX_TITLE);
        $body = self::block($design['body'] ?? null, self::MAX_BODY);

        $signatories = [];

        foreach (array_slice(is_array($design['signatories'] ?? null) ? array_values($design['signatories']) : [], 0, self::MAX_SIGNATORIES) as $slot) {
            if (! is_array($slot)) {
                continue;
            }

            $image = $slot['image'] ?? null;

            $signatories[] = [
                'label' => self::line($slot['label'] ?? null, self::MAX_LABEL),
                // Only a file this feature stored; never a path somebody typed.
                'image' => is_string($image) && preg_match('#^certificates/signatures/[A-Za-z0-9_-]+\.png$#', $image) ? $image : null,
            ];
        }

        if ($signatories === []) {
            $signatories = [['label' => 'Principal', 'image' => null]];
        }

        return [
            'title' => $title !== '' ? $title : $default['title'],
            'body' => $body !== '' ? $body : $default['body'],
            'closing' => self::block($design['closing'] ?? null, self::MAX_CLOSING),
            'place' => self::line($design['place'] ?? null, self::MAX_PLACE),
            'signatories' => $signatories,
            'show_photo' => filter_var($design['show_photo'] ?? $default['show_photo'], FILTER_VALIDATE_BOOL),
            'show_letterhead' => filter_var($design['show_letterhead'] ?? $default['show_letterhead'], FILTER_VALIDATE_BOOL),
            'border' => in_array($design['border'] ?? null, self::BORDERS, true) ? $design['border'] : $default['border'],
            'font_size' => in_array($design['font_size'] ?? null, self::FONT_SIZES, true) ? $design['font_size'] : $default['font_size'],
        ];
    }

    /**
     * The {tokens} in these texts that are not tokens - a typo like
     * {studnet_name}. They print as typed, braces and all, so a mistake shows
     * on the preview instead of vanishing; the template screen names them.
     *
     * @return list<string>
     */
    public static function unknownTokens(string ...$texts): array
    {
        $known = self::tokens();
        $unknown = [];

        foreach ($texts as $text) {
            preg_match_all('/\{([A-Za-z_]+)\}/', $text, $found);

            foreach ($found[1] as $name) {
                if (! array_key_exists($name, $known)) {
                    $unknown[$name] = '{'.$name.'}';
                }
            }
        }

        return array_values($unknown);
    }

    /**
     * The school's text with the tokens filled in, as paragraphs of lines of
     * runs: [[[['text' => 'This is to certify that ', 'bold' => false], ...]]].
     *
     * The stars are read before the tokens are filled, so a star in a
     * student's name can never turn bold on or off. A lone ** with no partner
     * prints as typed.
     *
     * @param  array<string, string>  $values  token => what it prints
     * @return list<list<list<array{text: string, bold: bool}>>>
     */
    public static function compose(string $text, array $values): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $paragraphs = [];

        foreach (preg_split('/\n[ \t]*\n+/', trim($text)) ?: [] as $paragraph) {
            if (trim($paragraph) === '') {
                continue;
            }

            $lines = [];

            foreach (explode("\n", trim($paragraph)) as $line) {
                $lines[] = self::runs(trim($line), $values);
            }

            $paragraphs[] = $lines;
        }

        return $paragraphs;
    }

    /** One line of the school's text, filled in, as plain text - for the place line. */
    public static function fill(string $text, array $values): string
    {
        return preg_replace_callback('/\{([A-Za-z_]+)\}/', function (array $m) use ($values) {
            if (! array_key_exists($m[1], $values)) {
                return $m[0];
            }

            return $values[$m[1]] !== '' ? $values[$m[1]] : self::BLANK;
        }, $text) ?? $text;
    }

    /**
     * @param  array<string, string>  $values
     * @return list<array{text: string, bold: bool}>
     */
    private static function runs(string $line, array $values): array
    {
        $parts = explode('**', $line);

        // An odd number of ** leaves the last one without a partner: it is
        // put back as typed rather than making the rest of the line bold.
        if (count($parts) % 2 === 0) {
            $last = array_pop($parts);
            $parts[count($parts) - 1] .= '**'.$last;
        }

        $runs = [];

        foreach ($parts as $i => $part) {
            if ($part === '') {
                continue;
            }

            $runs[] = ['text' => self::fill($part, $values), 'bold' => $i % 2 === 1];
        }

        return $runs;
    }

    private static function line(mixed $raw, int $max): string
    {
        $text = is_scalar($raw) ? trim(preg_replace('/\s+/u', ' ', (string) $raw) ?? '') : '';

        return mb_substr($text, 0, $max);
    }

    /** Text that keeps its line breaks: trimmed, no stray control characters, bounded. */
    private static function block(mixed $raw, int $max): string
    {
        $text = is_scalar($raw) ? str_replace(["\r\n", "\r"], "\n", (string) $raw) : '';
        $text = preg_replace('/[^\P{C}\n]/u', '', $text) ?? '';
        $text = preg_replace('/[ \t]+\n/', "\n", $text) ?? $text;

        return mb_substr(trim($text), 0, $max);
    }
}
