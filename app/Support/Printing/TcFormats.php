<?php

namespace App\Support\Printing;

/**
 * The transfer certificate layouts the application knows (M14-02, ADR-019).
 *
 * A board prescribes its TC - the items, their order, their wording - so a
 * layout is a board-wise **variant**: its own list of items here and its own
 * Blade file under resources/views/pdf/tc/. Nothing in the TC code asks which
 * board a school follows. The board profile names the layout (BoardRules
 * `tc_format`); a board that needs another one is a new entry here and a new
 * template file, not an `if` anywhere.
 *
 * `standard` is the pattern the CBSE affiliation bye-laws print, and what the
 * school's previous system used: 23 numbered items. It is the default for a
 * board profile that names none.
 *
 * Every item has a `type`, which is only how the office types it:
 *   text      one line
 *   long      a few lines
 *   date      a day (stored Y-m-d, printed dd/mm/yyyy)
 *   dob       the date of birth, in figures and in words (two values)
 *   subjects  a list, printed numbered
 *   suggest   one line, with the usual answers offered (the text is stored)
 */
final class TcFormats
{
    public const DEFAULT = 'standard';

    /**
     * @return array<string, array{label: string, view: string, title: string, note: string, header: array<string, string>, items: array<string, array{label: string, type: string, suggestions?: list<string>}>, signatures: list<string>}>
     */
    public static function all(): array
    {
        return [
            'standard' => [
                'label' => __('Standard — 23 items (CBSE pattern)'),
                'view' => 'pdf.tc.standard',
                'title' => __('Transfer Certificate'),
                'note' => __('Note: Duplicate T.C. will not be issued.'),
                'header' => [
                    'pen' => __('PEN'),
                ],
                'items' => [
                    'pupil_name' => ['label' => __('Name of pupil'), 'type' => 'text'],
                    'mother_name' => ['label' => __('Mother’s name'), 'type' => 'text'],
                    'father_name' => ['label' => __('Father’s / Guardian’s name'), 'type' => 'text'],
                    'nationality' => ['label' => __('Nationality'), 'type' => 'text'],
                    'category' => ['label' => __('Whether the candidate belongs to Scheduled Caste or Scheduled Tribe'), 'type' => 'text'],
                    'first_admission' => ['label' => __('Date of first admission in the school with class'), 'type' => 'text'],
                    'dob' => ['label' => __('Date of birth according to the admission register (in figures and in words)'), 'type' => 'dob'],
                    'last_class' => ['label' => __('Class in which the pupil last studied (in figures and in words)'), 'type' => 'text'],
                    'last_exam' => ['label' => __('School / Board annual examination last taken with result'), 'type' => 'text'],
                    'failed' => ['label' => __('Whether failed, if so once / twice in the same class'), 'type' => 'text'],
                    'subjects' => ['label' => __('Subjects studied'), 'type' => 'subjects'],
                    'promotion' => ['label' => __('Whether qualified for promotion to the higher class; if so, to which class (in figures and in words)'), 'type' => 'text'],
                    'dues_paid_upto' => ['label' => __('Month up to which the pupil has paid school dues'), 'type' => 'text'],
                    'concession' => ['label' => __('Any fee concession availed of; if so, the nature of such concession'), 'type' => 'text'],
                    'working_days' => ['label' => __('Total no. of working days'), 'type' => 'text'],
                    'days_present' => ['label' => __('Total no. of working days present'), 'type' => 'text'],
                    'ncc' => ['label' => __('Whether NCC Cadet / Boy Scout / Girl Guide (details may be given)'), 'type' => 'suggest',
                        'suggestions' => [__('Nil'), __('NCC Cadet'), __('Boy Scout'), __('Girl Guide')]],
                    'games' => ['label' => __('Games played or extra-curricular activities in which the pupil usually took part (mention achievement level therein)'), 'type' => 'long'],
                    'conduct' => ['label' => __('General conduct'), 'type' => 'suggest',
                        'suggestions' => [__('Very good'), __('Good'), __('Satisfactory')]],
                    'application_date' => ['label' => __('Date of application for certificate'), 'type' => 'date'],
                    'issue_date' => ['label' => __('Date of issue of certificate'), 'type' => 'date'],
                    'reason' => ['label' => __('Reasons for leaving the school'), 'type' => 'suggest',
                        'suggestions' => [__('Parent’s request'), __('Change of residence'), __('Transfer of parent'), __('Completed the course'), __('Admission elsewhere')]],
                    'remarks' => ['label' => __('Any other remarks'), 'type' => 'long'],
                ],
                'signatures' => [
                    __('Signature of Class Teacher'),
                    __('Checked by (State full name and designation)'),
                    __('Principal (Seal)'),
                ],
            ],
        ];
    }

    /** A known layout, else the default - a stale key never breaks a print. */
    public static function resolve(?string $key): string
    {
        return $key !== null && array_key_exists($key, self::all()) ? $key : self::DEFAULT;
    }

    /** @return array{label: string, view: string, title: string, note: string, header: array<string, string>, items: array<string, array{label: string, type: string, suggestions?: list<string>}>, signatures: list<string>} */
    public static function get(?string $key): array
    {
        return self::all()[self::resolve($key)];
    }

    /** @return array<string, string> key => label, for a select */
    public static function options(): array
    {
        return array_map(fn (array $f) => $f['label'], self::all());
    }
}
