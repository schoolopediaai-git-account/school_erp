<?php

namespace App\Support\Exams;

/**
 * Every value a report layout can place on the school's report card - the
 * palette of the layout designer and the one list the printer understands
 * (owner, 2026-09-30: "konsa parameter kaha show hoga report main wo drag
 * and drop se set kar paye").
 *
 * A placed field is stored on the layout as
 *   {id, key, page, x, y, w, h, size, align, bold, exam, options}
 * in mm from the page's top left; `size` in pt; `align` left|center|right;
 * `exam` the exam slot (1, 2, 3 - the first, second, third exam picked when
 * printing) for a field that belongs to an exam, else null; `options` as the
 * field's type allows (below).
 *
 * Every figure comes from ExamSheetService::sheet() for the student - nothing
 * is worked out here.
 *
 * Types:
 *   - text:  one value, printed in its box. options: {} (date fields: format "d-m-Y" | "d/m/Y" | "long")
 *   - image: the student's photo, fitted in its box.
 *   - label: fixed text the school types - options: {text}
 *   - table: rows of subjects. options: {columns: list<column>, row_height: mm, header: bool}
 *            the columns a table may have are listed in its `columns`.
 *            exam.marks also takes {parts_as_rows: bool, empty: "-" | ""}.
 *
 * A number field (NUMBER_KEYS) takes {decimals?: 0|1|2} - left out, it prints
 * as entered (up to two places, trailing zeros dropped) - and a percentage
 * (PERCENT_KEYS) {percent_sign?: bool}, "95.45 %".
 *
 * "Your own table" (result.custom, CUSTOM) is built column by column:
 *   options: {columns: list<{source, value?, header?, width?, decimals?}>,
 *             parts_as_rows, empty, header, row_height}
 *   source  "subject" (the subject's name), "1" | "2" | "3" (an exam slot)
 *           or "all" (every exam on the card added, subject by subject);
 *   value   one of CUSTOM_SLOT_VALUES for a slot, CUSTOM_ALL_VALUES for "all";
 *   header  the column's heading, else one is made up; width its share.
 */
class LayoutFields
{
    /** Kinds of field. */
    public const TEXT = 'text';

    public const IMAGE = 'image';

    public const LABEL = 'label';

    public const TABLE = 'table';

    /** The field built column by column (see the class docblock). */
    public const CUSTOM = 'result.custom';

    /** Single values that are numbers: they take options.decimals. */
    public const NUMBER_KEYS = ['exam.total', 'exam.max', 'exam.percent', 'result.grand_total', 'result.max', 'result.percent'];

    /** Percentages: they also take options.percent_sign. */
    public const PERCENT_KEYS = ['exam.percent', 'result.percent'];

    /** Decimal places a number may be printed to; null (left out) is "as entered". */
    public const DECIMALS = [0, 1, 2];

    /** What a table cell with no value prints, where the school chooses. */
    public const EMPTY_CELLS = ['-', ''];

    /** Where a column of "Your own table" takes its value from. */
    public const CUSTOM_SOURCES = ['subject', '1', '2', '3', 'all'];

    /** The values of one exam slot's column. */
    public const CUSTOM_SLOT_VALUES = [
        'part:1', 'part:2', 'part:3', 'part:4', 'part:5',
        'part_max:1', 'part_max:2', 'part_max:3', 'part_max:4', 'part_max:5',
        'total', 'max', 'grade', 'percent', 'theory', 'theory_max', 'practical', 'practical_max',
    ];

    /** The values of an "All exams added" column. */
    public const CUSTOM_ALL_VALUES = ['total', 'max', 'grade', 'theory', 'practical'];

    /** The most columns "Your own table" may have. */
    public const CUSTOM_MAX_COLUMNS = 20;

    /**
     * key => [label, group, type, exam (needs an exam slot), w, h (default box, mm), columns (tables)]
     *
     * Table column codes:
     *   subject          the subject's name
     *   parts            one column per part of the exam's marks distribution, in result order
     *   part:N           only the Nth part (1-based) - for a layout whose columns are printed separately
     *   total            the subject's total (blank "-" / "--" when AB or incomplete)
     *   max              what it is out of
     *   grade            the grade on the total (marked) or the grade given (graded)
     *   theory           the written part(s) - Theory, or the 80-mark paper
     *   theory_max       what the written part(s) are out of ("Theory M.M")
     *   practical        the rest - Practical/IA, or the internal assessment
     *   practical_max    what the rest is out of ("Practical M.M")
     *   percent          the subject's percentage in the exam
     *   part_max:N       what the Nth part is out of
     *
     * @return array<string, array{label: string, group: string, type: string, exam: bool, w: float, h: float, columns?: list<string>, custom?: bool}>
     */
    public static function all(): array
    {
        return [
            // ---- the student -------------------------------------------------
            'student.name' => ['label' => __('Student name'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 80, 'h' => 7],
            'student.roll' => ['label' => __('Roll no'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 20, 'h' => 7],
            'student.admission_no' => ['label' => __('Admission / Reg. no'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 35, 'h' => 7],
            'student.class_section' => ['label' => __('Class & section'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 35, 'h' => 7],
            'student.dob' => ['label' => __('Date of birth'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 35, 'h' => 7],
            'student.father' => ['label' => __('Father’s name'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 80, 'h' => 7],
            'student.mother' => ['label' => __('Mother’s name'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 80, 'h' => 7],
            'student.attendance' => ['label' => __('Attendance (present/days)'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 30, 'h' => 7],
            'student.height' => ['label' => __('Height (cm)'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 20, 'h' => 7],
            'student.weight' => ['label' => __('Weight (kg)'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 20, 'h' => 7],
            'student.blood_group' => ['label' => __('Blood group'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 20, 'h' => 7],
            'student.aadhaar' => ['label' => __('Aadhaar (masked)'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 45, 'h' => 7],
            'student.pen' => ['label' => __('PEN'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 40, 'h' => 7],
            'student.apaar_id' => ['label' => __('APAAR ID'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 40, 'h' => 7],
            'student.house' => ['label' => __('House'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 30, 'h' => 7],
            'student.stream' => ['label' => __('Stream'), 'group' => 'student', 'type' => self::TEXT, 'exam' => false, 'w' => 30, 'h' => 7],
            'student.photo' => ['label' => __('Photograph'), 'group' => 'student', 'type' => self::IMAGE, 'exam' => false, 'w' => 30, 'h' => 36],

            // ---- the year and the card ------------------------------------------
            'card.session' => ['label' => __('Academic session'), 'group' => 'card', 'type' => self::TEXT, 'exam' => false, 'w' => 35, 'h' => 7],
            'card.result_date' => ['label' => __('Result date'), 'group' => 'card', 'type' => self::TEXT, 'exam' => false, 'w' => 35, 'h' => 7],
            'card.reopen_date' => ['label' => __('School reopens on'), 'group' => 'card', 'type' => self::TEXT, 'exam' => false, 'w' => 35, 'h' => 7],
            'card.promoted_to' => ['label' => __('Promoted to'), 'group' => 'card', 'type' => self::TEXT, 'exam' => false, 'w' => 35, 'h' => 7],
            'card.remark' => ['label' => __('Remark'), 'group' => 'card', 'type' => self::TEXT, 'exam' => false, 'w' => 120, 'h' => 14],
            // The school's letterhead (School details, "Print header") fitted in its box; its name and address when none is uploaded.
            'card.letterhead' => ['label' => __('School letterhead'), 'group' => 'card', 'type' => self::IMAGE, 'exam' => false, 'w' => 180, 'h' => 28],
            'card.text' => ['label' => __('Your own text'), 'group' => 'card', 'type' => self::LABEL, 'exam' => false, 'w' => 60, 'h' => 7],

            // ---- an exam (placed once per exam slot) -------------------------------
            'exam.name' => ['label' => __('Exam name'), 'group' => 'exam', 'type' => self::TEXT, 'exam' => true, 'w' => 40, 'h' => 7],
            'exam.marks' => ['label' => __('Marks table'), 'group' => 'exam', 'type' => self::TABLE, 'exam' => true, 'w' => 180, 'h' => 60,
                'columns' => ['subject', 'parts', 'part:1', 'part:2', 'part:3', 'part:4', 'part:5', 'total', 'max', 'grade', 'theory', 'practical',
                    'theory_max', 'practical_max', 'percent', 'part_max:1', 'part_max:2', 'part_max:3', 'part_max:4', 'part_max:5']],
            'exam.coscholastic' => ['label' => __('Co-scholastic grades'), 'group' => 'exam', 'type' => self::TABLE, 'exam' => true, 'w' => 80, 'h' => 30,
                'columns' => ['subject', 'grade']],
            // options.kind: a subject category code (life skills, attitudes, a skill domain)
            'exam.category' => ['label' => __('Grades of one subject category'), 'group' => 'exam', 'type' => self::TABLE, 'exam' => true, 'w' => 80, 'h' => 30,
                'columns' => ['subject', 'grade']],
            'exam.total' => ['label' => __('Exam total'), 'group' => 'exam', 'type' => self::TEXT, 'exam' => true, 'w' => 20, 'h' => 7],
            'exam.max' => ['label' => __('Exam out of'), 'group' => 'exam', 'type' => self::TEXT, 'exam' => true, 'w' => 20, 'h' => 7],
            'exam.percent' => ['label' => __('Exam percentage'), 'group' => 'exam', 'type' => self::TEXT, 'exam' => true, 'w' => 25, 'h' => 7],
            'exam.grade' => ['label' => __('Exam grade'), 'group' => 'exam', 'type' => self::TEXT, 'exam' => true, 'w' => 20, 'h' => 7],

            // ---- over every exam printed ------------------------------------------
            'result.grand_total' => ['label' => __('Grand total'), 'group' => 'result', 'type' => self::TEXT, 'exam' => false, 'w' => 25, 'h' => 7],
            'result.max' => ['label' => __('Grand total out of'), 'group' => 'result', 'type' => self::TEXT, 'exam' => false, 'w' => 25, 'h' => 7],
            'result.percent' => ['label' => __('Percentage'), 'group' => 'result', 'type' => self::TEXT, 'exam' => false, 'w' => 25, 'h' => 7],
            'result.grade' => ['label' => __('Overall grade'), 'group' => 'result', 'type' => self::TEXT, 'exam' => false, 'w' => 20, 'h' => 7],
            'result.division' => ['label' => __('Division'), 'group' => 'result', 'type' => self::TEXT, 'exam' => false, 'w' => 25, 'h' => 7],
            'result.rank' => ['label' => __('Rank'), 'group' => 'result', 'type' => self::TEXT, 'exam' => false, 'w' => 20, 'h' => 7],
            // Subject by subject over every exam: theory and practical added up (XI-XII's Grand Total columns).
            'result.combined' => ['label' => __('All exams added, subject by subject'), 'group' => 'result', 'type' => self::TABLE, 'exam' => false, 'w' => 120, 'h' => 60,
                'columns' => ['subject', 'theory', 'practical', 'total', 'grade']],
            // Built column by column, each from an exam slot or every exam added (formats A and D).
            self::CUSTOM => ['label' => __('Your own table'), 'group' => 'result', 'type' => self::TABLE, 'exam' => false, 'w' => 180, 'h' => 60, 'custom' => true],
        ];
    }

    /** @return array<string, string> group => heading, in palette order */
    public static function groups(): array
    {
        return [
            'student' => __('Student'),
            'card' => __('Card'),
            'exam' => __('An exam'),
            'result' => __('Result'),
        ];
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::all());
    }
}
