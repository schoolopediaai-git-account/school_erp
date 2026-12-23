<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Students whose status is LWTC but who are not on Fees -> LWTC students
 * (owner 2026-11-12). They came in as LWTC from a sheet or old data, so no
 * lwtc_students row was ever opened for them; from now on the Student hook
 * (LwtcService::follow) opens one whatever road the status takes.
 *
 * For each such student: their row is opened (or a closed one reopened),
 * dated the day the student was last saved, nothing due; and their enrolment
 * (this session's, else the latest) goes off the roll as LWTC, its status
 * before kept for Make active again.
 *
 * Resumable: a student who already has an open row is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $students = DB::table('students')
            ->where('status', 'LWTC')
            ->whereNull('deleted_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('lwtc_students as l')
                ->whereColumn('l.student_id', 'students.id')
                ->whereNull('l.reactivated_at'))
            ->orderBy('id')
            ->get(['id', 'school_id', 'updated_at', 'created_at']);

        $now = now();

        foreach ($students as $student) {
            DB::transaction(function () use ($student, $now) {
                $enrollment = DB::table('enrollments as e')
                    ->leftJoin('academic_sessions as s', 's.id', '=', 'e.academic_session_id')
                    ->where('e.student_id', $student->id)
                    ->orderByRaw('COALESCE(s.is_current, 0) DESC')
                    ->orderByDesc('e.academic_session_id')
                    ->orderByDesc('e.id')
                    ->first(['e.id', 'e.status']);

                $values = [
                    'marked_on' => substr((string) ($student->updated_at ?? $student->created_at ?? $now), 0, 10),
                    'marked_by' => null,
                    'previous_status_id' => null,
                    'enrollment_id' => $enrollment?->id,
                    'previous_enrollment_status' => $enrollment !== null && $enrollment->status !== 'LWTC' ? $enrollment->status : null,
                    'note' => null,
                    'reactivated_at' => null,
                    'reactivated_by' => null,
                    'updated_at' => $now,
                ];

                $existing = DB::table('lwtc_students')
                    ->where('school_id', $student->school_id)
                    ->where('student_id', $student->id)
                    ->value('id');

                if ($existing !== null) {
                    DB::table('lwtc_students')->where('id', $existing)->update($values);
                } else {
                    DB::table('lwtc_students')->insert($values + [
                        'school_id' => $student->school_id,
                        'student_id' => $student->id,
                        'due_amount' => 0,
                        'created_at' => $now,
                    ]);
                }

                if ($enrollment !== null && $enrollment->status !== 'LWTC') {
                    DB::table('enrollments')->where('id', $enrollment->id)->update(['status' => 'LWTC', 'updated_at' => $now]);
                }
            });
        }
    }

    public function down(): void
    {
        // Data only: the rows stay, as Mark as LWTC would have left them.
    }
};
