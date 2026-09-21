<?php

namespace App\Support\Lookups;

use App\Models\Exam;
use App\Models\FeeHead;
use App\Models\Room;
use App\Models\School;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;

/**
 * The lists whose values the application branches on, and what each value
 * has to say about itself (lookups.maps_to).
 *
 * Most lists are words and nothing more: a new religion changes no rule. A few
 * are not. Every choice on the subject form is a list the school manages, and
 * every value it adds says which built-in behaviour it has - "Oral and
 * written" is examined as theory and practical, "Descriptive indicators" is a
 * grade. The code keeps branching on the built-in behaviours only.
 *
 * `sync` names the model column that keeps a copy of the behaviour next to the
 * value's id, so changing what a value maps to on the Lists screen changes it
 * for every record that already holds it.
 */
class LookupBehaviours
{
    /**
     * `list` is set when the options are themselves a list the school manages.
     *
     * @return array<string, array{label: string, helper: string, options: array<string, string>, sync: array{0: class-string, 1: string, 2: string}|null, list?: string, noun?: string}>
     */
    public static function all(): array
    {
        return [
            'board' => [
                'label' => __('Works as'),
                'helper' => __('Which board’s mark patterns and board-only list values the school gets'),
                'options' => ['CBSE' => 'CBSE', 'ICSE' => 'ICSE / CISCE', 'STATE' => __('State board'), 'OTHER' => __('Other')],
                'sync' => [School::class, 'board_id', 'board_code'],
            ],
            'admission_type' => [
                'label' => __('Works as'),
                'helper' => __('A transfer asks for the previous school and its TC'),
                'options' => ['NEW' => __('New admission'), 'TRANSFER' => __('Transfer'), 'READMISSION' => __('Re-admission')],
                'sync' => [Student::class, 'admission_type_id', 'admission_type'],
            ],
            'student_status' => [
                'label' => __('Works as'),
                'helper' => __('Only active students are on registers, rolls and marks lists'),
                'options' => ['ACTIVE' => __('Active'), 'INACTIVE' => __('Inactive'), 'TRANSFERRED' => __('Transferred')],
                'sync' => [Student::class, 'status_id', 'status'],
            ],
            'student_document_type' => [
                'label' => __('Works as'),
                'helper' => __('The student’s photograph is shown on their record'),
                'options' => ['PHOTO' => __('The student’s photograph'), 'DOCUMENT' => __('A document')],
                'sync' => null,
            ],
            'staff_status' => [
                'label' => __('Works as'),
                'helper' => __('Active staff are on the roll; anyone who has left needs a leaving date'),
                'options' => [
                    'ACTIVE' => __('Active'),
                    'ON_LEAVE' => __('On long leave'),
                    'RESIGNED' => __('Resigned'),
                    'RETIRED' => __('Retired'),
                    'TERMINATED' => __('Terminated'),
                ],
                'sync' => [Staff::class, 'status_id', 'status'],
            ],
            'staff_document_type' => [
                'label' => __('Works as'),
                'helper' => __('The photograph is shown on the record; an expiring document asks for its dates'),
                'options' => ['PHOTO' => __('The photograph'), 'EXPIRING' => __('A document that expires'), 'DOCUMENT' => __('A document')],
                'sync' => null,
            ],
            'exam_kind' => [
                'label' => __('Works as'),
                'helper' => __('Unit and periodic tests are what a term exam can carry marks from'),
                'options' => Exam::kindLabels(),
                'sync' => [Exam::class, 'kind_id', 'kind'],
            ],
            'room_kind' => [
                'label' => __('Looks like'),
                'helper' => __('Its icon, and whether a section can call a room of this kind home (a classroom)'),
                'options' => Room::builtInKinds(),
                'sync' => null,
            ],
            'report_card_part' => [
                'label' => __('New subjects start as'),
                'helper' => __('Whether a new subject in this part is marked or graded, until somebody decides otherwise'),
                'options' => ['MARKS' => __('Marks'), 'GRADE' => __('Grade')],
                'sync' => null,
            ],
            'subject_kind' => [
                'label' => __('Report card part'),
                'helper' => __('Where subjects of this kind print on the report card'),
                // The parts are a list too, so a school's own part is offered
                // here - and can be added or renamed from here.
                'options' => app(LookupCatalogue::class)->options('report_card_part'),
                'list' => 'report_card_part',
                'noun' => __('part'),
                'sync' => [Subject::class, 'kind_id', 'category'],
            ],
            'subject_source' => [
                'label' => __('Works as'),
                'helper' => __('A board subject goes on the transfer certificate; a school’s own stays off it unless ticked'),
                'options' => ['BOARD' => __('Board subject'), 'SCHOOL' => __('School’s own')],
                'sync' => [Subject::class, 'source_id', 'source'],
            ],
            'subject_exam_type' => [
                'label' => __('Papers'),
                'helper' => __('Which papers exam setup asks marks for'),
                'options' => [
                    'THEORY' => __('Theory only'),
                    'PRACTICAL' => __('Practical only'),
                    'BOTH' => __('Theory and practical'),
                ],
                'sync' => [Subject::class, 'exam_type_id', 'type'],
            ],
            'fee_applies_to' => [
                'label' => __('Works as'),
                'helper' => __('Which students a fee head is charged to'),
                'options' => [
                    FeeHead::FOR_EVERYONE => __('Every student'),
                    FeeHead::FOR_NEW_ADMISSIONS => __('New admissions only — admitted this session'),
                    FeeHead::FOR_CONTINUING => __('Continuing students only — on the roll before this session'),
                ],
                'sync' => [FeeHead::class, 'applies_to_id', 'applies_to'],
            ],
            'subject_result' => [
                'label' => __('Works as'),
                'helper' => __('What teachers enter and what the report card shows'),
                'options' => [
                    'MARKS' => __('Marks — entered and reported as marks'),
                    'GRADE' => __('Grade — a grade is given, no marks'),
                    'MARKS_TO_GRADE' => __('Marks → grade — marks entered, grade on the report card'),
                ],
                'sync' => [Subject::class, 'result_id', 'result_as'],
            ],
        ];
    }

    /** @return array{label: string, helper: string, options: array<string, string>, sync: array{0: class-string, 1: string, 2: string}|null}|null */
    public static function for(string $type): ?array
    {
        return self::all()[$type] ?? null;
    }

    /**
     * A value now behaves differently: copy that onto every record holding it.
     */
    public static function sync(string $type, int $lookupId, string $mapsTo): void
    {
        $sync = self::for($type)['sync'] ?? null;

        if ($sync) {
            [$model, $idColumn, $column] = $sync;
            // scope-exempt: every record holding the value - other sessions'
            // and removed ones too - must follow what it now behaves like.
            $model::query()->withoutGlobalScopes()->where($idColumn, $lookupId)->update([$column => $mapsTo]);
        }
    }

    /**
     * Lists whose values other lists point at by code (maps_to), and which
     * list does the pointing: a report card part is held by the kinds in it.
     *
     * @return array<string, string>
     */
    public static function referencedBy(): array
    {
        return ['report_card_part' => 'subject_kind'];
    }
}
