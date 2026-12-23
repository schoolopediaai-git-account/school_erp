<?php

namespace App\Services\Chatbot\Query\Datasets;

use App\Models\User;
use App\Services\Chatbot\Query\Dataset;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Students who left without a TC and what each one owes (chatbot-rag-plan.md
 * §17.1), read the way Student fees -> LWTC students reads it (LwtcListQuery):
 * one row per open LWTC record (not made active again) of a student not
 * removed, the due typed by hand, what was received on receipts that are not
 * cancelled, and the difference as the balance. Nothing here is stored as a
 * balance (ADR-009) - it is worked out the same way on every read.
 *
 * The class and section are the student's enrolment in this session, as on
 * that screen; a student with no enrolment this session still has a row,
 * with them empty.
 *
 * The whole school for anyone with the LWTC students page (students.lwtc):
 * that page has no class limit, so neither has this. Normal fee dues
 * (ds_fee_dues) stay on-roll only.
 */
final class LwtcDuesDataset extends Dataset
{
    public function name(): string
    {
        return 'ds_lwtc_dues';
    }

    public function abilities(): array
    {
        return ['students.lwtc'];
    }

    /** The LWTC students page's licence module: students.* abilities (LicenseModules::MAP). */
    public function module(): ?string
    {
        return 'students';
    }

    public function description(): string
    {
        return 'One row per student marked LWTC (left without a TC) who has not been made active again, with the due typed by the school, the money received against it and what is still to pay. These students are not on ds_students or ds_fee_dues.';
    }

    public function columns(): array
    {
        return [
            'student_id' => ['type' => 'int', 'meaning' => 'the student\'s id'],
            'name' => ['type' => 'string', 'meaning' => 'student\'s full name'],
            'admission_no' => ['type' => 'string', 'meaning' => 'admission number'],
            'is_rte' => ['type' => 'bool', 'meaning' => '1 when admitted under RTE'],
            'class_id' => ['type' => 'int', 'meaning' => 'class_id from the class list, this session (empty when not enrolled this session)'],
            'class_name' => ['type' => 'string', 'meaning' => 'class name this session'],
            'class_order' => ['type' => 'int', 'meaning' => 'the class\'s place in school order, for ORDER BY'],
            'section_id' => ['type' => 'int', 'meaning' => 'section_id from the class list, this session'],
            'section_name' => ['type' => 'string', 'meaning' => 'section name this session'],
            'roll_no' => ['type' => 'string', 'meaning' => 'roll number in the section this session'],
            'due' => ['type' => 'decimal', 'meaning' => 'the due the school typed for this student, in rupees'],
            'received' => ['type' => 'decimal', 'meaning' => 'money received against the due in rupees, cancelled receipts left out'],
            'balance' => ['type' => 'decimal', 'meaning' => 'due less received, in rupees'],
            'marked_on' => ['type' => 'date', 'meaning' => 'the day the student was marked LWTC'],
        ];
    }

    public function source(User $user): Builder
    {
        $received = DB::table('lwtc_receipts')
            ->select('lwtc_student_id', DB::raw('SUM(amount) as received'))
            ->where('school_id', $this->schoolId())
            ->whereNull('cancelled_at')
            ->groupBy('lwtc_student_id');

        $sessionId = $this->sessionId();

        return DB::table('lwtc_students as l')
            ->join('students as st', 'st.id', '=', 'l.student_id')
            ->leftJoinSub($received, 'r', 'r.lwtc_student_id', '=', 'l.id')
            ->leftJoin('enrollments as e', function ($join) use ($sessionId) {
                $join->on('e.student_id', '=', 'l.student_id')
                    ->where('e.academic_session_id', '=', $sessionId);
            })
            ->leftJoin('school_classes as c', 'c.id', '=', 'e.school_class_id')
            ->leftJoin('sections as sec', 'sec.id', '=', 'e.section_id')
            ->where('l.school_id', $this->schoolId())
            ->whereNull('l.reactivated_at')
            ->where('st.school_id', $this->schoolId())
            ->whereNull('st.deleted_at')
            ->select([
                'st.id as student_id',
                $this->studentName(),
                'st.admission_no',
                $this->isRte(),
                'c.id as class_id',
                'c.name as class_name',
                'c.sequence as class_order',
                'sec.id as section_id',
                'sec.name as section_name',
                'e.roll_no',
                'l.due_amount as due',
                DB::raw('CAST(COALESCE(r.received, 0) AS DECIMAL(12,2)) as received'),
                DB::raw('CAST(l.due_amount - COALESCE(r.received, 0) AS DECIMAL(12,2)) as balance'),
                'l.marked_on',
            ]);
    }
}
