<?php

/*
| The datasets the chatbot may write queries over (chatbot-rag-plan.md §4).
| One class per dataset in App\Services\Chatbot\Query\Datasets; the order
| here is the order of the menu Claude reads (kept fixed for the prompt
| cache). DatasetCatalogue shows each person only those their abilities and
| the licence allow.
*/

use App\Services\Chatbot\Query\Datasets\AttendanceDataset;
use App\Services\Chatbot\Query\Datasets\ClassesDataset;
use App\Services\Chatbot\Query\Datasets\FeeDuesDataset;
use App\Services\Chatbot\Query\Datasets\LwtcDuesDataset;
use App\Services\Chatbot\Query\Datasets\StudentsDataset;

return [
    'datasets' => [
        StudentsDataset::class,
        AttendanceDataset::class,
        FeeDuesDataset::class,
        ClassesDataset::class,
        LwtcDuesDataset::class,
    ],
];
