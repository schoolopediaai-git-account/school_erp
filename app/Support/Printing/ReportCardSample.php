<?php

namespace App\Support\Printing;

use App\Models\Guardian;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use Illuminate\Support\Carbon;

/**
 * A made-up report card, for the designer's preview when the school has no
 * result yet (M12-06). The same shape as ResultService::reportCard(), built
 * from models that are never saved, so every block has something to show.
 */
final class ReportCardSample
{
    /** @return array<string, mixed> */
    public static function card(?School $school, ?string $session): array
    {
        $exams = [['id' => 1, 'name' => __('Periodic Test 1')], ['id' => 2, 'name' => __('Half Yearly')]];

        $marked = fn (string $name, float $pt, float $hy, string $grade, string $remark) => [
            'name' => $name,
            'graded' => false,
            'exams' => [
                1 => ['name' => $exams[0]['name'], 'obtained' => $pt, 'max' => 20, 'absent' => false],
                2 => ['name' => $exams[1]['name'], 'obtained' => $hy, 'max' => 80, 'absent' => false],
            ],
            'obtained' => $pt + $hy,
            'max' => 100,
            'grade' => $grade,
            'remark' => $remark,
            'passed' => true,
        ];

        $graded = fn (string $name, string $grade, string $remark) => [
            'name' => $name, 'graded' => true, 'exams' => [], 'grade' => $grade, 'remark' => $remark, 'absent' => false,
        ];

        $student = new Student([
            'first_name' => 'Aarav', 'last_name' => 'Sharma', 'admission_no' => '2026/0142',
            'dob' => Carbon::parse('2013-05-12'),
            'permanent_address' => '14 Park Street', 'permanent_city' => 'Kolkata', 'permanent_pin' => '700016',
        ]);
        $student->setRelation('father', new Guardian(['name' => 'Rajesh Sharma']));
        $student->setRelation('mother', new Guardian(['name' => 'Sunita Sharma']));
        $student->setRelation('photo', null);

        $result = new Result([
            'obtained' => 412.5, 'max' => 500, 'percent' => 82.5, 'grade' => 'A',
            'status' => Result::PASS, 'rank' => 3, 'section_rank' => 2, 'attendance_percent' => 92.5,
        ]);
        $result->updated_at = now();

        return [
            'school' => $school,
            'setup' => new ResultSetup(['name' => __('Term 1'), 'report_title' => __('Term 1 Report Card')]),
            'session' => $session ?? now()->format('Y').'-'.now()->addYear()->format('y'),
            'result' => $result,
            'student' => $student,
            'class' => new SchoolClass(['name' => __('Class VIII')]),
            'section' => new Section(['name' => 'A']),
            'roll' => '12',
            'house' => __('Tagore'),
            'exams' => $exams,
            'marked' => [['part' => __('Scholastic'), 'subjects' => [
                $marked(__('English'), 17, 68.5, 'A', __('Excellent')),
                $marked(__('Hindi'), 16, 64, 'B', __('Very good')),
                $marked(__('Mathematics'), 19, 71, 'A', __('Excellent')),
                $marked(__('Science'), 18, 66, 'A', __('Excellent')),
                $marked(__('Social Science'), 15, 58, 'B', __('Very good')),
            ]]],
            'graded' => [['part' => __('Co-scholastic'), 'subjects' => [
                $graded(__('Art Education'), 'A', __('Outstanding')),
                $graded(__('Health & Physical Education'), 'B', __('Very good')),
                $graded(__('Work Education'), 'A', __('Outstanding')),
            ]]],
            'remark' => __('Aarav is attentive and works steadily. More reading at home will help his Hindi.'),
        ];
    }
}
