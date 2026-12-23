<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamAttendance;
use App\Models\ExamSubject;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Exam attendance (M11-04): who sat each paper. The one writer of
 * `exam_attendances`.
 *
 * **No screen takes it any more** (owner, 2026-09-23: a school does not
 * take attendance separately at an exam - an absence is typed as A / AB on
 * Marks entry). What stays is what Seat plan reads from here: which papers
 * are sat on a day, and by whom (days(), sheets()).
 *
 *   - **which papers.** Those of an exam whose date sheet is out, on the day
 *     they are sat - never ahead of it;
 *   - **which students.** The same list marks entry uses: the section's
 *     active students, and for an optional subject only those who chose it;
 *   - **who.** Anybody allowed `exams.attendance` - an invigilator need not
 *     teach the subject;
 *   - **what it changes.** Nothing by itself. Marks entry flags the absent
 *     and offers to put AB in their papers; the mark stays the teacher's.
 */
class ExamAttendanceService
{
    public function __construct(
        private readonly ExamService $exams,
        private readonly MarkEntryService $entry,
        private readonly AttendanceService $attendance,
    ) {}

    /** @return Collection<int, Exam> this session's exams with the date sheet out, latest first */
    public function exams(): Collection
    {
        return $this->entry->exams();
    }

    /** @return Collection<int, string> the days an exam's papers are sat, Y-m-d, in order */
    public function days(Exam $exam): Collection
    {
        return $this->exams->papers($exam)
            ->whereNotNull('exam_on')
            ->orderBy('exam_on')
            ->pluck('exam_on')
            ->map(fn ($day) => Carbon::parse($day)->toDateString())
            ->unique()
            ->values();
    }

    /**
     * Every paper sat on a day, a card a section, with how far it has got.
     *
     * @return Collection<int, array{key: string, paper: ExamSubject, class: SchoolClass, section: ?Section, students: int, absent: int, taken: bool}>
     */
    public function sheets(Exam $exam, string $day): Collection
    {
        $papers = $this->exams->papers($exam)
            ->whereDate('exam_on', $day)
            ->with(['subject', 'schoolClass'])
            ->get()
            ->sortBy(fn (ExamSubject $p) => [$p->schoolClass->sequence ?? 0, $p->subject->sort_order ?? 0, $p->subject->name]);

        $taken = ExamAttendance::query()
            ->whereIn('exam_subject_id', $papers->pluck('id'))
            ->get(['exam_subject_id', 'section_id', 'is_present'])
            ->groupBy(fn ($row) => $row->exam_subject_id.'-'.($row->section_id ?? 0));

        $sheets = collect();

        // The sections students are actually enrolled in, as marks entry reads them.
        $sectionIds = Enrollment::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->where('status', 'ACTIVE')
            ->whereIn('school_class_id', $papers->pluck('school_class_id')->unique())
            ->get(['school_class_id', 'section_id'])
            ->groupBy('school_class_id')
            ->map(fn (Collection $rows) => $rows->pluck('section_id')->unique()->values());
        $sectionModels = Section::query()->whereIn('id', $sectionIds->flatten()->filter())->get()->keyBy('id');

        foreach ($papers as $paper) {
            $sections = $sectionIds->get($paper->school_class_id, collect())
                ->map(fn ($id) => $id ? $sectionModels->get($id) : null)
                ->sortBy(fn (?Section $s) => $s?->name ?? '');

            foreach ($sections as $section) {
                $roster = $this->entry->roster($exam, $paper->schoolClass, $section, $paper->subject);

                if ($roster->isEmpty()) {
                    continue;
                }

                $rows = $taken->get($paper->id.'-'.($section?->id ?? 0), collect());

                $sheets->push([
                    'key' => $paper->id.'-'.($section?->id ?? 0),
                    'paper' => $paper,
                    'class' => $paper->schoolClass,
                    'section' => $section,
                    'students' => $roster->count(),
                    'absent' => $rows->where('is_present', false)->count(),
                    'taken' => $rows->isNotEmpty(),
                ]);
            }
        }

        return $sheets->values();
    }

    /**
     * One section's list for a paper.
     *
     * @return array{paper: ExamSubject, rows: Collection<int, array<string, mixed>>, taken: bool, label: string, by: ?string, at: ?Carbon}
     */
    public function sheet(ExamSubject $paper, ?Section $section): array
    {
        $paper->loadMissing(['exam', 'subject', 'schoolClass']);
        $roster = $this->entry->roster($paper->exam, $paper->schoolClass, $section, $paper->subject);

        $marked = ExamAttendance::query()
            ->with('markedBy')
            ->where('exam_subject_id', $paper->id)
            ->whereIn('student_id', $roster->pluck('student_id'))
            ->get()
            ->keyBy('student_id');

        $latest = $marked->sortByDesc('updated_at')->first();

        return [
            'paper' => $paper,
            'rows' => $roster->map(fn ($enrollment) => [
                'enrollment' => $enrollment,
                'student' => $enrollment->student,
                'present' => $marked->get($enrollment->student_id)?->is_present ?? true,
                'remark' => (string) $marked->get($enrollment->student_id)?->remark,
            ])->values(),
            'taken' => $marked->isNotEmpty(),
            'label' => $this->attendance->label($paper->schoolClass, $section),
            'by' => $latest?->markedBy?->name,
            'at' => $latest?->updated_at,
        ];
    }

    /**
     * Save a section's attendance for a paper: everybody on the list is
     * present unless named absent.
     *
     * @param  list<int|string>  $absent  student ids
     * @param  array<int|string, string>  $remarks  student id => note
     */
    public function save(ExamSubject $paper, ?Section $section, array $absent, array $remarks, User $user): int
    {
        RolloverService::assertOpen($paper->exam?->academic_session_id);

        $paper->loadMissing(['exam', 'subject', 'schoolClass']);

        if (! $paper->exam->isPublished()) {
            throw new DomainRefusal(__('Attendance is taken once the date sheet is out.'));
        }

        if (! $paper->exam_on) {
            throw new DomainRefusal(__(':subject has no date in :exam yet.', ['subject' => $paper->subject->name, 'exam' => $paper->exam->name]));
        }

        if ($paper->exam_on->isAfter(today())) {
            throw new DomainRefusal(__(':subject is sat on :date. Attendance is taken on the day.', [
                'subject' => $paper->subject->name, 'date' => $paper->exam_on->format('d/m/Y'),
            ]));
        }

        $roster = $this->entry->roster($paper->exam, $paper->schoolClass, $section, $paper->subject)->pluck('student_id')->map(fn ($id) => (int) $id);
        $absent = collect($absent)->map(fn ($id) => (int) $id);

        if ($absent->diff($roster)->isNotEmpty()) {
            throw new DomainRefusal(__('Somebody marked absent is not on this list. Reload and try again.'));
        }

        DB::transaction(function () use ($paper, $section, $roster, $absent, $remarks, $user) {
            foreach ($roster as $studentId) {
                ExamAttendance::query()->updateOrCreate(
                    ['exam_subject_id' => $paper->id, 'student_id' => $studentId],
                    [
                        'exam_id' => $paper->exam_id,
                        'school_class_id' => $paper->school_class_id,
                        'section_id' => $section?->id,
                        'subject_id' => $paper->subject_id,
                        'is_present' => ! $absent->contains($studentId),
                        'remark' => mb_substr(trim((string) ($remarks[$studentId] ?? '')), 0, 120) ?: null,
                        'marked_by' => $user->id,
                    ],
                );
            }
        });

        return $absent->count();
    }

    /**
     * Students recorded absent from a subject's paper in an exam - what marks
     * entry flags.
     *
     * @return list<int>
     */
    public function absentees(Exam $exam, SchoolClass $class, int $subjectId): array
    {
        return ExamAttendance::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->where('subject_id', $subjectId)
            ->where('is_present', false)
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
