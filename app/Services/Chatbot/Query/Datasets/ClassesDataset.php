<?php

namespace App\Services\Chatbot\Query\Datasets;

use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Chatbot\Query\Dataset;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The school's classes and their sections, names only - the whole school,
 * whoever asks (the class list in the system prompt names them anyway). For
 * joining a count to every class-section, including those with nobody in it.
 */
final class ClassesDataset extends Dataset
{
    public function name(): string
    {
        return 'ds_classes';
    }

    /** Any page that lists students by class. */
    public function abilities(): array
    {
        return ['students.view', 'attendance.mark', 'reports.attendance.students', 'fees.collect', 'fees.dues'];
    }

    public function module(): ?string
    {
        return null;
    }

    public function description(): string
    {
        return 'One row per class-section of the school (a class with no sections has one row with section_id NULL).';
    }

    public function columns(): array
    {
        return [
            'class_id' => ['type' => 'int', 'meaning' => 'class_id from the class list'],
            'class_code' => ['type' => 'string', 'meaning' => 'short class code (VI, X...)'],
            'class_name' => ['type' => 'string', 'meaning' => 'class name'],
            'class_order' => ['type' => 'int', 'meaning' => 'the class\'s place in school order, for ORDER BY'],
            'section_id' => ['type' => 'int', 'meaning' => 'section_id from the class list, NULL for a class with no sections'],
            'section_name' => ['type' => 'string', 'meaning' => 'section name'],
        ];
    }

    public function source(User $user): Builder
    {
        // The live sections of each class, so a removed section leaves no
        // empty row behind.
        $sections = DB::table('school_class_section as cs')
            ->join('sections as s', 's.id', '=', 'cs.section_id')
            ->where('cs.school_id', $this->schoolId())
            ->where('cs.academic_session_id', SchoolClass::sectionSessionId())
            ->where('cs.is_active', 1)
            ->whereNull('s.deleted_at')
            ->select(['cs.school_class_id', 's.id', 's.name']);

        // Eloquent for the school scope and soft deletes of the class.
        return SchoolClass::query()
            ->leftJoinSub($sections, 'sec', 'sec.school_class_id', '=', 'school_classes.id')
            ->where('school_classes.is_active', 1)
            ->select([
                'school_classes.id as class_id',
                'school_classes.code as class_code',
                'school_classes.name as class_name',
                'school_classes.sequence as class_order',
                'sec.id as section_id',
                'sec.name as section_name',
            ])
            ->toBase();
    }
}
