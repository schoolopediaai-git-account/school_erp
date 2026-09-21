<?php

/*
| Board profile starting points (M01-05, ADR-019).
|
| UNVERIFIED. These are the commonly published schemes, written down so a
| school has somewhere to start - not a source. Before a school relies on
| one, check every number against the board's current circular and put the
| circular's reference on the version (ADR-015, docs/rules/board-profiles.md).
|
| Subject codes in always_counted are this application's seeded codes; a
| school that names its subjects differently changes them on the screen.
*/

return [
    'cbse-secondary' => [
        'name' => 'CBSE · Secondary (IX–X)',
        'boards' => ['CBSE'],
        'reference' => 'Unverified — check the current CBSE scheme of studies',
        'rules' => [
            // The percentage is worked out on the best five subjects.
            'best_of' => 5,
            'always_counted' => [],
            'compartment_limit' => 2,
            'min_attendance' => 75,
        ],
    ],
    'cbse-senior' => [
        'name' => 'CBSE · Senior secondary (XI–XII)',
        'boards' => ['CBSE'],
        'reference' => 'Unverified — check the current CBSE scheme of studies',
        'rules' => [
            'best_of' => 5,
            'always_counted' => ['ENG'],
            'compartment_limit' => 1,
            'min_attendance' => 75,
        ],
    ],
    'icse' => [
        'name' => 'CISCE · ICSE (IX–X)',
        'boards' => ['ICSE'],
        'reference' => 'Unverified — check the current CISCE regulations',
        'rules' => [
            // English and the best four others.
            'best_of' => 5,
            'always_counted' => ['ENG'],
            'compartment_limit' => null,
            'min_attendance' => 75,
        ],
    ],
    'all-subjects' => [
        'name' => 'Every subject counted',
        'boards' => [],
        'reference' => 'School’s own scheme',
        'rules' => [
            'best_of' => null,
            'always_counted' => [],
            'compartment_limit' => null,
            'min_attendance' => null,
        ],
    ],
];
