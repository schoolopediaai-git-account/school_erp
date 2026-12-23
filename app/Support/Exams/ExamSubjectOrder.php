<?php

namespace App\Support\Exams;

use App\Models\Exam;
use App\Models\ExamClassSubject;
use App\Models\ExamSubject;
use App\Models\Subject;
use App\Services\ExamService;
use App\Services\ExamSubjectListService;

/**
 * The order of a class's subjects on everything an exam prints: the class's
 * list on Exams -> Exam subjects, in its order (owner, 2026-12-05). A subject
 * not on the list comes after, in its paper's order, then the Subjects
 * list's.
 *
 * One exam keeping its own subjects (set for that exam only, or kept once
 * its marks were entered) prints its own list, in its own order - as Exam
 * subjects shows that exam - so the register and that page always match.
 *
 * Read a class's places once with places(), then sort with key().
 */
final class ExamSubjectOrder
{
    /**
     * subject id => its place on the class's Exam subjects list (1 first),
     * as the page lists it. Empty when the class has no list.
     *
     * @return array<int, int>
     */
    public function places(int $classId, int $sessionId, ?Exam $exam = null): array
    {
        // An exam with its own list: its papers, in their order.
        if ($exam && app(ExamSubjectListService::class)->keepsOwn($exam, $classId)) {
            return [];
        }

        return ExamClassSubject::query()
            ->with('subject')
            ->where('academic_session_id', $sessionId)
            ->where('school_class_id', $classId)
            ->get()
            ->filter(fn (ExamClassSubject $entry) => $entry->subject !== null)
            ->sortBy(fn (ExamClassSubject $entry) => [
                $entry->sort_order ?? PHP_INT_MAX,
                (int) $entry->subject->sort_order,
                $entry->subject->name,
            ])
            ->values()
            ->mapWithKeys(fn (ExamClassSubject $entry, int $i) => [(int) $entry->subject_id => $i + 1])
            ->all();
    }

    /**
     * @param  array<int, int>  $places  from places()
     * @return list<int|string>
     */
    public static function key(array $places, ?ExamSubject $paper, Subject $subject): array
    {
        return [
            isset($places[$subject->id]) ? 0 : 1,
            $places[$subject->id] ?? PHP_INT_MAX,
            ...ExamService::placing($paper, $subject),
        ];
    }

    /**
     * Whether the subject is shown for the class: on its list, or any subject
     * when the class has no list.
     *
     * @param  array<int, int>  $places  from places()
     */
    public static function listed(array $places, int $subjectId): bool
    {
        return $places === [] || isset($places[$subjectId]);
    }
}
