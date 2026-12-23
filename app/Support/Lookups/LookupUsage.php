<?php

namespace App\Support\Lookups;

use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Cheque;
use App\Models\Accounts\Ledger;
use App\Models\CharacterCertificate;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\FeeConcession;
use App\Models\FeeHead;
use App\Models\FeeReceipt;
use App\Models\Guardian;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\Library\LibraryBook;
use App\Models\Lookup;
use App\Models\Payroll\PayrollLine;
use App\Models\Room;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\StaffDocument;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which columns point at which vocabulary (ADR-017).
 *
 * A master screen that lets somebody delete "OBC" while four hundred students
 * hold it is not a master screen, it is a way to lose data. This is the map
 * that makes the refusal possible - and the place a new module adds itself when
 * it starts using a vocabulary.
 */
class LookupUsage
{
    /** @return array<string, list<array{0: class-string|string, 1: string}>> a model, or a plain table */
    public static function map(): array
    {
        return [
            // Staff only
            'designation' => [[Staff::class, 'designation_id']],
            'department' => [[Staff::class, 'department_id'], [StockEntry::class, 'department_id']],
            'employment_type' => [[Staff::class, 'employment_type_id']],
            'qualification' => [[Staff::class, 'highest_qualification_id'], [Guardian::class, 'qualification_id']],
            'marital_status' => [[Staff::class, 'marital_status_id']],

            // Both populations
            'gender' => [[Student::class, 'gender_id'], [Staff::class, 'gender_id']],
            'blood_group' => [[Student::class, 'blood_group_id'], [Staff::class, 'blood_group_id']],
            'category' => [[Student::class, 'category_id'], [Staff::class, 'category_id'], ['fee_structure_scopes', 'category_id']],
            'religion' => [[Student::class, 'religion_id'], [Staff::class, 'religion_id']],
            'nationality' => [[Student::class, 'nationality_id'], [Staff::class, 'nationality_id']],
            'relationship' => [
                [Student::class, 'emergency_relationship_id'],
                [Staff::class, 'emergency_relationship_id'],
                [Guardian::class, 'relationship_id'],
            ],
            'state' => [
                [School::class, 'state_id'],
                [Student::class, 'permanent_state_id'],
                [Staff::class, 'current_state_id'],
                [Staff::class, 'permanent_state_id'],
            ],
            'board' => [[School::class, 'board_id'], [Student::class, 'prev_board_id']],

            // Students only
            'stream' => [[SchoolClass::class, 'stream_id'], [Enrollment::class, 'stream_id'], ['fee_structure_scopes', 'stream_id']],
            'house' => [[Enrollment::class, 'house_id']],
            'concession_type' => [[Student::class, 'concession_type_id']],
            'admission_type' => [[Student::class, 'admission_type_id']],
            'student_status' => [[Student::class, 'status_id']],
            'student_document_type' => [[StudentDocument::class, 'type_id']],
            'conduct' => [[CharacterCertificate::class, 'conduct_id']],

            // Staff
            'staff_status' => [[Staff::class, 'status_id']],
            'staff_document_type' => [[StaffDocument::class, 'type_id']],

            // Exams and timetable
            'exam_kind' => [[Exam::class, 'kind_id']],
            'exam_term' => [[Exam::class, 'term_id']],
            'mark_part' => [[ExamComponent::class, 'part_id']],
            'room_kind' => [[Room::class, 'kind_id'], ['class_subject', 'room_kind_id']],

            // Students only
            'mother_tongue' => [[Student::class, 'mother_tongue_id']],

            // Subjects
            'subject_kind' => [[Subject::class, 'kind_id']],
            'subject_source' => [[Subject::class, 'source_id']],
            'subject_exam_type' => [[Subject::class, 'exam_type_id']],
            'subject_result' => [[Subject::class, 'result_id']],

            // Fees
            'fee_head_kind' => [[FeeHead::class, 'kind_id']],
            'fee_applies_to' => [[FeeHead::class, 'applies_to_id']],
            'payment_mode' => [[FeeReceipt::class, 'mode_id']],
            'concession_reason' => [[FeeConcession::class, 'reason_id']],

            // Library
            'library_category' => [[LibraryBook::class, 'category_id']],
            'library_language' => [[LibraryBook::class, 'language_id']],

            // Inventory
            'inventory_writeoff_reason' => [[StockEntryLine::class, 'reason_id']],

            // Accounts: what a company is.
            'account_company_kind' => [[AccountCompany::class, 'kind_id']],

            // Accounts: every place a bank is picked.
            'bank' => [
                [Cheque::class, 'bank_id'],
                [FeeReceipt::class, 'bank_id'],
                [Ledger::class, 'bank_id'],
                [Staff::class, 'bank_id'],
                [PayrollLine::class, 'bank_id'],
            ],

            // Front desk (front-desk-module.md §8)
            'enquiry_source' => [['admission_enquiries', 'source_id']],
            'enquiry_reference' => [['admission_enquiries', 'reference_id']],
            'enquiry_reject_reason' => [['admission_enquiries', 'reject_reason_id']],
            'followup_mode' => [['admission_enquiry_follow_ups', 'mode_id']],
            'visit_purpose' => [['visitors', 'purpose_id']],
            'visitor_type' => [['visitors', 'visitor_type_id']],
            'complaint_type' => [['complaints', 'type_id']],
            'complaint_source' => [['complaints', 'source_id']],
            // Parent appointments (appointments-plan.md §9)
            'appointment_with' => [['appointments', 'meet_with_id']],
            'appointment_slot' => [['appointments', 'slot_id']],
            'appointment_decline_reason' => [['appointments', 'decline_reason_id']],
        ];
    }

    /**
     * Every row of a model - removed ones and other sessions' - or of a plain
     * table. scope-exempt: a value held by any record at all must not be
     * deleted from under it.
     */
    private static function query(string $model): Builder|\Illuminate\Database\Query\Builder
    {
        return class_exists($model) ? $model::query()->withoutGlobalScopes() : DB::table($model);
    }

    /** How many records hold this value, soft-deleted ones included. */
    public static function count(Lookup $lookup): int
    {
        $total = 0;

        foreach (self::map()[$lookup->type] ?? [] as [$model, $column]) {
            // Without scopes: a removed student still holds their category, and
            // restoring them must not resolve to a value that was deleted
            // while they were away. Last year's exams hold their kind too.
            $total += self::query($model)->where($column, $lookup->id)->count();
        }

        // A list other lists point at by code: held by every value pointing at it.
        if ($by = LookupBehaviours::referencedBy()[$lookup->type] ?? null) {
            $total += Lookup::where('type', $by)->where('maps_to', $lookup->code)->count();
        }

        return $total;
    }

    /**
     * The same count for a whole type at once, so a list of forty values does
     * not fire eighty queries.
     *
     * @return array<int, int> keyed by lookup id
     */
    public static function countsFor(string $type): array
    {
        $counts = [];

        foreach (self::map()[$type] ?? [] as [$model, $column]) {
            $rows = self::query($model)
                ->whereNotNull($column)
                ->select($column, DB::raw('count(*) as aggregate'))
                ->groupBy($column)
                ->pluck('aggregate', $column);

            foreach ($rows as $id => $count) {
                $counts[(int) $id] = ($counts[(int) $id] ?? 0) + (int) $count;
            }
        }

        if ($by = LookupBehaviours::referencedBy()[$type] ?? null) {
            $ids = Lookup::where('type', $type)->pluck('id', 'code');

            foreach (Lookup::where('type', $by)->whereNotNull('maps_to')->groupBy('maps_to')
                ->select('maps_to', DB::raw('count(*) as aggregate'))->pluck('aggregate', 'maps_to') as $code => $count) {
                // Codes repeat across schools; each school's value counts its own.
                foreach (Lookup::where('type', $type)->where('code', $code)->pluck('id') as $id) {
                    $counts[$id] = ($counts[$id] ?? 0) + (int) $count;
                }
            }
        }

        return $counts;
    }
}
