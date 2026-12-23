<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\SessionRollover;
use App\Models\SessionRolloverStudent;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Support\Content\Words;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Session rollover (M07): moving every student into the next year.
 *
 * The riskiest day of the school year, so it is three steps, never one:
 *
 *   - **preview.** A list is worked out and written down - who goes up, who
 *     stays, who has finished school - from the result the school chooses and
 *     the rules it sets. Nothing is changed. Previewing again keeps every row
 *     somebody has changed by hand;
 *   - **approve.** A person says the list is right. Until then nothing runs;
 *   - **execute.** Each student gets their enrolment in the new session, in
 *     one transaction, a chunk at a time. It is safe to run again: a row that
 *     is done is left alone. Subjects limited to some sections keep those
 *     limits in the new session, unless it already has limits of its own.
 *
 * Who goes where is data, not code: the result setup, what a compartment
 * means, and what happens to a student with no result. The next class is the
 * next one in teaching order; the last class of the school is "passed out".
 *
 * Closing a session (M07-09) is here too: a closed year's exam data is
 * read-only, and only `session.reopen` opens it again.
 *
 * The store (inventory, M19-32 / M07-08) needs nothing from a rollover, on
 * purpose. Stock, its movements and what staff still have out belong to no
 * session. "Still to give" rows (stock_handover_dues) carry the session
 * they were paid in, but are read without a session filter: a set paid
 * for last year and not yet given **stays with the student** and is still
 * listed - by the new session's class and section once they are promoted.
 * The yearly stock count is a reminder on Accounts → Year-end, not a
 * step here.
 */
class RolloverService
{
    public const ROLLOVER = 'sessions.rollover';

    public const REOPEN = 'session.reopen';

    /** Rows written at a time, so a big school does not hold one long lock. */
    public const CHUNK = 200;

    /** @var array<string, string> what a rule may say */
    #[Words]
    public const CHOICES = [
        SessionRolloverStudent::PROMOTE => 'Promote',
        SessionRolloverStudent::DETAIN => 'Keep in the same class',
        SessionRolloverStudent::SKIP => 'Leave out of the rollover',
    ];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $catalogue,
        private readonly AcademicStructureService $structure,
    ) {}

    /** @return Collection<int, SessionRollover> */
    public function rollovers(): Collection
    {
        return SessionRollover::query()
            ->with(['fromSession', 'toSession', 'resultSetup', 'approvedBy', 'executedBy'])
            ->withCount('students')
            ->recent()
            ->get();
    }

    /**
     * Start a rollover, or change its rules. Refused once it has run.
     *
     * @param  array<string, mixed>  $data  from_session, to_session, result_setup, compartment, no_result, copy_teachers
     */
    public function save(array $data, ?SessionRollover $rollover = null): SessionRollover
    {
        if ($rollover?->isDone()) {
            throw new DomainRefusal(__('This rollover has already run.'));
        }

        $from = AcademicSession::find((int) ($data['from_session'] ?? 0));
        $to = AcademicSession::find((int) ($data['to_session'] ?? 0));

        if (! $from) {
            throw DomainRefusal::forField('from_session', __('Choose the session that is ending.'));
        }

        if (! $to || $to->id === $from->id) {
            throw DomainRefusal::forField('to_session', __('Choose the session students move into — a different one.'));
        }

        if ($to->starts_on->lt($from->starts_on)) {
            throw DomainRefusal::forField('to_session', __('The new session starts before the one that is ending.'));
        }

        if ($to->isClosed()) {
            throw DomainRefusal::forField('to_session', __(':name is closed. Open it before moving students into it.', ['name' => $to->name]));
        }

        $exists = SessionRollover::query()
            ->where('from_session_id', $from->id)
            ->where('to_session_id', $to->id)
            ->when($rollover, fn ($q) => $q->whereKeyNot($rollover->id))
            ->exists();

        if ($exists) {
            throw DomainRefusal::forField('to_session', __('That move is already set up.'));
        }

        $setup = ($data['result_setup'] ?? null)
            ? ResultSetup::query()->where('academic_session_id', $from->id)->find((int) $data['result_setup'])
            : null;

        $rules = [
            'compartment' => $this->choice($data['compartment'] ?? null, SessionRolloverStudent::PROMOTE),
            'no_result' => $this->choice($data['no_result'] ?? null, SessionRolloverStudent::PROMOTE),
            'copy_teachers' => (bool) ($data['copy_teachers'] ?? false),
        ];

        $values = [
            'from_session_id' => $from->id,
            'to_session_id' => $to->id,
            'result_setup_id' => $setup?->id,
            'rules' => $rules,
            'status' => SessionRollover::DRAFT,
            'approved_by' => null,
            'approved_at' => null,
        ];

        return DB::transaction(function () use ($rollover, $values) {
            if ($rollover) {
                $rollover->update($values);
                // The rules changed, so the list is no longer the list.
                $rollover->students()->delete();
                $rollover->update(['previewed_at' => null]);

                return $rollover->fresh();
            }

            return SessionRollover::create($values);
        });
    }

    public function delete(SessionRollover $rollover): void
    {
        if ($rollover->isDone()) {
            throw new DomainRefusal(__('A rollover that has run stays, as the record of what happened.'));
        }

        $rollover->delete();
    }

    /**
     * Work the list out and write it down. Nothing else changes.
     * Rows somebody changed by hand are kept as they are.
     */
    public function preview(SessionRollover $rollover): int
    {
        if ($rollover->isDone()) {
            throw new DomainRefusal(__('This rollover has already run.'));
        }

        $rollover->loadMissing(['fromSession', 'toSession']);
        // The new year needs its sections before students are put in them
        // (sections-per-session-plan.md section 5); a year set up by hand keeps its own.
        $this->structure->copyClassSections((int) $rollover->from_session_id, (int) $rollover->to_session_id);
        $classes = SchoolClass::query()->ordered()->get();
        $ladder = $classes->where('is_active', true)->values();

        $enrollments = Enrollment::query()
            ->with('student')
            ->where('academic_session_id', $rollover->from_session_id)
            ->where('status', 'ACTIVE')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null);

        $results = $rollover->result_setup_id
            ? Result::query()->where('result_setup_id', $rollover->result_setup_id)->get()->keyBy('student_id')
            : collect();

        $kept = $rollover->students()->where('overridden', true)->pluck('student_id')->all();

        DB::transaction(function () use ($rollover, $enrollments, $results, $classes, $ladder, $kept) {
            $rollover->students()->where('overridden', false)->delete();

            foreach ($enrollments as $enrollment) {
                if (in_array((int) $enrollment->student_id, $kept, true)) {
                    continue;
                }

                $rollover->students()->create(
                    $this->decide($enrollment, $results->get($enrollment->student_id), $rollover, $classes, $ladder)
                );
            }

            // Somebody who has left the roll since the last preview.
            $rollover->students()->whereNotIn('student_id', $enrollments->pluck('student_id'))->delete();

            $rollover->update(['previewed_at' => now(), 'status' => SessionRollover::DRAFT, 'approved_by' => null, 'approved_at' => null]);
        });

        return $rollover->students()->count();
    }

    /** One student's row: where they go, and why. @return array<string, mixed> */
    private function decide(Enrollment $enrollment, ?Result $result, SessionRollover $rollover, Collection $classes, Collection $ladder): array
    {
        $fromClass = $classes->firstWhere('id', $enrollment->school_class_id);
        $next = $this->nextClass($fromClass, $ladder);

        $row = [
            'student_id' => $enrollment->student_id,
            'from_class_id' => $enrollment->school_class_id,
            'from_section_id' => $enrollment->section_id,
            'to_class_id' => null,
            'to_section_id' => null,
            'result_status' => $result?->status,
            'percent' => $result?->percent,
            'overridden' => false,
        ];

        // What the result says, turned into what the school decided it means.
        [$decision, $reason] = match (true) {
            $rollover->result_setup_id === null => [SessionRolloverStudent::PROMOTE, __('Everybody moves up')],
            $result === null => [$rollover->rule('no_result', SessionRolloverStudent::PROMOTE), __('No result')],
            $result->status === Result::PASS => [SessionRolloverStudent::PROMOTE, __('Passed')],
            $result->status === Result::COMPARTMENT => [$rollover->rule('compartment', SessionRolloverStudent::PROMOTE), __('Compartment')],
            $result->status === Result::NOT_ELIGIBLE => [SessionRolloverStudent::DETAIN, __('Not eligible — attendance')],
            $result->status === Result::INCOMPLETE => [SessionRolloverStudent::SKIP, __('Marks missing')],
            default => [SessionRolloverStudent::DETAIN, __('Not passed')],
        };

        if ($decision === SessionRolloverStudent::PROMOTE && $next === null) {
            // The last class of the school: there is nowhere above it.
            return $row + ['decision' => SessionRolloverStudent::PASSED_OUT, 'reason' => __('Finished the last class')];
        }

        $row['to_class_id'] = match ($decision) {
            SessionRolloverStudent::PROMOTE => $next?->id,
            SessionRolloverStudent::DETAIN => $enrollment->school_class_id,
            default => null,
        };
        $row['to_section_id'] = $row['to_class_id'] ? $this->sectionFor($row['to_class_id'], $enrollment->section_id, (int) $rollover->to_session_id) : null;

        return $row + ['decision' => $decision, 'reason' => $reason];
    }

    /**
     * Decide one student by hand; a later preview keeps it.
     *
     *   - PROMOTE     into any class - the next one by default, or another
     *                 (a double promotion, or a class the school has moved
     *                 them to);
     *   - DETAIN      the same class again;
     *   - PASSED_OUT  leaves the school at the end of the year;
     *   - SKIP        left out of this move altogether.
     *
     * The section is the one given if the class has it, else the section of
     * the same name, else none - to be given later.
     */
    public function override(SessionRolloverStudent $row, string $decision, ?int $toClassId = null, ?int $toSectionId = null): SessionRolloverStudent
    {
        $this->decideRow($row, $decision, $toClassId, $toSectionId);
        $this->unapproveAfterChange($row->sessionRollover);

        return $row->fresh();
    }

    /**
     * The same decision for several students at once - a whole section kept
     * back, a group moved to another class. Rows already moved are left.
     *
     * @param  list<int>  $rowIds
     * @return int how many rows changed
     */
    public function overrideMany(SessionRollover $rollover, array $rowIds, string $decision, ?int $toClassId = null, ?int $toSectionId = null): int
    {
        if ($rollover->isDone()) {
            throw new DomainRefusal(__('This rollover has already run.'));
        }

        $rows = $rollover->students()->whereKey($rowIds)->whereNull('done_at')->get();

        if ($rows->isEmpty()) {
            throw new DomainRefusal(__('Tick the students to change first.'));
        }

        DB::transaction(function () use ($rows, $decision, $toClassId, $toSectionId) {
            foreach ($rows as $row) {
                $this->decideRow($row, $decision, $toClassId, $toSectionId);
            }
        });

        $this->unapproveAfterChange($rollover);

        return $rows->count();
    }

    /**
     * Back to what the result and the rules decide, for rows changed by hand.
     *
     * @param  list<int>  $rowIds
     */
    public function resetRows(SessionRollover $rollover, array $rowIds): int
    {
        if ($rollover->isDone()) {
            throw new DomainRefusal(__('This rollover has already run.'));
        }

        $count = $rollover->students()->whereKey($rowIds)->whereNull('done_at')->where('overridden', true)->update(['overridden' => false]);

        if ($count > 0) {
            // Working it out again rewrites every row nobody changed by hand.
            $this->preview($rollover->fresh());
        }

        return $count;
    }

    /**
     * The classes a student can be put in, with their sections in the year
     * they move into (null: the session picked in the top bar).
     *
     * @return Collection<int, SchoolClass>
     */
    public function classChoices(?int $sessionId = null): Collection
    {
        $classes = SchoolClass::query()->where('is_active', true)->ordered()->get();

        if ($classes->isEmpty()) {
            return $classes;
        }

        // Every class's sections in that session in one query - Eloquent's
        // own eager load, on sectionsIn() so the session is the one asked
        // for rather than the top bar's.
        $relation = Relation::noConstraints(fn () => $classes->first()->sectionsIn($sessionId));
        $relation->addEagerConstraints($classes->all());
        $relation->match($relation->initRelation($classes->all(), 'sections'), $relation->getEager(), 'sections');

        return $classes;
    }

    private function decideRow(SessionRolloverStudent $row, string $decision, ?int $toClassId, ?int $toSectionId): void
    {
        if ($row->isDone()) {
            throw new DomainRefusal(__('That student has already been moved.'));
        }

        $decisions = [...array_keys(self::CHOICES), SessionRolloverStudent::PASSED_OUT];

        if (! in_array($decision, $decisions, true)) {
            throw new DomainRefusal(__('Choose what happens to this student.'));
        }

        $toSession = $row->sessionRollover?->to_session_id;
        $classes = $this->classChoices($toSession);

        $class = match ($decision) {
            SessionRolloverStudent::PROMOTE => $toClassId
                ? $classes->firstWhere('id', $toClassId)
                : $this->nextClass($classes->firstWhere('id', $row->from_class_id) ?? SchoolClass::find($row->from_class_id), $classes),
            SessionRolloverStudent::DETAIN => $classes->firstWhere('id', $row->from_class_id)
                ?? tap(SchoolClass::find($row->from_class_id), fn (?SchoolClass $c) => $c?->setRelation('sections', $c->sectionsIn($toSession)->get())),
            default => null,
        };

        if (in_array($decision, [SessionRolloverStudent::PROMOTE, SessionRolloverStudent::DETAIN], true) && ! $class) {
            throw new DomainRefusal(__('Say which class this student goes into.'));
        }

        // The section asked for, if the class has it; else the same name.
        $section = null;
        if ($class) {
            $section = $toSectionId && $class->sections->contains('id', $toSectionId)
                ? $toSectionId
                : $this->sectionFor($class->id, $row->from_section_id, $toSession);
        }

        $row->update([
            'decision' => $decision,
            'to_class_id' => $class?->id,
            'to_section_id' => $section,
            'reason' => __('Decided by hand'),
            'overridden' => true,
        ]);
    }

    /** A list that changed is a list nobody has approved. */
    private function unapproveAfterChange(?SessionRollover $rollover): void
    {
        $rollover?->update(['status' => SessionRollover::DRAFT, 'approved_by' => null, 'approved_at' => null]);
    }

    /** Somebody has read the list and says it is right. */
    public function approve(SessionRollover $rollover, User $user): void
    {
        if ($rollover->isDone()) {
            throw new DomainRefusal(__('This rollover has already run.'));
        }

        if ($rollover->previewed_at === null || $rollover->students()->doesntExist()) {
            throw new DomainRefusal(__('Make the list first, then read it and approve it.'));
        }

        $rollover->update(['status' => SessionRollover::APPROVED, 'approved_by' => $user->id, 'approved_at' => now()]);
    }

    public function unapprove(SessionRollover $rollover): void
    {
        if ($rollover->isDone()) {
            throw new DomainRefusal(__('This rollover has already run.'));
        }

        $rollover->update(['status' => SessionRollover::DRAFT, 'approved_by' => null, 'approved_at' => null]);
    }

    /**
     * Move everybody. Only what the approved list says, only once each, and
     * safe to run again if it stops half way.
     *
     * @return array{moved: int, passed_out: int, left_out: int}
     */
    public function execute(SessionRollover $rollover, User $user): array
    {
        if (! $rollover->isApproved()) {
            throw new DomainRefusal(__('The list has to be approved before anybody moves.'));
        }

        $rollover->loadMissing('toSession');

        if ($rollover->toSession->isClosed()) {
            throw new DomainRefusal(__(':name is closed.', ['name' => $rollover->toSession->name]));
        }

        $counts = ['moved' => 0, 'passed_out' => 0, 'left_out' => 0];
        $inactive = $this->catalogue->firstMappedTo('student_status', 'INACTIVE');

        $rollover->students()->whereNull('done_at')->with('student')->chunkById(self::CHUNK, function (Collection $rows) use ($rollover, $inactive, &$counts) {
            DB::transaction(function () use ($rows, $rollover, $inactive, &$counts) {
                foreach ($rows as $row) {
                    match ($row->decision) {
                        SessionRolloverStudent::PROMOTE, SessionRolloverStudent::DETAIN => $counts['moved'] += $this->enrol($row, $rollover),
                        SessionRolloverStudent::PASSED_OUT => $counts['passed_out'] += $this->passOut($row, $inactive),
                        default => $counts['left_out']++,
                    };

                    $row->update(['done_at' => now()]);
                }
            });
        });

        if ($rollover->rules['copy_teachers'] ?? false) {
            $this->copyTeachers($rollover);
        }

        // Subjects by section carry into the new year unless it has its own
        // (subject-sections-plan.md section 11). Safe to run again.
        $this->structure->copySubjectSections((int) $rollover->from_session_id, (int) $rollover->to_session_id);
        // So do the sections each class runs (sections-per-session-plan.md section 5).
        $this->structure->copyClassSections((int) $rollover->from_session_id, (int) $rollover->to_session_id);

        $rollover->update(['status' => SessionRollover::DONE, 'executed_by' => $user->id, 'executed_at' => now()]);

        return $counts;
    }

    /** Close a year: its exam data is read-only from now on (M07-09). */
    public function close(AcademicSession $session, User $user): void
    {
        if ($session->isClosed()) {
            return;
        }

        if ($session->is_current) {
            // The school's default year is where everybody writes; closing it
            // would leave nowhere to write. Judged on the school's default,
            // not on the session this person happens to be viewing.
            throw new DomainRefusal(__('Make another session the default before closing this one.'));
        }

        $session->update(['is_locked' => true, 'closed_at' => now(), 'closed_by' => $user->id]);
    }

    /** Open a closed year again. Whoever calls this has `session.reopen`. */
    public function reopen(AcademicSession $session): void
    {
        $session->update(['is_locked' => false, 'closed_at' => null, 'closed_by' => null]);
    }

    /**
     * The refusal a closed year gives, or null. Every service that writes exam
     * data asks this before it writes (M07-09).
     */
    public static function closedRefusal(?int $sessionId): ?string
    {
        if ($sessionId === null) {
            return null;
        }

        $session = AcademicSession::query()->find($sessionId);

        return $session?->isClosed()
            ? __(':name is closed. Its marks and results cannot change until somebody reopens the session.', ['name' => $session->name])
            : null;
    }

    /** @throws DomainRefusal */
    public static function assertOpen(?int $sessionId): void
    {
        if ($message = self::closedRefusal($sessionId)) {
            throw new DomainRefusal($message);
        }
    }

    // ============================================================ internals

    private function enrol(SessionRolloverStudent $row, SessionRollover $rollover): int
    {
        $existing = Enrollment::query()
            ->where('academic_session_id', $rollover->to_session_id)
            ->where('student_id', $row->student_id)
            ->first();

        if ($existing) {
            return 0;
        }

        $from = Enrollment::query()
            ->where('academic_session_id', $rollover->from_session_id)
            ->where('student_id', $row->student_id)
            ->first();

        Enrollment::create([
            'academic_session_id' => $rollover->to_session_id,
            'student_id' => $row->student_id,
            'school_class_id' => $row->to_class_id,
            'section_id' => $row->to_section_id,
            // Roll numbers are given out again once the class is settled.
            'roll_no' => null,
            'stream_id' => $from?->stream_id,
            'house_id' => $from?->house_id,
            'status' => 'ACTIVE',
        ]);

        return 1;
    }

    private function passOut(SessionRolloverStudent $row, ?string $inactive): int
    {
        if ($inactive && $row->student) {
            $row->student->update(['status_code' => $inactive]);
        }

        return 1;
    }

    /** The same teachers, same classes, in the new session. */
    private function copyTeachers(SessionRollover $rollover): void
    {
        foreach ([ClassTeacher::class, SubjectTeacher::class] as $model) {
            foreach ($model::query()->where('academic_session_id', $rollover->from_session_id)->get() as $row) {
                $values = collect($row->getAttributes())
                    ->except(['id', 'created_at', 'updated_at'])
                    ->put('academic_session_id', $rollover->to_session_id)
                    ->all();

                $keys = $model === ClassTeacher::class
                    ? ['academic_session_id', 'school_class_id', 'section_id']
                    : ['academic_session_id', 'school_class_id', 'section_id', 'subject_id'];

                $model::query()->updateOrCreate(collect($values)->only($keys)->all(), $values);
            }
        }
    }

    /** The next class in teaching order, or null at the top of the school. */
    private function nextClass(?SchoolClass $class, Collection $ladder): ?SchoolClass
    {
        if (! $class) {
            return null;
        }

        return $ladder->first(fn (SchoolClass $c) => $c->sequence > $class->sequence);
    }

    /** The same section name in the new class, in the new year, where it has one. */
    private function sectionFor(int $classId, ?int $sectionId, ?int $sessionId): ?int
    {
        if (! $sectionId) {
            return null;
        }

        $name = Section::query()->whereKey($sectionId)->value('name');

        return SchoolClass::find($classId)?->sectionsIn($sessionId)->get()->firstWhere('name', $name)?->id;
    }

    private function choice(mixed $value, string $default): string
    {
        return array_key_exists((string) $value, self::CHOICES) ? (string) $value : $default;
    }
}
