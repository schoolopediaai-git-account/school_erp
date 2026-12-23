<?php

/*
|--------------------------------------------------------------------------
| Grade scale templates
|--------------------------------------------------------------------------
|
| Starting points for Exams → Grades (docs/design/simple-grades-plan.md). A
| school picks one, the grades are filled in, and it changes whatever it wants
| before saving. A scale is only a name and a list of grades: no board, no
| report card part, no "kind" (how grades are given follows the bands - every
| grade with a % or none).
|
| **These are not verified rules** (ADR-019, R-21) - common grade lists a
| school can start from. The screen says "check every grade" on each.
|
| The list shows in this order. A new template is a new entry, never code.
| Keys never change: data and tests name them.
|
|   name     the scale's name once added (unique - a school can rename it)
|   note     one line under the name on the screen
|   bands    highest first:
|              grade   what the report card prints (up to 10 characters)
|              min     the % the grade starts from; on every grade or none
|              point   grade point, where the list has one
|              remark  the words beside it
|              fail    true for "not passed"
|   part     } only for the old part + class matching, used by a subject
|   classes  } with no scale of its own (simple-grades-plan.md §2). Never
|              shown; a new school picks the scale on each subject instead.
|
*/

return [
    'percentage-five' => [
        'name' => 'A – E (5 grades)',
        'note' => 'Marks turn into A to E: A from 80 %, E below 33 %.',
        'part' => null,
        'classes' => [],
        'bands' => [
            ['grade' => 'A', 'min' => 80, 'remark' => 'Excellent'],
            ['grade' => 'B', 'min' => 60, 'remark' => 'Very good'],
            ['grade' => 'C', 'min' => 45, 'remark' => 'Good'],
            ['grade' => 'D', 'min' => 33, 'remark' => 'Satisfactory'],
            ['grade' => 'E', 'min' => 0, 'remark' => 'Needs improvement', 'fail' => true],
        ],
    ],

    'cbse-scholastic-8' => [
        'name' => 'A1 – E (8 grades)',
        'note' => 'Marks turn into A1 to E: A1 from 91 %, E below 33 %. Grade points 10 to 4.',
        'part' => 'SCHOLASTIC',
        'classes' => ['VI', 'VII', 'VIII', 'IX', 'X'],
        'bands' => [
            ['grade' => 'A1', 'min' => 91, 'point' => 10, 'remark' => 'Outstanding'],
            ['grade' => 'A2', 'min' => 81, 'point' => 9, 'remark' => 'Excellent'],
            ['grade' => 'B1', 'min' => 71, 'point' => 8, 'remark' => 'Very good'],
            ['grade' => 'B2', 'min' => 61, 'point' => 7, 'remark' => 'Good'],
            ['grade' => 'C1', 'min' => 51, 'point' => 6, 'remark' => 'Above average'],
            ['grade' => 'C2', 'min' => 41, 'point' => 5, 'remark' => 'Average'],
            ['grade' => 'D', 'min' => 33, 'point' => 4, 'remark' => 'Satisfactory'],
            ['grade' => 'E', 'min' => 0, 'point' => null, 'remark' => 'Needs improvement', 'fail' => true],
        ],
    ],

    'three-grades-62-32' => [
        'name' => 'A – C (3 grades, 62 % / 32 %)',
        'note' => 'Marks turn into A, B or C: A from 62 % (31 of 50), B from 32 %, C below. A letter can also be picked.',
        'part' => null,
        'classes' => [],
        'bands' => [
            ['grade' => 'A', 'min' => 62, 'remark' => 'Outstanding'],
            ['grade' => 'B', 'min' => 32, 'remark' => 'Very good'],
            ['grade' => 'C', 'min' => 0, 'remark' => 'Fair'],
        ],
    ],

    // The old ERP printed marks out of 50 as a letter (docs/reference/
    // sophia-exam-reports.md §3.1 rule 5): 31 of 50 and up A, 30 and below B.
    'coscholastic-marks-3' => [
        'name' => 'A / B (2 grades)',
        'note' => 'Marks turn into A or B: A from 62 % (31 of 50), B below.',
        'part' => 'CO_SCHOLASTIC',
        'classes' => ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII'],
        'bands' => [
            ['grade' => 'A', 'min' => 62, 'remark' => 'Outstanding'],
            ['grade' => 'B', 'min' => 0, 'remark' => 'Very good'],
        ],
    ],

    'cbse-coscholastic-3' => [
        'name' => 'A – C (picked only)',
        'note' => 'Three grades the teacher picks: Outstanding, Very good, Fair.',
        'part' => 'CO_SCHOLASTIC',
        'classes' => ['VI', 'VII', 'VIII'],
        'bands' => [
            ['grade' => 'A', 'remark' => 'Outstanding'],
            ['grade' => 'B', 'remark' => 'Very good'],
            ['grade' => 'C', 'remark' => 'Fair'],
        ],
    ],

    'cbse-coscholastic-5' => [
        'name' => 'A – E (picked only)',
        'note' => 'Five grades the teacher picks, Outstanding to Needs improvement.',
        'part' => 'CO_SCHOLASTIC',
        'classes' => ['IX', 'X'],
        'bands' => [
            ['grade' => 'A', 'remark' => 'Outstanding'],
            ['grade' => 'B', 'remark' => 'Very good'],
            ['grade' => 'C', 'remark' => 'Good'],
            ['grade' => 'D', 'remark' => 'Fair'],
            ['grade' => 'E', 'remark' => 'Needs improvement'],
        ],
    ],

    'icse-supw' => [
        'name' => 'A – E (picked, E not passed)',
        'note' => 'Five grades the teacher picks, Very good to Very poor. E is not passed.',
        'part' => 'ICSE_SUPW',
        'classes' => ['IX', 'X'],
        'bands' => [
            ['grade' => 'A', 'remark' => 'Very good'],
            ['grade' => 'B', 'remark' => 'Good'],
            ['grade' => 'C', 'remark' => 'Fair'],
            ['grade' => 'D', 'remark' => 'Poor'],
            ['grade' => 'E', 'remark' => 'Very poor', 'fail' => true],
        ],
    ],

    'primary-descriptive' => [
        'name' => 'A+ – D (picked only)',
        'note' => 'Five grades the teacher picks, Excellent to Needs improvement. Good for the youngest classes.',
        'part' => null,
        'classes' => ['NUR', 'LKG', 'UKG', 'I', 'II'],
        'bands' => [
            ['grade' => 'A+', 'remark' => 'Excellent'],
            ['grade' => 'A', 'remark' => 'Very good'],
            ['grade' => 'B', 'remark' => 'Good'],
            ['grade' => 'C', 'remark' => 'Fair'],
            ['grade' => 'D', 'remark' => 'Needs improvement'],
        ],
    ],

    'words' => [
        'name' => 'Words (Excellent … Needs work)',
        'note' => 'The report card prints a word, not a letter. The teacher picks it.',
        'part' => null,
        'classes' => [],
        'bands' => [
            ['grade' => 'Excellent', 'remark' => null],
            ['grade' => 'Very good', 'remark' => null],
            ['grade' => 'Good', 'remark' => null],
            ['grade' => 'Fair', 'remark' => null],
            ['grade' => 'Needs work', 'remark' => null, 'fail' => true],
        ],
    ],
];
