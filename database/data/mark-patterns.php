<?php

/*
|--------------------------------------------------------------------------
| Marks distribution patterns
|--------------------------------------------------------------------------
|
| Starting points for Examination → Marks distribution. A school picks one,
| the parts are filled in, and it changes whatever its exam controller and
| the board's current circular say before saving.
|
| **These are not verified rules** (ADR-019, R-21). They are the common
| reading of each scheme, written down so nobody types four parts for fifteen
| classes by hand. The screen says "check against the current circular" on
| every one, and docs/rules/exam-mark-patterns.md is where each gets its
| circular reference once M11-01 is signed off.
|
| Nothing decides a result by reading `boards` - it only puts the school's own
| board's patterns first in the list. A new board, or a new scheme, is a new
| entry here, never a code change.
|
|   boards      board codes (schools.board_code) it is listed first for;
|               [] for any school
|   classes     class codes it is suggested for on that class's page;
|               [] for no class in particular
|   components  in result order:
|                 title     what the report card calls it
|                 source    WRITTEN   - the paper sat in this exam
|                           PRACTICAL - sat as a practical
|                           INTERNAL  - assessed in class through the term
|                           CARRIED   - brought in from other exams
|                 marks     what it is out of in this result
|                 from_kind CARRIED: exams of this kind (exams.kind), earlier
|                           in the session and in the same term, are ticked
|                 best_of   CARRIED: average the best N; absent = all
|
*/

return [

    'cbse-6-8-term' => [
        'boards' => ['CBSE'],
        'classes' => ['VI', 'VII', 'VIII'],
        'name' => 'CBSE · Classes VI–VIII · term exam',
        'note' => 'Periodic test brought in from this term’s periodic tests, notebook and subject enrichment assessed in class, and the term paper.',
        'components' => [
            ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => 10, 'from_kind' => 'PERIODIC_TEST'],
            ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => 5],
            ['title' => 'Subject enrichment', 'source' => 'INTERNAL', 'marks' => 5],
            ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => 80],
        ],
    ],

    'cbse-9-10' => [
        'boards' => ['CBSE'],
        'classes' => ['IX', 'X'],
        'name' => 'CBSE · Classes IX–X',
        'note' => 'Internal assessment of 20 in four parts — periodic tests averaged over the best two — and the written paper of 80.',
        'components' => [
            ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => 5, 'from_kind' => 'PERIODIC_TEST', 'best_of' => 2],
            ['title' => 'Multiple assessment', 'source' => 'INTERNAL', 'marks' => 5],
            ['title' => 'Portfolio', 'source' => 'INTERNAL', 'marks' => 5],
            ['title' => 'Subject enrichment', 'source' => 'INTERNAL', 'marks' => 5],
            ['title' => 'Written exam', 'source' => 'WRITTEN', 'marks' => 80],
        ],
    ],

    'cbse-11-12' => [
        'boards' => ['CBSE'],
        'classes' => ['XI', 'XII'],
        'name' => 'CBSE · Classes XI–XII',
        'note' => 'Theory and practical or internal assessment. Subjects with more practical work are often 70 + 30 — change those rows on Exam subjects.',
        'components' => [
            ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => 80],
            ['title' => 'Practical / internal assessment', 'source' => 'PRACTICAL', 'marks' => 20],
        ],
    ],

    'icse-9-10' => [
        'boards' => ['ICSE'],
        'classes' => ['IX', 'X'],
        'name' => 'ICSE · Classes IX–X',
        'note' => 'Groups I and II. Group III subjects — Computer Applications, Art, Physical Education — are usually 50 + 50; change those rows on Exam subjects.',
        'components' => [
            ['title' => 'Written exam', 'source' => 'WRITTEN', 'marks' => 80],
            ['title' => 'Internal assessment', 'source' => 'INTERNAL', 'marks' => 20],
        ],
    ],

    'isc-11-12' => [
        'boards' => ['ICSE'],
        'classes' => ['XI', 'XII'],
        'name' => 'ISC · Classes XI–XII',
        'note' => 'Theory and practical or project work. Subjects without practical work are usually 80 + 20.',
        'components' => [
            ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => 70],
            ['title' => 'Practical / project', 'source' => 'PRACTICAL', 'marks' => 30],
        ],
    ],

    'term-with-tests' => [
        'boards' => ['ICSE', 'STATE', 'OTHER'],
        'classes' => [],
        'name' => 'Term exam with unit tests',
        'note' => 'Unit tests of the term averaged into 20, and the term paper of 80 — common in state-board and private schools.',
        'components' => [
            ['title' => 'Unit tests', 'source' => 'CARRIED', 'marks' => 20, 'from_kind' => 'UNIT_TEST'],
            ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => 80],
        ],
    ],

    'written-internal' => [
        'boards' => [],
        'classes' => [],
        'name' => 'Written 80 + internal 20',
        'note' => 'A written paper and marks assessed in class.',
        'components' => [
            ['title' => 'Written exam', 'source' => 'WRITTEN', 'marks' => 80],
            ['title' => 'Internal assessment', 'source' => 'INTERNAL', 'marks' => 20],
        ],
    ],

    'written-100' => [
        'boards' => ['STATE', 'OTHER'],
        'classes' => [],
        'name' => 'One paper out of 100',
        'note' => 'The whole result is the written paper.',
        'components' => [
            ['title' => 'Written exam', 'source' => 'WRITTEN', 'marks' => 100],
        ],
    ],

    'primary-oral' => [
        'boards' => [],
        'classes' => ['NUR', 'LKG', 'UKG', 'I', 'II', 'III', 'IV', 'V'],
        'name' => 'Primary · written and oral',
        'note' => 'A short written paper with oral or activity marks — for the primary classes.',
        'components' => [
            ['title' => 'Written', 'source' => 'WRITTEN', 'marks' => 40],
            ['title' => 'Oral / activity', 'source' => 'INTERNAL', 'marks' => 10],
        ],
    ],

    'test-paper' => [
        'boards' => [],
        'classes' => [],
        'name' => 'Unit or periodic test · one paper',
        'note' => 'Change the marks to what the test is out of.',
        'components' => [
            ['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => 40],
        ],
    ],

];
