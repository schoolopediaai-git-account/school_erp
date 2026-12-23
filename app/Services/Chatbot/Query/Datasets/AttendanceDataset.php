<?php

namespace App\Services\Chatbot\Query\Datasets;

use App\Models\User;
use App\Services\Chatbot\Query\Dataset;
use Illuminate\Database\Query\Builder;

/**
 * Students' daily attendance marks this session, one row per student per
 * marked day, for the students on the roll in the classes this person may
 * see - what the attendance register and its reports show.
 *
 * The abilities are the attendance intents' (IntentCatalogue): marking
 * (attendance.mark) or reading the reports (reports.attendance.students).
 */
final class AttendanceDataset extends Dataset
{
    public function name(): string
    {
        return 'ds_attendance';
    }

    public function abilities(): array
    {
        return ['attendance.mark', 'reports.attendance.students'];
    }

    public function module(): ?string
    {
        return 'attendance';
    }

    public function description(): string
    {
        return 'One row per student per marked school day this session. A day with no row was not marked.';
    }

    public function columns(): array
    {
        return [
            'student_id' => ['type' => 'int', 'meaning' => 'the student\'s id (ds_students.student_id)'],
            'name' => ['type' => 'string', 'meaning' => 'student\'s full name'],
            'is_rte' => ['type' => 'bool', 'meaning' => '1 when admitted under RTE'],
            'class_id' => ['type' => 'int', 'meaning' => 'class_id from the class list'],
            'class_name' => ['type' => 'string', 'meaning' => 'class name'],
            'class_order' => ['type' => 'int', 'meaning' => 'the class\'s place in school order, for ORDER BY'],
            'section_id' => ['type' => 'int', 'meaning' => 'section_id from the class list'],
            'section_name' => ['type' => 'string', 'meaning' => 'section name'],
            'roll_no' => ['type' => 'string', 'meaning' => 'roll number in the section'],
            'gender' => ['type' => 'string', 'meaning' => 'M boy, F girl, O other'],
            'date' => ['type' => 'date', 'meaning' => 'the day marked'],
            'status' => ['type' => 'string', 'meaning' => 'P present, A absent, L late, H half day, LV leave, PL preparation leave'],
            'remark' => ['type' => 'string', 'meaning' => 'the teacher\'s note for the day, if any'],
        ];
    }

    public function source(User $user): Builder
    {
        return $this->rollFor($user)
            ->join('student_attendances as a', function ($join) {
                $join->on('a.student_id', '=', 'enrollments.student_id')
                    ->on('a.academic_session_id', '=', 'enrollments.academic_session_id');
            })
            ->where('a.school_id', $this->schoolId())
            ->leftJoin('lookups as g', 'g.id', '=', 'st.gender_id')
            ->select([
                'st.id as student_id',
                $this->studentName(),
                $this->isRte(),
                'c.id as class_id',
                'c.name as class_name',
                'c.sequence as class_order',
                'sec.id as section_id',
                'sec.name as section_name',
                'enrollments.roll_no',
                'g.code as gender',
                'a.date',
                'a.status',
                'a.remark',
            ])
            ->toBase();
    }
}
