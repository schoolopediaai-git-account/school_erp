<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Student;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Students\MissingFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Students -> Incomplete data: which details are missing, from whom, and
 * filling them in (ADR-002 - the screen holds filters and calls this).
 *
 * Who is counted: the students **on the roll** of the session being worked
 * in - a live record (not removed), an ACTIVE enrolment this session, and a
 * student status that works as Active. A pupil who has left with a TC
 * (status Transferred, enrolment LEFT) or been marked Inactive is off every
 * register and roll call, and a gap in their record is not work for the
 * office today; counting them would keep the numbers from ever reaching
 * zero. It is the same rule the attendance register and marks entry use.
 *
 * A teacher counts only the class-sections they teach (TeachingScope).
 */
class IncompleteDataService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly StudentService $students,
        private readonly LookupCatalogue $catalogue,
    ) {}

    /**
     * The roll this person may see, as students joined to their enrolment of
     * this session (`enrollments`), narrowed to a class and a section.
     *
     * @return Builder<Student>
     */
    public function roll(?User $for, ?int $classId = null, ?int $sectionId = null): Builder
    {
        $sessionId = $this->context->sessionId();

        $query = Student::query()
            ->join('enrollments', 'enrollments.student_id', '=', 'students.id')
            ->where('enrollments.academic_session_id', $sessionId ?? 0)
            ->where('enrollments.status', 'ACTIVE')
            ->where('students.status', 'ACTIVE')
            ->when($classId, fn (Builder $q) => $q->where('enrollments.school_class_id', $classId))
            ->when($classId && $sectionId, fn (Builder $q) => $q->where('enrollments.section_id', $sectionId));

        /** @var Builder<Student> */
        return app(TeachingScope::class)->onEnrollments($query, $for, $sessionId, 'enrollments');
    }

    /**
     * How many are on the roll, class by class - what every count on the
     * page is out of.
     *
     * @return array<int, int> class id => students
     */
    public function rollCounts(?User $for, ?int $classId = null, ?int $sectionId = null): array
    {
        return $this->roll($for, $classId, $sectionId)
            ->toBase()
            ->selectRaw('enrollments.school_class_id as class_id, count(*) as students')
            ->groupBy('enrollments.school_class_id')
            ->pluck('students', 'class_id')
            ->mapWithKeys(fn ($n, $class) => [(int) $class => (int) $n])
            ->all();
    }

    /**
     * How many on the roll lack each detail, class by class: one grouped
     * count per detail, never one per cell.
     *
     * @return array<string, array<int, int>> field => class id => students missing it
     */
    public function counts(?User $for, ?int $classId = null, ?int $sectionId = null): array
    {
        $counts = [];

        foreach (MissingFields::keys() as $key) {
            $counts[$key] = MissingFields::whereBlank($this->roll($for, $classId, $sectionId), $key)
                ->toBase()
                ->selectRaw('enrollments.school_class_id as class_id, count(*) as missing')
                ->groupBy('enrollments.school_class_id')
                ->pluck('missing', 'class_id')
                ->mapWithKeys(fn ($n, $class) => [(int) $class => (int) $n])
                ->all();
        }

        return $counts;
    }

    /**
     * The students missing one detail - and those whose ids are in $keep,
     * already filled on this visit, so a row does not vanish from under
     * the clerk the moment it is saved.
     *
     * @param  list<int>  $keep
     * @return Builder<Student>
     */
    public function missing(string $field, ?User $for, ?int $classId = null, ?int $sectionId = null, string $search = '', array $keep = []): Builder
    {
        return $this->roll($for, $classId, $sectionId)
            ->where(fn (Builder $q) => MissingFields::whereBlank($q, $field)
                ->when($keep !== [], fn (Builder $w) => $w->orWhereIn('students.id', $keep)))
            ->search($search)
            ->select('students.*')
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'father', 'mother', 'guardians', 'photo'])
            ->orderBy('enrollments.school_class_id')
            ->orderBy('enrollments.section_id')
            // Roll numbers are text ("12", "12A"): by length first, so 9
            // comes before 10; no roll number sinks to the end of the section.
            ->orderByRaw('enrollments.roll_no IS NULL, LENGTH(enrollments.roll_no), enrollments.roll_no')
            ->orderBy('students.first_name')
            ->orderBy('students.last_name');
    }

    /**
     * Fill one part of one detail (the address has two) through
     * StudentService, so the audit trail and updated_by are the same as a
     * change made on the form. The value has been validated by the caller
     * with MissingFields::rules().
     */
    public function fill(Student $student, string $field, string $part, ?string $value, ?int $userId = null): Student
    {
        $spec = MissingFields::get($field)['parts'][$part] ?? null;

        if ($spec === null) {
            throw new DomainRefusal(__('That detail cannot be filled in here.'));
        }

        return $this->students->updateDetails($student, [$spec['send'] => $value], $userId);
    }

    /**
     * The student's photograph, through the same upload path as the
     * Documents step of the form: WebP on the private disk.
     */
    public function attachPhoto(Student $student, UploadedFile $file, ?int $userId = null): void
    {
        $type = $this->catalogue->firstMappedTo('student_document_type', 'PHOTO');

        if ($type === null) {
            throw new DomainRefusal(__('No document type works as the student’s photograph. Add one on Master lists → Student document types first.'));
        }

        DB::transaction(function () use ($student, $type, $file, $userId) {
            $this->students->attachDocument($student, $type, $file, $userId);
            $student->update(['updated_by' => $userId]);
        });
    }
}
