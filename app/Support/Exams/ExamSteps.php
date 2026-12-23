<?php

namespace App\Support\Exams;

use App\Models\Exam;
use App\Services\ExamService;
use Illuminate\Support\Facades\Gate;

/**
 * Setting an exam up, as three steps - the way an admission is seven:
 *
 *   1. Exam name       Exams               name and the classes that sit it
 *   2. Exam setup      Marks distribution  how each class's marks split
 *   3. Exam subjects   Exam subjects       the subjects in it and their
 *                                          marksheet order
 *
 * Three pages, one stepper (x-form.steps with links): each page shows where
 * the exam stands and opens the next. A step is done when every class that
 * sits the exam has it - a split for step 2, at least one paper for step 3.
 */
final class ExamSteps
{
    public const NAME = 1;

    public const SETUP = 2;

    public const SUBJECTS = 3;

    /**
     * @return array{steps: list<array{label: string, caption: string, href: ?string}>, passed: list<int>}
     */
    public static function for(?Exam $exam): array
    {
        $overview = $exam ? app(ExamService::class)->overview($exam) : collect();
        $classes = $overview->count();

        $passed = array_values(array_filter([
            $exam ? self::NAME : null,
            $classes && $overview->every(fn (array $row) => $row['distributed']) ? self::SETUP : null,
            $classes && $overview->every(fn (array $row) => $row['papers'] > 0) ? self::SUBJECTS : null,
        ]));

        // A step with no exam yet, or that this person cannot open, is not a link.
        $link = fn (string $ability, string $route, array $query) => $exam && Gate::allows($ability) ? route($route, $query) : null;

        return [
            'steps' => [
                [
                    'label' => __('Exam name'),
                    'caption' => __('Give the exam a name'),
                    'href' => $link('exams.setup', 'exams.index', ['edit' => $exam?->id]),
                ],
                [
                    'label' => __('Exam setup'),
                    'caption' => __('Its classes and marks'),
                    'href' => $link('exams.marks', 'exams.marks', ['exam' => $exam?->id]),
                ],
                [
                    'label' => __('Exam subjects'),
                    'caption' => __('Set once for each class'),
                    'href' => $link('exams.papers', 'exams.subjects', ['exam' => $exam?->id]),
                ],
            ],
            'passed' => $passed,
        ];
    }
}
