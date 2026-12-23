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
                'options' => ['CBSE' => 'CBSE', 'ICSE' => 'ICSE', 'STATE' => __('State board'), 'OTHER' => __('Other')],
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
                // LWTC: left without a TC - off every list, on Fees -> LWTC students (LwtcService).
                'options' => ['ACTIVE' => __('Active'), 'INACTIVE' => __('Inactive'), 'TRANSFERRED' => __('Transferred'), 'LWTC' => __('Left without TC (LWTC)')],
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
            // A part of a marks distribution. Only one part of a class can be
            // the exam paper - the one the date sheet dates. A change applies
            // the next time a class's split is saved, so no class is left
            // with two exam papers behind anybody's back.
            'mark_part' => [
                'label' => __('Counted as'),
                'helper' => __('The exam paper is the part the date sheet dates - one a class. Class work and practicals are marked by the teacher through the term.'),
                'options' => [
                    'WRITTEN' => __('Exam paper'),
                    'PRACTICAL' => __('Practical'),
                    'INTERNAL' => __('Class work'),
                    // Marks brought in from tests already held (a periodic
                    // test inside the Half Yearly, a term total made of a
                    // unit test and an exam) - owner, 2026-11-10.
                    'CARRIED' => __('From earlier tests'),
                ],
                'sync' => null,
            ],
            'room_kind' => [
                'label' => __('Looks like'),
                'helper' => __('Its icon, and whether a section can call a room of this kind home (a classroom)'),
                'options' => Room::builtInKinds(),
                'sync' => null,
            ],
            // A kind is its own part of the report card: its subjects print
            // together under its name. What it decides is how a new subject
            // of the kind starts - the subject can still be changed after.
            'subject_kind' => [
                'label' => __('New subjects start as'),
                'helper' => __('Whether a new subject in this category is marked or graded, until somebody decides otherwise. Each category prints as its own section of the report card.'),
                'options' => ['MARKS' => __('Marks'), 'GRADE' => __('Grade')],
                'sync' => null,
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
                    FeeHead::FOR_CHOSEN => __('Assign to students — picked by hand, never by class'),
                ],
                'sync' => [FeeHead::class, 'applies_to_id', 'applies_to'],
            ],
            // A reason that works as Other asks for a note (front-desk-module.md §4.3).
            'enquiry_reject_reason' => [
                'label' => __('Works as'),
                'helper' => __('Other asks the person to write why'),
                'options' => ['REASON' => __('A reason, nothing more to write'), 'OTHER' => __('Other, a note must be written')],
                'sync' => null,
            ],
            // A decline reason that works as Other asks the desk for a note
            // the parent reads (appointments-plan.md §5.2).
            'appointment_decline_reason' => [
                'label' => __('Works as'),
                'helper' => __('Other asks the person to write why'),
                'options' => ['REASON' => __('A reason, nothing more to write'), 'OTHER' => __('Other, a note must be written')],
                'sync' => null,
            ],
            // An admission visitor can be made an enquiry in one click (§5.1).
            'visit_purpose' => [
                'label' => __('Works as'),
                'helper' => __('An admission visit offers Make an enquiry'),
                'options' => ['ADMISSION' => __('Admission'), 'VISIT' => __('Any other visit')],
                'sync' => null,
            ],
            // Who the visitor is (gate visitor, owner 2026-11-11): a parent
            // is asked for the class, the section and the child - on the
            // Visitor book page and on the gate app alike.
            'visitor_type' => [
                'label' => __('Works as'),
                'helper' => __('A parent is asked for the class, the section and the child'),
                'options' => ['PARENT' => __('Parent - asks for the child'), 'OTHER' => __('Anyone else')],
                'sync' => null,
            ],
            'subject_result' => [
                'label' => __('Works as'),
                'helper' => __('What teachers enter and what the report card shows'),
                'options' => [
                    'MARKS' => __('Marks — entered and reported as marks'),
                    'GRADE' => __('Grade — a grade is given, no marks'),
                    'MARKS_TO_GRADE' => __('Marks → grade — marks entered, grade on the report card'),
                    'MARKS_OR_GRADE' => __('Marks or grade — either for each student, shown as entered'),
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
     * list does the pointing. None now: report card parts used to be held by
     * the kinds in them, until a kind became its own part.
     *
     * @return array<string, string>
     */
    public static function referencedBy(): array
    {
        return [];
    }
}
