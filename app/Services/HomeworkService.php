<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Homework;
use App\Models\HomeworkCompletion;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Notifications\HomeworkMarkedDone;
use App\Notifications\HomeworkSet;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Context\SessionDates;
use App\Support\Files\Attachment;
use App\Support\Text\WebLink;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Homework (M06-01): a teacher sets it to a class-section they teach, and
 * that section's parents read it.
 *
 * The one writer and the one reader (G-3). The Homework screen and
 * /api/v1/homework both call this class, so who may see and who may set is
 * answered in one place:
 *
 *   - **setting** is for staff: the class teacher of a section sets any
 *     subject's homework there; a subject teacher only their own subject's,
 *     in the sections they teach it (TeachingScope::allowsSubject).
 *     Somebody with "See every class" may set it anywhere. A parent never
 *     sets homework, whatever is ticked for them;
 *   - **reading** is the same rule for staff, and for a parent the
 *     section each of their children is enrolled in this session
 *     (ParentScope::childSections);
 *   - **marking done** runs the other way: only a parent, only for their own
 *     child, and only homework set to that child's section. The teacher who
 *     set it is told (HomeworkMarkedDone); staff read who has done it.
 */
class HomeworkService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly TeachingScope $scope,
        private readonly ParentScope $parents,
        private readonly Attachment $files,
    ) {}

    // ---------------------------------------------------------------- reads

    /**
     * Homework this person may see, newest first.
     *
     * Filters: school_class_id, section_id, subject_id (staff), student_id
     * (a parent's one child - or anybody's, for staff who may see the child),
     * search (title), pending (only the pending ones - the rule the child
     * switcher's pending_count counts by, pendingRule()).
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Homework>
     */
    public function query(User $user, array $filters = []): Builder
    {
        $sessionId = $this->context->sessionId();

        $query = Homework::query()
            ->with(['schoolClass', 'section', 'subject', 'createdBy.staff.photo'])
            ->where('homeworks.academic_session_id', $sessionId)
            ->orderByDesc('assigned_on')
            ->orderByDesc('id');

        if ($this->scope->isParent($user)) {
            $sections = $this->parents->childSections($user, (int) $sessionId);

            if (! empty($filters['student_id'])) {
                $sections = $sections->where('student', (int) $filters['student_id']);
            }

            $this->whereSections($query, $sections);

            // Whether each of their children has done it, in one query for
            // the page rather than one per homework.
            $query->with(['completions' => fn ($q) => $q
                ->whereIn('student_id', $this->parents->childIds($user) ?: [0])
                ->with('markedBy:id,name')]);
        } else {
            $this->scope->onSubjects($query, $user, $sessionId, 'homeworks');
            $this->withDoneCounts($query);

            if (! empty($filters['student_id'])) {
                $query->with(['completions' => fn ($q) => $q
                    ->where('student_id', (int) $filters['student_id'])
                    ->with('markedBy:id,name')]);
            }

            if (! empty($filters['student_id'])) {
                $student = Student::query()->find((int) $filters['student_id']);
                $enrollment = $student?->enrollments()->where('academic_session_id', $sessionId)->first();

                $this->whereSections($query, collect($enrollment && $enrollment->section_id
                    ? [['class' => (int) $enrollment->school_class_id, 'section' => (int) $enrollment->section_id]]
                    : []));
            }
        }

        foreach (['school_class_id', 'section_id', 'subject_id'] as $column) {
            if (! empty($filters[$column])) {
                $query->where('homeworks.'.$column, (int) $filters[$column]);
            }
        }

        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $query->where('title', 'like', '%'.$search.'%');
        }

        if (! empty($filters['pending'])) {
            [$sql, $bindings] = $this->pendingRule();
            $query->whereRaw($sql, $bindings);
        }

        return $query;
    }

    public function sees(User $user, Homework $homework): bool
    {
        return $this->query($user)->whereKey($homework->id)->exists();
    }

    /**
     * Whether this person may set, change or remove homework of this subject
     * in this class-section: its class teacher, or that subject's teacher
     * there. Homework with no subject is the class teacher's.
     */
    public function canSetFor(User $user, int $classId, int $sectionId, ?int $subjectId = null): bool
    {
        return ! $this->scope->isParent($user) && $this->scope->allowsSubject($user, $classId, $sectionId, $subjectId);
    }

    /**
     * What the assign form offers: the classes this person may set homework
     * to, each with its sections and its homework subjects. A class teacher
     * gets every subject of their own section; a subject teacher only the
     * subjects they teach there - so each section carries its own subjects,
     * and the class's list is all of them together.
     *
     * @return list<array{id: int, name: string, code: string, sections: list<array{id: int, name: string, subjects: list<array{id: int, name: string}>, subject_required: bool}>, subjects: list<array{id: int, name: string}>}>
     */
    public function classOptions(User $user): array
    {
        if ($this->scope->isParent($user)) {
            return [];
        }

        $classTeacher = $this->scope->sections($user);
        $subjectTeacher = $this->scope->subjects($user);
        $classIds = $classTeacher === null ? null : $classTeacher->pluck('class')->concat($subjectTeacher->pluck('class'))->unique()->all();

        return SchoolClass::query()
            ->when($classIds !== null, fn (Builder $q) => $q->whereKey($classIds ?: [0]))
            ->with(['sections' => fn ($q) => $q->wherePivot('is_active', true)])
            ->ordered()
            ->get()
            ->map(function (SchoolClass $class) use ($user) {
                $subjects = Subject::query()
                    ->shownIn('homework')
                    ->whereHas('schoolClasses', fn (Builder $q) => $q->whereKey($class->id))
                    ->ordered()
                    ->get(['subjects.id', 'subjects.name'])
                    ->map(fn (Subject $subject) => ['id' => (int) $subject->id, 'name' => (string) $subject->name]);

                $sections = $class->sections
                    ->map(function ($section) use ($user, $class, $subjects) {
                        $own = $this->scope->subjectIdsIn($user, (int) $class->id, (int) $section->id);

                        return [
                            'id' => (int) $section->id,
                            'name' => (string) $section->name,
                            'subjects' => ($own === null ? $subjects : $subjects->whereIn('id', $own))->values()->all(),
                            // Only the class teacher may set homework with no subject.
                            'subject_required' => $own !== null,
                        ];
                    })
                    ->filter(fn (array $section) => ! $section['subject_required'] || $section['subjects'] !== [])
                    ->values();

                return [
                    'id' => (int) $class->id,
                    'name' => (string) $class->name,
                    'code' => (string) $class->code,
                    'sections' => $sections->all(),
                    'subjects' => $sections->flatMap(fn (array $s) => $s['subjects'])->unique('id')
                        ->sortBy(fn (array $s) => $subjects->search(fn (array $all) => $all['id'] === $s['id']))
                        ->values()->all(),
                ];
            })
            ->filter(fn (array $class) => $class['sections'] !== [])
            ->values()
            ->all();
    }

    /**
     * A parent's children, with where each sits this session - the app's
     * child switcher. Empty for staff.
     *
     * The photograph is an address on /api/v1 (a bearer token opens it), and
     * null when none was uploaded - the app draws the initial instead.
     *
     * Each child carries two counts, so the list can say whose homework is
     * waiting before anybody opens it: every piece set to their section this
     * session, and the pending ones - due today or later, or with no due
     * date and set in the last week (PENDING_DAYS).
     *
     * @return list<array{id: int, name: string, class: string, section: string, roll_no: ?string, photo_url: ?string, school_class_id: int, section_id: int, homework_count: int, pending_count: int}>
     */
    public function children(User $user): array
    {
        if (! $this->scope->isParent($user)) {
            return [];
        }

        $sessionId = (int) $this->context->sessionId();
        $sections = $this->parents->childSections($user, $sessionId)->keyBy('student');
        $counts = $this->countsBySection($sessionId, $sections);

        return Student::query()
            ->whereKey($sections->keys()->all() ?: [0])
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'photo'])
            ->orderBy('first_name')
            ->get()
            ->map(fn (Student $student) => [
                'id' => (int) $student->id,
                'name' => $student->fullName(),
                'class' => (string) ($student->currentEnrollment?->schoolClass?->name ?? ''),
                'section' => (string) ($student->currentEnrollment?->section?->name ?? ''),
                'roll_no' => $student->currentEnrollment?->roll_no !== null ? (string) $student->currentEnrollment->roll_no : null,
                'photo_url' => $student->photo ? route('api.students.photo', $student) : null,
                'school_class_id' => (int) $sections[$student->id]['class'],
                'section_id' => (int) $sections[$student->id]['section'],
                'homework_count' => $counts[$this->sectionKey($sections[$student->id])]['total'] ?? 0,
                'pending_count' => $counts[$this->sectionKey($sections[$student->id])]['pending'] ?? 0,
            ])
            ->values()
            ->all();
    }

    /**
     * Homework with no due date counts as pending for this many days after
     * it is set: "learn the poem" is this week's work, not forever's.
     */
    public const PENDING_DAYS = 7;

    /**
     * Total and pending homework per class-section, in one query.
     *
     * @param  Collection<int|string, array{class: int, section: int}>  $sections
     * @return array<string, array{total: int, pending: int}> keyed "class-section"
     */
    private function countsBySection(int $sessionId, Collection $sections): array
    {
        if ($sections->isEmpty()) {
            return [];
        }

        $query = Homework::query()->where('academic_session_id', $sessionId);
        $this->whereSections($query, $sections->values());
        [$pending, $bindings] = $this->pendingRule();

        return $query
            ->selectRaw('school_class_id, section_id, count(*) as total')
            ->selectRaw('sum(case when '.$pending.' then 1 else 0 end) as pending', $bindings)
            ->groupBy('school_class_id', 'section_id')
            ->get()
            ->mapWithKeys(fn ($row) => [
                $row->school_class_id.'-'.$row->section_id => ['total' => (int) $row->total, 'pending' => (int) $row->pending],
            ])
            ->all();
    }

    /**
     * Pending, as one SQL condition: due today or later, or with no due date
     * and set in the last PENDING_DAYS. The one rule both the counts and the
     * `pending` filter of query() use, so the number and the list agree.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function pendingRule(): array
    {
        $today = CarbonImmutable::today();

        return [
            '(homeworks.due_on >= ? or (homeworks.due_on is null and homeworks.assigned_on >= ?))',
            [$today->toDateString(), $today->subDays(self::PENDING_DAYS)->toDateString()],
        ];
    }

    /** @param  array{class: int, section: int}  $section */
    private function sectionKey(array $section): string
    {
        return $section['class'].'-'.$section['section'];
    }

    // ----------------------------------------------------------------- done

    /**
     * A parent says their child has done this homework and handed it in.
     *
     * Idempotent: marking it again returns the row already there and tells
     * nobody a second time - the unique key (homework, student) makes two
     * taps, or two phones, one fact. The teacher who set it is told on the
     * first mark only, and only while their login is still in use.
     */
    public function markDone(User $user, Homework $homework, Student $student): HomeworkCompletion
    {
        $enrollment = $this->assertMayMark($user, $homework, $student);

        /** @var HomeworkCompletion $completion */
        $completion = DB::transaction(fn () => HomeworkCompletion::query()->createOrFirst(
            ['homework_id' => $homework->id, 'student_id' => $student->id],
            ['school_id' => $homework->school_id, 'marked_by' => $user->id, 'marked_at' => now()],
        ));

        if ($completion->wasRecentlyCreated) {
            $homework->loadMissing(['schoolClass', 'section', 'createdBy']);
            $teacher = $homework->createdBy;

            if ($teacher && ! $teacher->isBlocked() && $teacher->id !== $user->id) {
                $teacher->notify(new HomeworkMarkedDone($homework, $student, $enrollment, $completion, (string) $user->name));
            }
        }

        return $completion->load('markedBy:id,name');
    }

    /**
     * Take "done" back - a wrong tap, or the wrong child. The row goes; the
     * teacher's notification stays, since it said what happened at the time.
     */
    public function undoDone(User $user, Homework $homework, Student $student): void
    {
        $this->assertMayMark($user, $homework, $student);

        HomeworkCompletion::query()
            ->where('homework_id', $homework->id)
            ->where('student_id', $student->id)
            ->delete();

        $homework->unsetRelation('completions');
    }

    /** One child's mark on this homework, or null while it is not done. */
    public function completionFor(Homework $homework, int $studentId): ?HomeworkCompletion
    {
        // The list already brought them (query()); only ask when it did not.
        if ($homework->relationLoaded('completions')) {
            /** @var HomeworkCompletion|null */
            return $homework->completions->firstWhere('student_id', $studentId);
        }

        return $homework->completions()->where('student_id', $studentId)->with('markedBy:id,name')->first();
    }

    /**
     * Whether this person may mark this homework done: a parent with a child
     * in the section it was set to - that child, when one is named.
     *
     * $childSections is childSections(), passed in by a list that asks this
     * for every row, so it is read once rather than once per homework.
     *
     * @param  Collection<int, array{student: int, class: int, section: int}>|null  $childSections
     */
    public function canMarkDone(User $user, Homework $homework, ?int $studentId = null, ?Collection $childSections = null): bool
    {
        if (! $this->scope->isParent($user) || (int) $homework->academic_session_id !== (int) $this->context->sessionId()) {
            return false;
        }

        return ($childSections ?? $this->childSections($user))
            ->contains(fn (array $s) => $s['class'] === (int) $homework->school_class_id
                && $s['section'] === (int) $homework->section_id
                && ($studentId === null || $s['student'] === $studentId));
    }

    /**
     * A parent's children and where each sits this session - what
     * canMarkDone checks a list against. Empty for staff.
     *
     * @return Collection<int, array{student: int, class: int, section: int}>
     */
    public function childSections(User $user): Collection
    {
        return $this->scope->isParent($user)
            ? $this->parents->childSections($user, (int) $this->context->sessionId())
            : collect();
    }

    /**
     * Who in the section has done it, for the staff who can see it: every
     * child enrolled there now, by roll number then name, each with when and
     * by whom it was marked. Two queries whatever the size of the class.
     *
     * @return array{rows: list<array{student_id: int, name: string, rte: bool, roll_no: ?string, done: bool, marked_at: ?CarbonInterface, marked_by: ?string}>, done: int, total: int}
     */
    public function doneList(User $user, Homework $homework): array
    {
        if ($this->scope->isParent($user)) {
            throw new DomainRefusal(__('Only the school sees the whole class’s list.'));
        }

        if (! $this->sees($user, $homework)) {
            throw new DomainRefusal(__('This homework was set to a class you do not teach.'));
        }

        $done = $homework->completions()->with('markedBy:id,name')->get()->keyBy('student_id');

        $rows = $this->sectionEnrollments($homework)
            ->whereHas('student')
            ->with('student')
            ->get()
            ->map(function (Enrollment $e) use ($done) {
                /** @var HomeworkCompletion|null $mark */
                $mark = $done->get($e->student_id);

                return [
                    'student_id' => (int) $e->student_id,
                    'name' => (string) $e->student?->fullName(),
                    // The RTE badge beside the name (owner, 2026-10-15).
                    'rte' => (bool) $e->student?->isRte(),
                    'roll_no' => $e->roll_no !== null && $e->roll_no !== '' ? (string) $e->roll_no : null,
                    'done' => $mark !== null,
                    'marked_at' => $mark?->marked_at,
                    'marked_by' => $mark?->markedBy?->name,
                ];
            })
            // Roll number as a person reads it (2 before 10), the unnumbered
            // last, then the name.
            ->sort(fn (array $a, array $b) => [$a['roll_no'] === null, str_pad((string) $a['roll_no'], 10, '0', STR_PAD_LEFT), $a['name']]
                <=> [$b['roll_no'] === null, str_pad((string) $b['roll_no'], 10, '0', STR_PAD_LEFT), $b['name']])
            ->values();

        return [
            'rows' => $rows->all(),
            'done' => $rows->where('done', true)->count(),
            'total' => $rows->count(),
        ];
    }

    /**
     * "3 of 30" for one homework the list did not bring its counts with -
     * one just saved, or one opened by address.
     *
     * @return array{done: int, total: int}
     */
    public function doneCounts(Homework $homework): array
    {
        if ($homework->getAttribute('students_count') === null) {
            $row = $this->withDoneCounts(Homework::query()->whereKey($homework->id))->first();
            $homework->setAttribute('done_count', (int) ($row?->getAttribute('done_count') ?? 0));
            $homework->setAttribute('students_count', (int) ($row?->getAttribute('students_count') ?? 0));
        }

        return ['done' => (int) $homework->getAttribute('done_count'), 'total' => (int) $homework->getAttribute('students_count')];
    }

    /**
     * done_count and students_count on every row, as correlated counts: the
     * children enrolled in the section now, and how many of *them* are
     * marked done. A child who moved section takes their mark with them, so
     * "done" never reads more than the class.
     *
     * @param  Builder<Homework>  $query
     * @return Builder<Homework>
     */
    private function withDoneCounts(Builder $query): Builder
    {
        $inSection = fn (QueryBuilder $e) => $e
            ->whereColumn('enrollments.academic_session_id', 'homeworks.academic_session_id')
            ->whereColumn('enrollments.school_class_id', 'homeworks.school_class_id')
            ->whereColumn('enrollments.section_id', 'homeworks.section_id')
            // Both sides on the roll (owner, 2026-11-24): a removed, LWTC or
            // TC-taken child is in neither "done" nor the class, so never
            // "done 31 of 30".
            ->whereIn('enrollments.id', Enrollment::query()->onRoll()->select('enrollments.id'));

        return $query
            ->select('homeworks.*')
            ->selectSub(
                DB::table('enrollments')->selectRaw('count(*)')
                    ->join('students', 'students.id', '=', 'enrollments.student_id')
                    ->whereNull('students.deleted_at')
                    ->where($inSection),
                'students_count',
            )
            ->withCount(['completions as done_count' => fn (Builder $c) => $c->whereExists(fn (QueryBuilder $e) => $e
                ->selectRaw('1')
                ->from('enrollments')
                ->whereColumn('enrollments.student_id', 'homework_completions.student_id')
                ->where($inSection))]);
    }

    /** @return Builder<Enrollment> the children enrolled in the homework's section now */
    private function sectionEnrollments(Homework $homework): Builder
    {
        return Enrollment::query()
            ->where('academic_session_id', $homework->academic_session_id)
            ->where('school_class_id', $homework->school_class_id)
            ->where('section_id', $homework->section_id)
            ->where('status', 'ACTIVE');
    }

    /**
     * The one check marking and undoing both make: a parent, their own child,
     * and homework set to the section that child sits in this session.
     * Returns that enrolment - the teacher's notice reads the roll from it.
     */
    private function assertMayMark(User $user, Homework $homework, Student $student): Enrollment
    {
        if (! $this->scope->isParent($user)) {
            throw new DomainRefusal(__('Homework is marked done by the child’s parent.'));
        }

        if (! $this->parents->allowsStudent($user, $student)) {
            throw DomainRefusal::forField('student_id', __('You can mark homework done only for your own child.'));
        }

        $sessionId = (int) $this->context->sessionId();
        $enrollment = Enrollment::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->first();

        if (! $enrollment
            || (int) $homework->academic_session_id !== $sessionId
            || (int) $enrollment->school_class_id !== (int) $homework->school_class_id
            || (int) $enrollment->section_id !== (int) $homework->section_id) {
            throw DomainRefusal::forField('student_id', __('This homework was not set to :name’s class.', ['name' => $student->fullName()]));
        }

        return $enrollment;
    }

    // --------------------------------------------------------------- writes

    /**
     * Set homework, or change it.
     *
     * $data: school_class_id, section_id, subject_id?, title, description?,
     * assigned_on? (today), due_on?, link_url?, remove_attachment? (bool).
     *
     * @param  array<string, mixed>  $data
     */
    public function save(User $user, array $data, ?UploadedFile $attachment = null, ?Homework $homework = null): Homework
    {
        if ($this->scope->isParent($user)) {
            throw new DomainRefusal(__('Homework is set by the teachers.'));
        }

        $classId = (int) ($data['school_class_id'] ?? 0);
        $sectionId = (int) ($data['section_id'] ?? 0);

        if ($classId === 0) {
            throw DomainRefusal::forField('school_class_id', __('Choose the class.'));
        }

        if ($sectionId === 0) {
            throw DomainRefusal::forField('section_id', __('Choose the section.'));
        }

        $class = SchoolClass::query()->find($classId);

        if (! $class || ! $class->sections()->whereKey($sectionId)->exists()) {
            throw DomainRefusal::forField('section_id', __('That section is not in this class.'));
        }

        if ($this->scope->subjectIdsIn($user, $classId, $sectionId) === []) {
            throw DomainRefusal::forField('section_id', __('You can set homework only to a class you teach.'));
        }

        // Changing homework already set elsewhere is changing that section's
        // homework: the person must be allowed its old subject and section too.
        if ($homework && ! $this->canSetFor($user, (int) $homework->school_class_id, (int) $homework->section_id, $homework->subject_id ? (int) $homework->subject_id : null)) {
            throw new DomainRefusal(__('This homework is of a subject you do not teach.'));
        }

        $title = trim((string) ($data['title'] ?? ''));

        if ($title === '') {
            throw DomainRefusal::forField('title', __('Homework needs a title.'));
        }

        if (mb_strlen($title) > 160) {
            throw DomainRefusal::forField('title', __('Keep the title under 160 characters.'));
        }

        $subjectId = ($data['subject_id'] ?? null) ? (int) $data['subject_id'] : null;

        if ($subjectId && ! Subject::query()->whereKey($subjectId)->exists()) {
            throw DomainRefusal::forField('subject_id', __('That subject is not on the school’s list.'));
        }

        // A subject teacher sets homework only in the subject they teach in
        // this section; the class teacher may set any, or none.
        if (! $this->scope->allowsSubject($user, $classId, $sectionId, $subjectId)) {
            throw DomainRefusal::forField('subject_id', $subjectId
                ? __('You do not teach this subject in this section.')
                : __('Choose the subject you teach.'));
        }

        // Homework lives in one session: new homework in the one picked in the
        // top bar, a change in its own. A closed session takes no changes, and
        // both days have to fall inside the session's dates.
        $sessionId = $homework ? (int) $homework->academic_session_id : $this->context->sessionId();
        RolloverService::assertOpen($sessionId);
        $session = $sessionId ? AcademicSession::query()->find($sessionId) : null;

        $assignedOn = ($data['assigned_on'] ?? '') ?: ($homework?->assigned_on?->toDateString() ?? SessionDates::defaultDay($session)->toDateString());
        $dueOn = ($data['due_on'] ?? '') ?: null;

        if (! SessionDates::contains($session, $assignedOn)) {
            throw DomainRefusal::forField('assigned_on', $this->outsideSession($session));
        }

        if ($dueOn && ! SessionDates::contains($session, $dueOn)) {
            throw DomainRefusal::forField('due_on', $this->outsideSession($session));
        }

        if ($dueOn && $dueOn < $assignedOn) {
            throw DomainRefusal::forField('due_on', __('Homework cannot be due before the day it is set.'));
        }

        $link = WebLink::normalise($data['link_url'] ?? null);

        $attributes = [
            'school_class_id' => $classId,
            'section_id' => $sectionId,
            'subject_id' => $subjectId,
            'title' => $title,
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'assigned_on' => $assignedOn,
            'due_on' => $dueOn,
            'link_url' => $link,
            'updated_by' => $user->id,
        ];

        $stored = $attachment ? $this->files->store(
            $attachment,
            'homework/'.$this->context->schoolId(),
            Homework::ATTACHMENT_MIMES,
            Homework::MAX_ATTACHMENT_KB,
            __('Attach a PDF or a Word file.'),
        ) : null;
        $oldFile = null;

        if ($homework && ($stored || ! empty($data['remove_attachment'])) && $homework->hasAttachment()) {
            $oldFile = [$homework->attachment_disk, $homework->attachment_path];
        }

        if ($stored) {
            $attributes += $stored;
        } elseif (! empty($data['remove_attachment'])) {
            $attributes += Attachment::cleared();
        }

        $saved = DB::transaction(function () use ($homework, $attributes, $user) {
            if ($homework) {
                $homework->update($attributes);

                return $homework->fresh(['schoolClass', 'section', 'subject', 'createdBy']);
            }

            return Homework::create($attributes + ['created_by' => $user->id])
                ->load(['schoolClass', 'section', 'subject', 'createdBy.staff.photo']);
        });

        if ($oldFile) {
            $this->files->forget($oldFile[0], $oldFile[1]);
        }

        if (! $homework) {
            $this->tellParents($saved);
        }

        return $saved;
    }

    /**
     * New homework rings the bell - and the phone - of every parent login of
     * the children enrolled in its section this session - a member of staff
     * linked to a family too, told as a parent (`for: parent`).
     */
    private function outsideSession(?AcademicSession $session): string
    {
        return __('Pick a day inside :session (:from to :to).', [
            'session' => $session?->name,
            'from' => $session?->starts_on?->format('d/m/Y'),
            'to' => $session?->ends_on?->format('d/m/Y'),
        ]);
    }

    private function tellParents(Homework $homework): void
    {
        $children = Student::query()
            ->whereNotNull('family_id')
            ->whereHas('enrollments', fn (Builder $q) => $q
                ->where('academic_session_id', $this->context->sessionId())
                ->where('school_class_id', $homework->school_class_id)
                ->where('section_id', $homework->section_id))
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'family_id']);

        if ($children->isEmpty()) {
            return;
        }

        $guardians = Guardian::query()->whereIn('family_id', $children->pluck('family_id')->unique()->values())
            ->whereNotNull('user_id')->get(['user_id', 'family_id']);

        // Each parent's own child (or children) in the section, for the push
        // title. A member of staff linked to the family (ViewAs) is told too,
        // as a parent.
        $names = [];
        foreach ($guardians as $guardian) {
            $names[(int) $guardian->user_id] = $children->where('family_id', $guardian->family_id)
                ->pluck('first_name')->filter()->unique()->implode(', ');
        }

        $parents = User::query()->whereKey(array_keys($names))->get();

        Notification::send($parents, new HomeworkSet($homework, $names));
    }

    /** Remove is a soft delete; the file stays with the row. */
    public function delete(User $user, Homework $homework): void
    {
        if (! $this->canSetFor($user, (int) $homework->school_class_id, (int) $homework->section_id, $homework->subject_id ? (int) $homework->subject_id : null)) {
            throw new DomainRefusal(__('This homework is of a subject you do not teach.'));
        }

        $homework->delete();
    }

    // ------------------------------------------------------------ the file

    /**
     * A short-lived signed address for the attachment - what the screen links
     * to and what the app opens in the phone's browser. Signed rather than
     * behind a login, because a phone's browser holds no API token.
     */
    public function attachmentUrl(Homework $homework, int $minutes = 30): ?string
    {
        if (! $homework->hasAttachment()) {
            return null;
        }

        return URL::temporarySignedRoute('homework.attachment', now()->addMinutes($minutes), ['homework' => $homework->id]);
    }

    public function download(Homework $homework): StreamedResponse
    {
        return $this->files->download(
            $homework->attachment_disk,
            $homework->attachment_path,
            $homework->attachment_name,
            $homework->attachment_mime,
            'homework',
        );
    }

    /** @param  Collection<int, array{class: int, section: int}>  $sections */
    private function whereSections(Builder $query, Collection $sections): void
    {
        if ($sections->isEmpty()) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $any) use ($sections) {
            foreach ($sections->unique(fn ($s) => $s['class'].'-'.$s['section']) as $s) {
                $any->orWhere(fn (Builder $one) => $one
                    ->where('homeworks.school_class_id', $s['class'])
                    ->where('homeworks.section_id', $s['section']));
            }
        });
    }
}
