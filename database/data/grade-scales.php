<?php

/*
|--------------------------------------------------------------------------
| Grade scale templates
|--------------------------------------------------------------------------
|
| Starting points for Examination → Grade scales. A school picks one, the
| bands are filled in, and it changes whatever its exam controller and the
| board's current circular say before saving.
|
| **These are not verified rules** (ADR-019, R-21). They are the common
| reading of each scheme. The screen says "check against the current
| circular" on every one, and docs/rules/grade-scales.md is where each gets
| its circular reference once M11-01 is signed off.
|
| Nothing decides a grade by reading `boards` - it only puts the school's own
| board's templates first. A new scheme is a new entry here, never code.
|
|   boards   board codes (schools.board_code) it is listed first for; [] any
|   kind     MARKS  - a percentage is turned into a grade by `min`
|            DIRECT - the teacher chooses the grade; bands have no `min`
|   part     report card part code it is usually used for (report_card_part)
|   classes  class codes it is usually used for; [] any
|   bands    highest first:
|              grade   what the report card prints
|              min     MARKS: from this percentage up to the band above
|              point   grade point, where the scheme has one
|              remark  the words beside it
|              fail    true for "needs improvement"
|
*/

return [
    'cbse-scholastic-8' => [
        'boards' => ['CBSE'],
        'kind' => 'MARKS',
        'part' => 'SCHOLASTIC',
        'classes' => ['VI', 'VII', 'VIII', 'IX', 'X'],
        'name' => 'CBSE · Scholastic · eight-point',
        'note' => 'A1 to E on the percentage of each subject’s total.',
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

    'cbse-coscholastic-3' => [
        'boards' => ['CBSE'],
        'kind' => 'DIRECT',
        'part' => 'CO_SCHOLASTIC',
        'classes' => ['VI', 'VII', 'VIII'],
        'name' => 'CBSE · Co-scholastic · three-point',
        'note' => 'Work education, art, health and physical education, discipline — graded directly.',
        'bands' => [
            ['grade' => 'A', 'remark' => 'Outstanding'],
            ['grade' => 'B', 'remark' => 'Very good'],
            ['grade' => 'C', 'remark' => 'Fair'],
        ],
    ],

    'cbse-coscholastic-5' => [
        'boards' => ['CBSE'],
        'kind' => 'DIRECT',
        'part' => 'CO_SCHOLASTIC',
        'classes' => ['IX', 'X'],
        'name' => 'CBSE · Co-scholastic · five-point',
        'note' => 'Graded directly, A to E.',
        'bands' => [
            ['grade' => 'A', 'remark' => 'Outstanding'],
            ['grade' => 'B', 'remark' => 'Very good'],
            ['grade' => 'C', 'remark' => 'Good'],
            ['grade' => 'D', 'remark' => 'Fair'],
            ['grade' => 'E', 'remark' => 'Needs improvement'],
        ],
    ],

    'icse-supw' => [
        'boards' => ['ICSE'],
        'kind' => 'DIRECT',
        'part' => 'ICSE_SUPW',
        'classes' => ['IX', 'X'],
        'name' => 'CISCE · SUPW and Community Service',
        'note' => 'Graded directly, A to E.',
        'bands' => [
            ['grade' => 'A', 'remark' => 'Very good'],
            ['grade' => 'B', 'remark' => 'Good'],
            ['grade' => 'C', 'remark' => 'Fair'],
            ['grade' => 'D', 'remark' => 'Poor'],
            ['grade' => 'E', 'remark' => 'Very poor', 'fail' => true],
        ],
    ],

    'percentage-five' => [
        'boards' => [],
        'kind' => 'MARKS',
        'part' => null,
        'classes' => [],
        'name' => 'Percentage · five grades',
        'note' => 'A school’s own simple scale: A to E on the percentage.',
        'bands' => [
            ['grade' => 'A', 'min' => 80, 'remark' => 'Excellent'],
            ['grade' => 'B', 'min' => 60, 'remark' => 'Very good'],
            ['grade' => 'C', 'min' => 45, 'remark' => 'Good'],
            ['grade' => 'D', 'min' => 33, 'remark' => 'Satisfactory'],
            ['grade' => 'E', 'min' => 0, 'remark' => 'Needs improvement', 'fail' => true],
        ],
    ],

    'primary-descriptive' => [
        'boards' => [],
        'kind' => 'DIRECT',
        'part' => null,
        'classes' => ['NUR', 'LKG', 'UKG', 'I', 'II'],
        'name' => 'Primary · descriptive',
        'note' => 'Graded directly in words, for the youngest classes.',
        'bands' => [
            ['grade' => 'A+', 'remark' => 'Excellent'],
            ['grade' => 'A', 'remark' => 'Very good'],
            ['grade' => 'B', 'remark' => 'Good'],
            ['grade' => 'C', 'remark' => 'Fair'],
            ['grade' => 'D', 'remark' => 'Needs improvement'],
        ],
    ],
];
