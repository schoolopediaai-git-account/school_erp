<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\FrontDesk\Complaint;
use App\Models\FrontDesk\ComplaintFile;
use App\Models\FrontDesk\ComplaintUpdate;
use App\Models\Guardian;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Notifications\ComplaintAssigned;
use App\Support\Access\ComplaintScope;
use App\Support\Context\SchoolContext;
use App\Support\Files\Attachment;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Complaints at the front desk (front-desk-module.md §6, M23-32..35).
 *
 * The one writer and the one reader. Who may see a complaint and who may
 * solve it is ComplaintScope's answer; this class keeps the rules of the
 * complaint itself:
 *
 *   - a complaint is OPEN when written, then IN_PROGRESS, RESOLVED or CLOSED;
 *   - RESOLVED needs what was done (`resolution`), CLOSED needs a reason;
 *   - only the resolve ability or the person it is given to may move it to
 *     or out of RESOLVED / CLOSED;
 *   - every note, status change and "given to" is a new ComplaintUpdate,
 *     never a change to an old one;
 *   - the person it is given to is told in the bell (ComplaintAssigned).
 */
class ComplaintService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly ComplaintScope $scope,
        private readonly LookupCatalogue $lookups,
        private readonly Attachment $files,
    ) {}

    // ---------------------------------------------------------------- reads

    /**
     * Complaints this login may see, oldest first within a status (the one
     * waiting longest is the one to deal with first).
     *
     * Filters: status (a code), type (a lookup code), assigned (a staff id,
     * 'none' for nobody yet), from / to (Y-m-d), search (name, mobile, words
     * of the complaint).
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Complaint>
     */
    public function query(User $user, array $filters = []): Builder
    {
        $query = $this->scope->on(Complaint::query(), $user)
            ->with(['assignedStaff', 'type', 'source']);

        $status = (string) ($filters['status'] ?? '');

        if (in_array($status, Complaint::STATUSES, true)) {
            $query->where('status', $status);
        }

        $this->filter($query, $filters);

        return $status === Complaint::RESOLVED || $status === Complaint::CLOSED
            ? $query->orderByDesc('closed_at')->orderByDesc('id')
            : $query->orderBy('complained_on')->orderBy('id');
    }

    /**
     * How many complaints of each status, under the same filters - the tab
     * counts.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    public function counts(User $user, array $filters = []): array
    {
        $query = $this->scope->on(Complaint::query(), $user);
        $this->filter($query, $filters);

        $counts = $query->toBase()
            ->selectRaw('status, COUNT(*) AS n')
            ->groupBy('status')
            ->pluck('n', 'status');

        return collect(Complaint::STATUSES)
            ->mapWithKeys(fn (string $s) => [$s => (int) ($counts[$s] ?? 0)])
            ->all();
    }

    /** One complaint, if this login may see it. */
    public function find(User $user, int $id): ?Complaint
    {
        return $this->scope->on(Complaint::query(), $user)
            ->with(['assignedStaff', 'type', 'source', 'files', 'createdBy', 'student', 'guardian', 'complainantStaff'])
            ->find($id);
    }

    /**
     * The history, newest first.
     *
     * @return Collection<int, ComplaintUpdate>
     */
    public function history(Complaint $complaint): Collection
    {
        return $complaint->updates()->with('assignedStaff')->get();
    }

    /** @param  Builder<Complaint>  $query  @param  array<string, mixed>  $filters */
    private function filter(Builder $query, array $filters): void
    {
        $typeCode = (string) ($filters['type'] ?? '');

        if ($typeCode !== '') {
            $query->where('type_id', $this->lookups->find('complaint_type', $typeCode) ?? 0);
        }

        $assigned = (string) ($filters['assigned'] ?? '');

        if ($assigned === 'none') {
            $query->whereNull('assigned_staff_id');
        } elseif ($assigned !== '' && ctype_digit($assigned)) {
            $query->where('assigned_staff_id', (int) $assigned);
        }

        if ($this->isDate($filters['from'] ?? null)) {
            $query->where('complained_on', '>=', $filters['from']);
        }

        if ($this->isDate($filters['to'] ?? null)) {
            $query->where('complained_on', '<=', $filters['to']);
        }

        $term = trim((string) ($filters['search'] ?? ''));

        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(fn (Builder $q) => $q
                ->where('complainant_name', 'like', $like)
                ->orWhere('mobile', 'like', $like)
                ->orWhere('description', 'like', $like));
        }
    }

    private function isDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }

    // ----------------------------------------------------- the pick lists

    /**
     * Staff a complaint may be given to, or a staff complainant picked from.
     *
     * @return array<int, string>
     */
    public function staffOptions(?int $keep = null): array
    {
        return Staff::query()
            ->where(fn (Builder $q) => $q->where('status', 'ACTIVE')->when($keep, fn (Builder $k) => $k->orWhere('id', $keep)))
            ->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'first_name', 'middle_name', 'last_name'])
            ->mapWithKeys(fn (Staff $s) => [(int) $s->id => $s->fullName()])
            ->all();
    }

    /**
     * The students of one class and section this session.
     *
     * @return array<int, string>
     */
    public function studentOptions(?int $classId, ?int $sectionId): array
    {
        if (! $classId || ! $sectionId) {
            return [];
        }

        return Enrollment::query()
            ->where('academic_session_id', $this->context->sessionId() ?? 0)
            ->where('school_class_id', $classId)
            ->where('section_id', $sectionId)
            ->whereHas('student', fn (Builder $s) => $s->where('status', 'ACTIVE'))
            ->with('student:id,first_name,middle_name,last_name,admission_no')
            ->orderBy('roll_no')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->mapWithKeys(fn (Enrollment $e) => [(int) $e->student_id => trim($e->student->fullName().' ('.$e->student->admission_no.')')])
            ->all();
    }

    /**
     * Parents whose name or mobile matches - at most ten.
     *
     * @return list<array{id: int, name: string, label: string}>
     */
    public function searchParents(string $term): array
    {
        $term = trim($term);

        if (mb_strlen($term) < 2) {
            return [];
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        return Guardian::query()
            ->where(fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('mobile', 'like', $like))
            ->orderBy('name')
            ->limit(10)
            ->get()
            ->map(function (Guardian $g) {
                $children = $g->family_id
                    ? Student::query()->where('family_id', $g->family_id)->limit(3)->get(['first_name', 'last_name'])->map(fn (Student $s) => $s->fullName())->implode(', ')
                    : '';

                return [
                    'id' => (int) $g->id,
                    'name' => (string) $g->name,
                    'label' => collect([$g->relationshipLabel(), $g->mobile, $children !== '' ? __('Parent of :names', ['names' => $children]) : null])->filter()->implode(' · '),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The name and mobile of somebody picked as the complainant - what the
     * form fills in by itself.
     *
     * @return array{name: string, mobile: string}|null
     */
    public function complainant(string $type, ?int $id): ?array
    {
        if (! $id) {
            return null;
        }

        switch ($type) {
            case Complaint::PARENT:
                $g = Guardian::query()->find($id);

                return $g ? ['name' => (string) $g->name, 'mobile' => (string) $g->mobile] : null;

            case Complaint::STAFF:
                $s = Staff::query()->find($id);

                return $s ? ['name' => $s->fullName(), 'mobile' => (string) $s->mobile] : null;

            case Complaint::STUDENT:
                $st = Student::query()->find($id);

                if (! $st) {
                    return null;
                }

                // The family's contact: the primary one first, then whoever has a mobile.
                $mobile = Guardian::query()->where('family_id', $st->family_id ?? 0)
                    ->whereNotNull('mobile')->where('mobile', '!=', '')
                    ->orderByDesc('is_primary_contact')->orderBy('id')
                    ->value('mobile');

                return ['name' => $st->fullName(), 'mobile' => (string) $mobile];
        }

        return null;
    }

    // --------------------------------------------------------------- writes

    /**
     * Write a new complaint, or change one's details.
     *
     * $data: complainant_type, complainant_id? (guardian / staff / student id),
     * complainant_name (OTHER), mobile?, type (lookup code), source? (code),
     * description, complained_on? (today), assigned_staff_id?.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(User $user, array $data, ?UploadedFile $file = null, ?Complaint $complaint = null): Complaint
    {
        if ($complaint ? ! $this->scope->mayEdit($user) : ! $this->scope->mayAdd($user)) {
            throw new DomainRefusal(__('You cannot :what complaints. Ask the admin.', ['what' => $complaint ? __('change') : __('add')]));
        }

        $kind = (string) ($data['complainant_type'] ?? '');

        if (! in_array($kind, Complaint::COMPLAINANT_TYPES, true)) {
            throw DomainRefusal::forField('complainant_type', __('Choose who made the complaint.'));
        }

        $personId = ($data['complainant_id'] ?? null) ? (int) $data['complainant_id'] : null;
        $name = trim((string) ($data['complainant_name'] ?? ''));
        $keys = ['guardian_id' => null, 'complainant_staff_id' => null, 'student_id' => null];

        if ($kind === Complaint::OTHER) {
            if ($name === '') {
                throw DomainRefusal::forField('complainant_name', __('Write the name of the person.'));
            }
        } else {
            $person = $this->complainant($kind, $personId);

            if ($person === null) {
                throw DomainRefusal::forField('complainant_id', match ($kind) {
                    Complaint::PARENT => __('Find and pick the parent.'),
                    Complaint::STAFF => __('Pick the staff member.'),
                    default => __('Pick the student.'),
                });
            }

            $name = $person['name'];
            $keys[match ($kind) {
                Complaint::PARENT => 'guardian_id',
                Complaint::STAFF => 'complainant_staff_id',
                default => 'student_id',
            }] = $personId;
        }

        if (mb_strlen($name) > 120) {
            throw DomainRefusal::forField('complainant_name', __('Keep the name under 120 letters.'));
        }

        $mobile = preg_replace('/\D/', '', (string) ($data['mobile'] ?? '')) ?? '';

        if ($mobile !== '' && strlen($mobile) !== 10) {
            throw DomainRefusal::forField('mobile', __('The mobile number must have 10 digits.'));
        }

        $typeCode = (string) ($data['type'] ?? '');

        if ($typeCode === '' || ! in_array($typeCode, $this->lookups->codes('complaint_type'), true)) {
            throw DomainRefusal::forField('type', __('Choose what the complaint is about.'));
        }

        $sourceCode = (string) ($data['source'] ?? '');

        if ($sourceCode !== '' && ! in_array($sourceCode, $this->lookups->codes('complaint_source'), true)) {
            throw DomainRefusal::forField('source', __('Choose how the complaint came in.'));
        }

        $description = trim((string) ($data['description'] ?? ''));

        if ($description === '') {
            throw DomainRefusal::forField('description', __('Write what the complaint is.'));
        }

        if (mb_strlen($description) > 5000) {
            throw DomainRefusal::forField('description', __('Keep the complaint under 5000 letters.'));
        }

        $today = CarbonImmutable::today()->toDateString();
        $on = (string) (($data['complained_on'] ?? '') ?: ($complaint?->complained_on?->toDateString() ?? $today));

        if (! $this->isDate($on)) {
            throw DomainRefusal::forField('complained_on', __('Give the date as day, month and year.'));
        }

        if ($on > $today) {
            throw DomainRefusal::forField('complained_on', __('The date cannot be in the future.'));
        }

        $assignee = ($data['assigned_staff_id'] ?? null) ? (int) $data['assigned_staff_id'] : null;

        if ($assignee !== null && ! Staff::query()->whereKey($assignee)->exists()) {
            throw DomainRefusal::forField('assigned_staff_id', __('That staff member is not on the list.'));
        }

        $attributes = $keys + [
            'complainant_type' => $kind,
            'complainant_name' => $name,
            'mobile' => $mobile !== '' ? $mobile : null,
            'type_id' => $this->lookups->id('complaint_type', $typeCode),
            'source_id' => $sourceCode !== '' ? $this->lookups->id('complaint_source', $sourceCode) : null,
            'description' => $description,
            'complained_on' => $on,
            'assigned_staff_id' => $assignee,
            'updated_by' => $user->id,
        ];

        $stored = $file ? $this->files->store(
            $file,
            'complaints/'.$this->context->schoolId(),
            ComplaintFile::MIMES,
            ComplaintFile::MAX_KB,
            __('Attach a photo, a PDF or a Word file.'),
            'file',
        ) : null;

        $previous = $complaint ? ($complaint->assigned_staff_id !== null ? (int) $complaint->assigned_staff_id : null) : null;

        try {
            $saved = DB::transaction(function () use ($complaint, $attributes, $assignee, $previous, $user, $stored) {
                if ($complaint) {
                    $complaint->update($attributes);
                } else {
                    $complaint = Complaint::create($attributes + [
                        'status' => Complaint::OPEN,
                        'created_by' => $user->id,
                    ]);

                    $this->writeUpdate($complaint, $user, null, Complaint::OPEN, __('Complaint written.'));
                }

                if ($assignee !== $previous) {
                    $this->giveTo($complaint, $user, $assignee, null);
                }

                if ($stored) {
                    ComplaintFile::create($stored + ['complaint_id' => $complaint->id, 'created_by' => $user->id]);
                }

                return $complaint;
            });
        } catch (\Throwable $e) {
            if ($stored) {
                $this->files->forget($stored['attachment_disk'], $stored['attachment_path']);
            }

            throw $e;
        }

        if ($assignee !== null && $assignee !== $previous) {
            $this->notifyAssignee($saved, $user);
        }

        return $saved->fresh(['assignedStaff', 'type', 'source', 'files']) ?? $saved;
    }

    /**
     * Give the complaint to somebody else, or to nobody. The new person is
     * told in the bell.
     */
    public function assign(User $user, Complaint $complaint, ?int $staffId, ?string $note = null): Complaint
    {
        if (! $this->scope->mayEdit($user) || ! $this->scope->sees($user, $complaint)) {
            throw new DomainRefusal(__('Only the front desk can give a complaint to somebody.'));
        }

        if ($staffId !== null && ! Staff::query()->whereKey($staffId)->exists()) {
            throw DomainRefusal::forField('assigned_staff_id', __('That staff member is not on the list.'));
        }

        $previous = $complaint->assigned_staff_id !== null ? (int) $complaint->assigned_staff_id : null;

        if ($staffId === $previous) {
            throw DomainRefusal::forField('assigned_staff_id', $staffId === null
                ? __('Nobody is looking into it already.')
                : __('It is already given to that person.'));
        }

        DB::transaction(function () use ($complaint, $user, $staffId, $note) {
            $locked = Complaint::query()->lockForUpdate()->findOrFail($complaint->id);
            $locked->update(['assigned_staff_id' => $staffId, 'updated_by' => $user->id]);
            $this->giveTo($locked, $user, $staffId, $note);
        });

        $complaint->refresh();

        if ($staffId !== null) {
            $this->notifyAssignee($complaint, $user);
        }

        return $complaint;
    }

    /**
     * Write a note, and move the status if asked.
     *
     * $data: note?, status? (a code; the same as now for a note alone),
     * resolution? (needed for RESOLVED), seen_status? (the status the
     * screen showed - refused if somebody else moved it meanwhile).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $user, Complaint $complaint, array $data): Complaint
    {
        if (! $this->scope->mayUpdate($user, $complaint)) {
            throw new DomainRefusal(__('You cannot write on this complaint.'));
        }

        $to = (string) (($data['status'] ?? '') ?: $complaint->status);

        if (! in_array($to, Complaint::STATUSES, true)) {
            throw DomainRefusal::forField('status', __('Choose a status from the list.'));
        }

        $note = trim((string) ($data['note'] ?? ''));
        $resolution = trim((string) ($data['resolution'] ?? ''));

        if (mb_strlen($note) > 5000 || mb_strlen($resolution) > 5000) {
            throw DomainRefusal::forField($to === Complaint::RESOLVED ? 'resolution' : 'note', __('Keep it under 5000 letters.'));
        }

        return DB::transaction(function () use ($user, $complaint, $to, $note, $resolution, $data) {
            // Locked, and read again: two people at the desk must not both
            // move it from the same status.
            $locked = Complaint::query()->lockForUpdate()->findOrFail($complaint->id);
            $from = $locked->status;
            $seen = (string) ($data['seen_status'] ?? '');

            if ($seen !== '' && $seen !== $from) {
                throw new DomainRefusal(__('Somebody else changed this complaint just now. It is now :status. Look again before you save.', ['status' => Complaint::statusLabel($from)]));
            }

            $moving = $to !== $from;
            $final = [Complaint::RESOLVED, Complaint::CLOSED];

            if ($moving && (in_array($to, $final, true) || in_array($from, $final, true)) && ! $this->scope->mayResolve($user, $locked)) {
                throw DomainRefusal::forField('status', __('Only the person it is given to, or the heads, can mark a complaint solved or closed, or open it again.'));
            }

            if (! $moving && $note === '') {
                throw DomainRefusal::forField('note', __('Write a note, or choose a new status.'));
            }

            $attributes = ['status' => $to, 'updated_by' => $user->id];

            if ($moving && $to === Complaint::RESOLVED) {
                if ($resolution === '') {
                    throw DomainRefusal::forField('resolution', __('Write what was done to solve it.'));
                }

                $attributes += ['resolution' => $resolution, 'closed_at' => now()];
                $note = $note !== '' ? $resolution."\n\n".$note : $resolution;
            } elseif ($moving && $to === Complaint::CLOSED) {
                if ($note === '') {
                    throw DomainRefusal::forField('note', __('Write why it is being closed without a fix.'));
                }

                $attributes += ['closed_at' => now()];
            } elseif ($moving && in_array($from, $final, true)) {
                // Opened again: no longer solved or closed.
                $attributes += ['closed_at' => null, 'resolution' => null];
            }

            if ($moving) {
                $locked->update($attributes);
            }

            $this->writeUpdate($locked, $user, $from, $to, $note !== '' ? $note : null);

            return $locked->fresh(['assignedStaff', 'type', 'source', 'files']) ?? $locked;
        });
    }

    /** Remove is a soft delete: the complaint, its history and files stay. */
    public function delete(User $user, Complaint $complaint): void
    {
        if (! $this->scope->mayRemove($user)) {
            throw new DomainRefusal(__('You cannot remove complaints. Ask the admin.'));
        }

        $complaint->delete();
    }

    // ------------------------------------------------------------ the file

    /** A file of a complaint this login may see, or null. */
    public function file(User $user, int $fileId): ?ComplaintFile
    {
        $file = ComplaintFile::query()->find($fileId);

        if (! $file) {
            return null;
        }

        $complaint = Complaint::query()->find($file->complaint_id);

        return $complaint && $this->scope->sees($user, $complaint) ? $file : null;
    }

    public function download(ComplaintFile $file): StreamedResponse
    {
        return $this->files->download(
            $file->attachment_disk,
            $file->attachment_path,
            $file->attachment_name,
            $file->attachment_mime,
            'complaint',
        );
    }

    // ------------------------------------------------------------- helpers

    private function writeUpdate(Complaint $complaint, User $user, ?string $from, string $to, ?string $note, ?int $assignee = null): ComplaintUpdate
    {
        return ComplaintUpdate::create([
            'school_id' => $complaint->school_id,
            'complaint_id' => $complaint->id,
            'note' => $note,
            'status_from' => $from,
            'status_to' => $to,
            'assigned_staff_id' => $assignee,
            'user_id' => $user->id,
            'user_name' => mb_substr((string) $user->name, 0, 120),
            'created_at' => now(),
        ]);
    }

    private function giveTo(Complaint $complaint, User $user, ?int $staffId, ?string $note): void
    {
        $name = $staffId ? Staff::query()->find($staffId)?->fullName() : null;
        $line = $name !== null ? __('Given to :name.', ['name' => $name]) : __('No longer given to anybody.');
        $note = trim((string) $note);

        $this->writeUpdate($complaint, $user, $complaint->status, $complaint->status, $note !== '' ? $line."\n\n".$note : $line, $staffId);
    }

    private function notifyAssignee(Complaint $complaint, User $from): void
    {
        $staff = $complaint->assigned_staff_id ? Staff::query()->with('user')->find($complaint->assigned_staff_id) : null;
        $login = $staff?->user;

        // Nobody to tell: no login, or they gave it to themselves.
        if (! $login instanceof User || $login->is($from)) {
            return;
        }

        $login->notify(new ComplaintAssigned(
            $complaint,
            (string) $from->name,
            (string) ($this->lookups->label($complaint->type_id !== null ? (int) $complaint->type_id : null) ?? __('Complaint')),
        ));
    }
}
