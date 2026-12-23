<?php

namespace App\Services\Chatbot;

use App\Models\Enrollment;
use App\Models\Student;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Finds a student by a typed name - only among the students the asking
 * person may see (TeachingScope), enrolled in the session they are working
 * in. A student outside that scope is never matched, so "not found" says
 * nothing about whether such a child exists elsewhere in the school.
 *
 * Fuzzy, because names are typed fast and spelt many ways: an exact word
 * scores 1, one edit away 0.8, two edits away (long names) 0.6.
 */
final class StudentFinder
{
    public function __construct(
        private readonly TeachingScope $scope,
        private readonly SchoolContext $context,
    ) {}

    /**
     * The best-matching students - one when the name is clear, several when
     * it is not, none when nobody in scope is close.
     *
     * @param  list<string>  $words
     * @return array{students: Collection<int, Student>, matched: list<string>}
     */
    public function find(User $user, array $words, ?int $classId = null, ?int $sectionId = null): array
    {
        $words = array_values(array_filter($words, fn (string $w) => mb_strlen($w) >= 2));

        if ($words === []) {
            return ['students' => collect(), 'matched' => []];
        }

        $candidates = $this->query($user)
            ->where(function (Builder $q) use ($words) {
                foreach ($words as $word) {
                    $first = mb_substr($word, 0, 1).'%';
                    $q->orWhere('first_name', 'like', $first)
                        ->orWhere('last_name', 'like', $first)
                        ->orWhere('middle_name', 'like', $first);
                }
            })
            ->limit(2000)
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'admission_no', 'school_id']);

        $best = 0.0;
        $scored = [];

        foreach ($candidates as $student) {
            $parts = array_values(array_filter(array_map(
                fn ($p) => mb_strtolower((string) $p),
                [$student->first_name, $student->middle_name, $student->last_name],
            )));
            $score = 0.0;
            $matched = [];

            foreach ($words as $word) {
                $hit = 0.0;

                foreach ($parts as $part) {
                    $hit = max($hit, $this->similarity($word, $part));
                }

                if ($hit > 0) {
                    $score += $hit;
                    $matched[] = $word;
                }
            }

            if ($score > 0) {
                $scored[] = [$student, $score, $matched];
                $best = max($best, $score);
            }
        }

        $top = array_values(array_filter($scored, fn ($row) => $row[1] >= $best - 0.001));
        $students = collect(array_column($top, 0));

        if ($students->count() > 1 && $classId !== null) {
            $inClass = $this->enrolledIn($students->pluck('id')->all(), $classId, $sectionId);
            $narrowed = $students->filter(fn (Student $s) => in_array($s->id, $inClass, true))->values();
            $students = $narrowed->isNotEmpty() ? $narrowed : $students;
        }

        return ['students' => $students->values(), 'matched' => $top[0][2] ?? []];
    }

    /**
     * The students whose admission number is exactly one of these - "whose
     * admission number is 889909" - among the ones this person may see.
     *
     * @param  list<string>  $numbers
     * @return Collection<int, Student>
     */
    public function byNumber(User $user, array $numbers): Collection
    {
        if ($numbers === []) {
            return collect();
        }

        return $this->query($user)->whereIn('admission_no', $numbers)->limit(8)->get();
    }

    /** The student, if this person may see them now - for a choice coming back by key. */
    public function allowed(User $user, int $studentId): ?Student
    {
        return $this->query($user)->whereKey($studentId)->first();
    }

    /** This session's enrolment of a student, with class and section. */
    public function enrollment(Student $student): ?Enrollment
    {
        return Enrollment::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('student_id', $student->id)
            ->with(['schoolClass', 'section'])
            ->latest('id')
            ->first();
    }

    /** "Rahul Sharma (VI-A, roll 12)" - what a "Which one?" choice reads. */
    public function label(Student $student): string
    {
        $enrollment = $this->enrollment($student);
        $class = $enrollment ? str_replace(' / ', '-', $enrollment->classLabel()) : '—';
        $roll = $enrollment?->roll_no;

        return $student->fullName().' ('.$class.($roll ? ', roll '.$roll : '').')';
    }

    /** @return Builder<Student> */
    private function query(User $user): Builder
    {
        $sessionId = $this->context->sessionId();

        /** @var Builder<Student> $query */
        $query = $this->scope->onStudents(
            Student::query()->whereHas('enrollments', fn (Builder $e) => $e->where('academic_session_id', $sessionId)),
            $user,
            $sessionId,
        );

        return $query;
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function enrolledIn(array $ids, int $classId, ?int $sectionId): array
    {
        return Enrollment::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->whereIn('student_id', $ids)
            ->where('school_class_id', $classId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function similarity(string $word, string $part): float
    {
        if ($word === $part) {
            return 1.0;
        }

        $length = min(mb_strlen($word), mb_strlen($part));

        if ($length < 4) {
            return 0.0;
        }

        $distance = levenshtein($word, $part);

        return match (true) {
            $distance <= 1 => 0.8,
            $distance <= 2 && $length >= 6 => 0.6,
            default => 0.0,
        };
    }
}
