<?php

namespace App\Services\Chatbot\Query\Datasets;

use App\Models\User;
use App\Services\Chatbot\Query\Dataset;
use Illuminate\Database\Query\Builder;

/**
 * The students on the roll this session, one row each, in the classes this
 * person may see - the Students page's list (students.view).
 */
final class StudentsDataset extends Dataset
{
    public function name(): string
    {
        return 'ds_students';
    }

    public function abilities(): array
    {
        return ['students.view'];
    }

    public function module(): ?string
    {
        return 'students';
    }

    public function description(): string
    {
        return 'One row per student on the roll this session (active; not removed, not LWTC, not left with a TC).';
    }

    public function columns(): array
    {
        return [
            'student_id' => ['type' => 'int', 'meaning' => 'the student\'s id'],
            'admission_no' => ['type' => 'string', 'meaning' => 'admission number'],
            'name' => ['type' => 'string', 'meaning' => 'full name'],
            'gender' => ['type' => 'string', 'meaning' => 'M boy, F girl, O other'],
            'dob' => ['type' => 'date', 'meaning' => 'date of birth'],
            'admission_date' => ['type' => 'date', 'meaning' => 'date of admission'],
            'is_rte' => ['type' => 'bool', 'meaning' => '1 when admitted under RTE'],
            'class_id' => ['type' => 'int', 'meaning' => 'class_id from the class list'],
            'class_name' => ['type' => 'string', 'meaning' => 'class name'],
            'class_order' => ['type' => 'int', 'meaning' => 'the class\'s place in school order, for ORDER BY'],
            'section_id' => ['type' => 'int', 'meaning' => 'section_id from the class list'],
            'section_name' => ['type' => 'string', 'meaning' => 'section name'],
            'roll_no' => ['type' => 'string', 'meaning' => 'roll number in the section'],
            'category' => ['type' => 'string', 'meaning' => 'category name (General, OBC, SC, ST...)'],
            'house' => ['type' => 'string', 'meaning' => 'house name'],
        ];
    }

    public function source(User $user): Builder
    {
        return $this->rollFor($user)
            ->leftJoin('lookups as g', 'g.id', '=', 'st.gender_id')
            ->leftJoin('lookups as cat', 'cat.id', '=', 'st.category_id')
            ->leftJoin('lookups as h', 'h.id', '=', 'enrollments.house_id')
            ->select([
                'st.id as student_id',
                'st.admission_no',
                $this->studentName(),
                'g.code as gender',
                'st.dob',
                'st.admission_date',
                $this->isRte(),
                'c.id as class_id',
                'c.name as class_name',
                'c.sequence as class_order',
                'sec.id as section_id',
                'sec.name as section_name',
                'enrollments.roll_no',
                'cat.name as category',
                'h.name as house',
            ])
            ->toBase();
    }
}
