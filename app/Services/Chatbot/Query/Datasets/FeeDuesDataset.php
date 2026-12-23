<?php

namespace App\Services\Chatbot\Query\Datasets;

use App\Models\FeeDemand;
use App\Models\User;
use App\Services\Chatbot\Query\Dataset;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What each student still owes, one row per bill line (a fee head's
 * instalment), read the way Fees -> Dues reads it (FeeReportService::
 * owing): this session's OPEN demands, each one's balance the sum of its
 * posted ledger entries (charges, fines, payments, waivers, reversals),
 * only lines with something left to pay.
 *
 * Like that screen it shows fines that have been posted, not fines that
 * have merely accrued (fees:accrue posts them daily). Unlike it, the rows are
 * kept to students on the roll (Enrollment::onRoll) - LWTC students' dues
 * live on their own list (Student fees -> LWTC students) - and to the classes
 * this person may see (TeachingScope: a teacher role given fee pages sees
 * only their own classes, every other staff role sees all).
 */
final class FeeDuesDataset extends Dataset
{
    public function name(): string
    {
        return 'ds_fee_dues';
    }

    public function abilities(): array
    {
        return ['fees.collect', 'fees.dues'];
    }

    public function module(): ?string
    {
        return 'fees';
    }

    public function description(): string
    {
        return 'One row per unpaid bill line (fee head and instalment) of a student on the roll this session, with what is still to pay. A student who owes nothing has no row.';
    }

    public function columns(): array
    {
        return [
            'student_id' => ['type' => 'int', 'meaning' => 'the student\'s id (ds_students.student_id)'],
            'name' => ['type' => 'string', 'meaning' => 'student\'s full name'],
            'admission_no' => ['type' => 'string', 'meaning' => 'admission number'],
            'is_rte' => ['type' => 'bool', 'meaning' => '1 when admitted under RTE'],
            'class_id' => ['type' => 'int', 'meaning' => 'class_id from the class list'],
            'class_name' => ['type' => 'string', 'meaning' => 'class name'],
            'class_order' => ['type' => 'int', 'meaning' => 'the class\'s place in school order, for ORDER BY'],
            'section_id' => ['type' => 'int', 'meaning' => 'section_id from the class list'],
            'section_name' => ['type' => 'string', 'meaning' => 'section name'],
            'roll_no' => ['type' => 'string', 'meaning' => 'roll number in the section'],
            'fee_head' => ['type' => 'string', 'meaning' => 'the fee head (Tuition fee, Transport fee...)'],
            'instalment' => ['type' => 'string', 'meaning' => 'the instalment\'s name (April-June, One-time...)'],
            'instalment_no' => ['type' => 'int', 'meaning' => 'the instalment\'s number in the plan, 1 first'],
            'due_date' => ['type' => 'date', 'meaning' => 'the day this line falls due'],
            'amount' => ['type' => 'decimal', 'meaning' => 'the line\'s billed amount in rupees'],
            'balance' => ['type' => 'decimal', 'meaning' => 'still to pay on this line in rupees, posted late fee included'],
            'is_overdue' => ['type' => 'bool', 'meaning' => '1 when the due date has passed (before today)'],
        ];
    }

    public function source(User $user): Builder
    {
        // Balance per bill line, once, in the database - as FeeReportService
        // works it out. One grouped scan of the ledger: on ~90k entries that
        // is 2-3 s on the dev machine, inside the 5 s limit; a covering index
        // (fee_demand_id, amount) would make it near instant.
        $balances = DB::table('fee_ledger_entries')
            ->select('fee_demand_id', DB::raw('SUM(amount) as balance'))
            ->where('school_id', $this->schoolId())
            ->whereNotNull('fee_demand_id')
            ->groupBy('fee_demand_id');

        $today = now()->toDateString();

        return $this->rollFor($user)
            ->join('fee_demands as d', function ($join) {
                $join->on('d.student_id', '=', 'enrollments.student_id')
                    ->on('d.academic_session_id', '=', 'enrollments.academic_session_id');
            })
            ->joinSub($balances, 'b', 'b.fee_demand_id', '=', 'd.id')
            ->leftJoin('fee_heads as fh', 'fh.id', '=', 'd.fee_head_id')
            ->leftJoin('fee_plan_instalments as fpi', 'fpi.id', '=', 'd.fee_plan_instalment_id')
            ->where('d.school_id', $this->schoolId())
            ->where('d.status', FeeDemand::OPEN)
            ->where('b.balance', '>', 0)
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
                'enrollments.roll_no',
                'fh.name as fee_head',
                DB::raw("COALESCE(fpi.name, CONCAT('Instalment ', d.instalment_seq)) as instalment"),
                'd.instalment_seq as instalment_no',
                'd.due_date',
                'd.gross_amount as amount',
                'b.balance',
            ])
            ->selectRaw('CASE WHEN d.due_date < ? THEN 1 ELSE 0 END as is_overdue', [$today])
            ->toBase();
    }
}
