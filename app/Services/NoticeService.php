<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Notice;
use App\Models\NoticeRecipient;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Notifications\NoticePublished;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Access\ViewAs;
use App\Support\Context\SchoolContext;
use App\Support\Files\Attachment;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Push\Audience;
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
use Throwable;

/**
 * The notice board (M23-05): what goes up, who may see it, and when it comes
 * down again.
 *
 * The one writer (G-3). Two things live here and nowhere else:
 *
 *   - **who a notice is for.** Audience is answered once, in `visibleTo()`,
 *     and every surface asks it - the board, the dashboard, the API. A screen
 *     that filtered for itself would be the one that shows the heads' notice
 *     to a teacher;
 *   - **what "on the board" means.** Published, started, not expired. A draft
 *     is nobody's business but its author's, and an expired notice is off the
 *     board without anybody having to remember to remove it.
 *
 * Publishing also rings the bell for the audience, through the same
 * notification path the leave module uses - a notice nobody notices is a
 * notice board on a wall in a corridor.
 *
 * Audience is one of four staff groups, or CUSTOM: chosen roles, members of
 * staff, students and classes, in any mix (NoticeRecipient). A student's
 * notice is read by the logins of that student's parents; a class's, by the
 * parents of whoever is in it when they look. Parents read CUSTOM notices
 * only - the four groups are the staff's, and "ALL" always meant all staff.
 */
class NoticeService
{
    /** Roles that count as "heads" for a HEADS-only notice. */
    /** Sees every notice on the board, not only their own (owner, 2026-12-04). */
    public const SEES_ALL = 'notices.all';

    private const HEAD_ROLES = ['super_admin', 'admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department'];

    /** How many readers a search answers with, at most, whatever is asked. */
    private const SEARCH_CAP = 50;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly TeachingScope $teaching,
        private readonly ParentScope $parents,
        private readonly Attachment $files,
        private readonly LookupCatalogue $lookups,
        private readonly FeeDuesReportService $dues,
    ) {}

    // --------------------------------------------------------------- writes

    /**
     * Write a notice, or change one.
     *
     * $data: title, body?, kind, audience, recipients? (CUSTOM), event_on?,
     * event_time?, venue?, publish_on?, expires_on?, is_pinned?, link_url?,
     * remove_attachment? (bool).
     *
     * The document comes as its own argument, $attachment, rather than inside
     * $data: it is an upload, not a value from the form. Sending one replaces
     * the file already there; remove_attachment takes it off; leaving both
     * out keeps it. The old file is deleted only once the row that no longer
     * names it is committed.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(array $data, ?Notice $notice = null, ?int $userId = null, ?UploadedFile $attachment = null): Notice
    {
        $title = trim((string) ($data['title'] ?? ''));

        if ($title === '') {
            throw DomainRefusal::forField('title', __('A notice needs a title.'));
        }

        $kind = ($data['kind'] ?? Notice::NOTICE) === Notice::EVENT ? Notice::EVENT : Notice::NOTICE;
        $eventOn = ($data['event_on'] ?? '') ?: null;

        // An event with no date is a notice that will never appear under
        // "Coming up", which is the one thing its author wanted.
        if ($kind === Notice::EVENT && ! $eventOn) {
            throw DomainRefusal::forField('event_on', __('An event needs the date it happens on.'));
        }

        $audience = in_array($data['audience'] ?? null, Notice::AUDIENCES, true) ? $data['audience'] : 'ALL';

        // Checked before anything is written: a CUSTOM notice with nobody on
        // it is a notice nobody can read, and an id from another school - or
        // one removed since the form was opened - is not a reader.
        $recipients = $audience === Notice::CUSTOM
            ? $this->checkedRecipients((array) ($data['recipients'] ?? []))
            : [];
        $publishOn = ($data['publish_on'] ?? '') ?: CarbonImmutable::today()->toDateString();
        $expiresOn = ($data['expires_on'] ?? '') ?: null;

        if ($expiresOn && $expiresOn < $publishOn) {
            throw DomainRefusal::forField('expires_on', __('A notice cannot come down before it goes up.'));
        }

        $attributes = [
            'title' => $title,
            'body' => trim((string) ($data['body'] ?? '')) ?: null,
            'kind' => $kind,
            'audience' => $audience,
            'event_on' => $kind === Notice::EVENT ? $eventOn : null,
            'event_time' => $kind === Notice::EVENT ? (($data['event_time'] ?? '') ?: null) : null,
            'venue' => $kind === Notice::EVENT ? (trim((string) ($data['venue'] ?? '')) ?: null) : null,
            'publish_on' => $publishOn,
            'expires_on' => $expiresOn,
            'is_pinned' => (bool) ($data['is_pinned'] ?? false),
            'link_url' => WebLink::normalise($data['link_url'] ?? null),
        ];

        // Stored last, once everything else has been found in order: a
        // refused date should not leave an orphan file on the disk.
        $stored = $attachment ? $this->files->store(
            $attachment,
            'notices/'.$this->context->schoolId(),
            Notice::ATTACHMENT_MIMES,
            Notice::MAX_ATTACHMENT_KB,
            __('Attach a PDF, a Word file or a photo.'),
        ) : null;
        $removing = ! empty($data['remove_attachment']);
        $oldFile = $notice && ($stored || $removing) && $notice->hasAttachment()
            ? [$notice->attachment_disk, $notice->attachment_path]
            : null;

        if ($stored) {
            $attributes += $stored;
        } elseif ($removing) {
            $attributes += Attachment::cleared();
        }

        try {
            $saved = $this->write($notice, $attributes, $recipients, $userId);
        } catch (Throwable $e) {
            // The row was never written, so the file just stored names nothing.
            $this->files->forget($stored['attachment_disk'] ?? null, $stored['attachment_path'] ?? null);

            throw $e;
        }

        if ($oldFile) {
            $this->files->forget($oldFile[0], $oldFile[1]);
        }

        return $saved;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, list<int|string>>  $recipients
     */
    private function write(?Notice $notice, array $attributes, array $recipients, ?int $userId): Notice
    {
        return DB::transaction(function () use ($notice, $attributes, $recipients, $userId) {
            if ($notice) {
                $notice->update($attributes);
            } else {
                $notice = Notice::create($attributes + [
                    'status' => Notice::DRAFT,
                    'created_by' => $userId,
                ]);
            }

            // Replaced, not merged: the form holds the whole list, so what it
            // sends is the answer. A notice moved back to a group loses its
            // chosen readers here too - they would otherwise still read it.
            $notice->recipients()->delete();

            $now = now();
            $rows = [];

            foreach ($recipients as $type => $ids) {
                foreach ($ids as $id) {
                    // Every row has all three columns: one insert needs the same keys.
                    $rows[] = array_merge([
                        'school_id' => $notice->school_id,
                        'notice_id' => $notice->id,
                        'recipient_type' => $type,
                        'role_id' => null,
                        'staff_id' => null,
                        'student_id' => null,
                        'school_class_id' => null,
                        'section_id' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $type === NoticeRecipient::SCHOOL_CLASS
                        ? array_combine(['school_class_id', 'section_id'], $this->classPair($id))
                        : [NoticeRecipient::COLUMNS[$type] => $id]);
                }
            }

            if ($rows !== []) {
                NoticeRecipient::query()->insert($rows);
            }

            return $notice->fresh(['recipients']);
        });
    }

    /**
     * The chosen readers, each id checked against its own table in this
     * school: roles that sign in (not super admin), staff and students not
     * removed.
     *
     * @param  array<array-key, mixed>  $given
     * @return array<string, list<int|string>> recipient type => ids; a class as "12", a section of it as "12:3"
     */
    private function checkedRecipients(array $given): array
    {
        $ids = fn (string $key): array => collect((array) ($given[$key] ?? []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()->values()->all();

        $chosen = [
            NoticeRecipient::ROLE => $ids('roles'),
            NoticeRecipient::STAFF => $ids('staff'),
            NoticeRecipient::STUDENT => $ids('students'),
            NoticeRecipient::SCHOOL_CLASS => $this->checkedClasses((array) ($given['classes'] ?? [])),
        ];

        if (array_merge(...array_values($chosen)) === []) {
            throw DomainRefusal::forField('recipients', __('Choose at least one class, role, member of staff or student.'));
        }

        $known = [
            NoticeRecipient::ROLE => $this->recipientRoleQuery()->whereKey($chosen[NoticeRecipient::ROLE])->count(),
            NoticeRecipient::STAFF => Staff::query()->whereKey($chosen[NoticeRecipient::STAFF])->count(),
            NoticeRecipient::STUDENT => Student::query()->whereKey($chosen[NoticeRecipient::STUDENT])->count(),
        ];

        foreach (array_intersect_key($chosen, $known) as $type => $list) {
            if ($known[$type] !== count($list)) {
                throw DomainRefusal::forField('recipients', match ($type) {
                    NoticeRecipient::ROLE => __('One of the chosen roles cannot be sent a notice. Choose the roles again.'),
                    NoticeRecipient::STAFF => __('One of the chosen members of staff is no longer in the school. Choose again.'),
                    default => __('One of the chosen students is no longer in the school. Choose again.'),
                });
            }
        }

        return $chosen;
    }

    /** @return array{0: int, 1: int|null} the class and the section of "12" or "12:3" */
    private function classPair(int|string $key): array
    {
        [$class, $section] = array_pad(explode(':', (string) $key), 2, null);

        return [(int) $class, $section ? (int) $section : null];
    }

    /**
     * Ticked classes: each one the school has, each section one its class has.
     * A whole class takes the place of its sections.
     *
     * @param  array<array-key, mixed>  $given
     * @return list<string>
     */
    private function checkedClasses(array $given): array
    {
        $keys = collect($given)->filter(fn ($k) => is_scalar($k) && preg_match('/^\d+(:\d+)?$/', (string) $k))->map(fn ($k) => (string) $k)->unique();

        if ($keys->isEmpty()) {
            return [];
        }

        $whole = $keys->reject(fn (string $k) => str_contains($k, ':'));
        $keys = $keys->reject(fn (string $k) => str_contains($k, ':') && $whole->contains(explode(':', $k)[0]))->values();
        $classes = SchoolClass::query()->with('sections')->whereKey($keys->map(fn (string $k) => $this->classPair($k)[0])->unique()->all())->get()->keyBy('id');

        foreach ($keys as $key) {
            [$class, $section] = $this->classPair($key);

            if (! $classes->has($class) || ($section && ! $classes[$class]->sections->contains('id', $section))) {
                throw DomainRefusal::forField('recipients', __('One of the chosen classes is no longer in the school. Choose the classes again.'));
            }
        }

        return $keys->all();
    }

    /**
     * The students now in these classes.
     *
     * @param  iterable<int|string>  $keys
     * @return Builder<Enrollment>
     */
    private function enrolledIn(iterable $keys, int $sessionId): Builder
    {
        return Enrollment::query()
            ->where('enrollments.academic_session_id', $sessionId)
            ->where('enrollments.status', 'ACTIVE')
            ->where(fn (Builder $any) => $this->inClasses($any, $keys));
    }

    /**
     * In any of these classes ("12") or sections of them ("12:3").
     *
     * @param  Builder<Enrollment>  $any
     * @param  iterable<int|string>  $keys
     */
    private function inClasses(Builder $any, iterable $keys): void
    {
        // No class is nobody, not everybody.
        $any->whereRaw('1 = 0');

        foreach ($keys as $key) {
            [$class, $section] = $this->classPair($key);
            $any->orWhere(fn (Builder $q) => $q->where('enrollments.school_class_id', $class)
                ->when($section, fn (Builder $s) => $s->where('enrollments.section_id', $section)));
        }
    }

    /**
     * How many students the ticked classes hold now.
     *
     * @param  array<array-key, mixed>  $keys
     */
    public function classReach(array $keys): int
    {
        $sessionId = $this->context->sessionId();

        return $sessionId ? $this->enrolledIn(array_filter($keys, fn ($k) => preg_match('/^\d+(:\d+)?$/', (string) $k)), $sessionId)
            ->whereHas('student')->distinct()->count('enrollments.student_id') : 0;
    }

    /**
     * Every running class with its sections, and the students in each - for
     * ticking. Sections hang under their class, never in one list with it.
     *
     * @return list<array{id: int, name: string, students: int, sections: list<array{id: int, name: string, students: int}>}>
     */
    public function classList(): array
    {
        $counts = Enrollment::query()->where('enrollments.academic_session_id', $this->context->sessionId())
            ->where('enrollments.status', 'ACTIVE')->whereHas('student')
            ->get(['school_class_id', 'section_id']);
        $byClass = $counts->countBy('school_class_id');
        $bySection = $counts->countBy(fn (Enrollment $e) => $e->school_class_id.':'.$e->section_id);

        return SchoolClass::query()->where('is_active', true)->with('sections')->ordered()->get()
            ->map(fn (SchoolClass $c) => [
                'id' => (int) $c->id,
                'name' => (string) $c->name,
                'students' => (int) ($byClass[$c->id] ?? 0),
                'sections' => $c->sections->where('pivot.is_active', true)->map(fn ($s) => [
                    'id' => (int) $s->id,
                    'name' => (string) $s->name,
                    'students' => (int) ($bySection[$c->id.':'.$s->id] ?? 0),
                ])->values()->all(),
            ])->values()->all();
    }

    /**
     * Put it on the board, and tell the people it is for.
     *
     * Publishing twice does not tell anybody twice: a notice already on the
     * board is left alone, because the second press is somebody wondering
     * whether the first one worked.
     */
    public function publish(Notice $notice, ?int $userId = null): Notice
    {
        if ($notice->isPublished()) {
            return $notice;
        }

        $notice->update([
            'status' => Notice::PUBLISHED,
            'published_at' => now(),
            'published_by' => $userId,
        ]);

        $notice = $notice->fresh();

        $this->tell($notice, $userId);

        return $notice;
    }

    /** Off the board, but kept - what was announced is part of the record. */
    public function archive(Notice $notice): Notice
    {
        $notice->update(['status' => Notice::ARCHIVED]);

        return $notice->fresh();
    }

    public function delete(Notice $notice): void
    {
        if ($notice->isPublished()) {
            throw new DomainRefusal(__('This notice is on the board. Take it down first — what the school announced is part of its record.'));
        }

        $notice->delete();
    }

    // ------------------------------------------------------------ the file

    /**
     * A short-lived signed address for the notice's document - what the
     * screens link to and what the app opens in the phone's browser, which
     * holds no API token. Only handed to somebody who may read the notice,
     * or - for a draft - to the board screen, which only notices.manage opens.
     */
    public function attachmentUrl(Notice $notice, int $minutes = 30): ?string
    {
        if (! $notice->hasAttachment()) {
            return null;
        }

        return URL::temporarySignedRoute('notice.attachment', now()->addMinutes($minutes), ['notice' => $notice->id]);
    }

    public function download(Notice $notice): StreamedResponse
    {
        return $this->files->download(
            $notice->attachment_disk,
            $notice->attachment_path,
            $notice->attachment_name,
            $notice->attachment_mime,
            'notice',
        );
    }

    public function pin(Notice $notice, bool $pinned): Notice
    {
        $notice->update(['is_pinned' => $pinned]);

        return $notice->fresh();
    }

    // ---------------------------------------------------------------- reads

    /**
     * The management screen's list: everything, newest first, filtered.
     *
     * Besides a stored status, $status takes the three slices the screen's
     * figures count - LIVE, UPCOMING and EXPIRING - built from the same scopes
     * as summary(), so a figure and the list it opens always agree.
     *
     * @return Collection<int, Notice>
     */
    public function board(string $status = 'ALL', ?string $kind = null): Collection
    {
        return $this->boardQuery($status, $kind)->get();
    }

    /**
     * board() as a query, for a page of it (Notice board: 99 notices and
     * their 10,000 recipients drawn at once took over a second, owner
     * 2026-12-04).
     *
     * @return Builder<Notice>
     */
    public function boardQuery(string $status = 'ALL', ?string $kind = null, ?User $viewer = null, ?string $from = null, ?string $to = null): Builder
    {
        $today = CarbonImmutable::today();

        return $this->sentList($viewer)
            ->when($from || $to, fn (Builder $q) => $this->sentBetween($q, $from, $to))
            ->when($status === 'LIVE', fn (Builder $q) => $q->live($today))
            ->when($status === 'UPCOMING', fn (Builder $q) => $q->published()->upcoming($today))
            ->when($status === 'EXPIRING', fn (Builder $q) => $this->expiring($q, $today))
            ->when(in_array($status, [Notice::DRAFT, Notice::PUBLISHED, Notice::ARCHIVED], true), fn (Builder $q) => $q->where('status', $status))
            ->when($kind, fn (Builder $q) => $q->where('kind', $kind))
            ->with(['publishedBy.staff.photo', 'createdBy'])
            ->afterQuery(fn ($notices) => Notice::loadAudienceNames($notices))
            // Newest sent first, by the date and time the card shows (owner,
            // 2026-12-04). The dashboard keeps boardOrder(): pinned first.
            ->orderByRaw('COALESCE(notices.published_at, notices.created_at) DESC')
            ->orderByDesc('notices.id');
    }

    /**
     * What this person sees on their dashboard: live, and meant for them.
     *
     * @return Collection<int, Notice>
     */
    public function forUser(?User $user, ?int $limit = 5, ?CarbonInterface $on = null): Collection
    {
        if (! $user) {
            return collect();
        }

        return Notice::query()
            ->live($on ?? CarbonImmutable::today())
            ->where(fn (Builder $q) => $this->visibleTo($q, $user))
            ->with(['publishedBy.staff.photo'])
            ->afterQuery(fn ($notices) => Notice::loadAudienceNames($notices))
            ->boardOrder()
            ->when($limit, fn (Builder $q) => $q->limit($limit))
            ->get();
    }

    /**
     * Events still to come, for the "Coming up" panel. An event shows once it
     * is published even if its notice period has not started - somebody needs
     * to know a meeting is coming before the reminder goes up.
     *
     * @return Collection<int, Notice>
     */
    public function upcomingFor(?User $user, int $limit = 4, ?CarbonInterface $from = null): Collection
    {
        if (! $user) {
            return collect();
        }

        return Notice::query()
            ->published()
            ->upcoming($from ?? CarbonImmutable::today())
            ->where(fn (Builder $q) => $this->visibleTo($q, $user))
            ->with(['publishedBy.staff.photo'])
            ->afterQuery(fn ($notices) => Notice::loadAudienceNames($notices))
            ->limit($limit)
            ->get();
    }

    /**
     * The audience rule, in one place.
     *
     * Teaching and office are read from the **staff record**, not the login
     * role: a teacher who is also the exam coordinator still teaches, and it
     * is the staff row that says so. Somebody with no staff record - an office
     * login that belongs to no one person - sees the all-staff notices and the
     * heads' notices if their role is a head's.
     *
     * A CUSTOM notice is seen by a login whose role is chosen, whose staff
     * record is chosen, or - a parent's login - one of whose children is
     * chosen. A parent sees nothing else: the four groups are staff notices.
     *
     * One query whatever the audience: the chosen readers are asked through
     * EXISTS, so a board of fifty notices is not fifty lookups.
     *
     * @param  Builder<Notice>  $query
     * @return Builder<Notice>
     */
    private function visibleTo(Builder $query, User $user): Builder
    {
        if ($this->isParentLogin($user)) {
            $children = $this->parents->childIds($user) ?? [];

            return $query->where('audience', Notice::CUSTOM)
                ->whereExists(fn (QueryBuilder $r) => $this->chosenReaders($r, $user->role_id, null, $children));
        }

        $staffId = $user->staff?->id;

        return $query->where(fn (Builder $q) => $q
            ->whereIn('audience', $this->groupsOf($user))
            ->orWhere(fn (Builder $custom) => $custom
                ->where('audience', Notice::CUSTOM)
                ->whereExists(fn (QueryBuilder $r) => $this->chosenReaders($r, $user->role_id, $staffId, []))));
    }

    /**
     * The EXISTS behind visibleTo(): a recipient row of this notice naming
     * this role, this member of staff, or one of these children.
     *
     * @param  list<int>  $children
     */
    private function chosenReaders(QueryBuilder $rows, ?int $roleId, ?int $staffId, array $children): void
    {
        $rows->select(DB::raw(1))
            ->from('notice_recipients')
            ->whereColumn('notice_recipients.notice_id', 'notices.id')
            ->where(function (QueryBuilder $any) use ($roleId, $staffId, $children) {
                // Nothing to match is a match on nothing, not on everything.
                $any->whereRaw('1 = 0');

                if ($roleId) {
                    $any->orWhere('notice_recipients.role_id', $roleId);
                }

                if ($staffId) {
                    $any->orWhere('notice_recipients.staff_id', $staffId);
                }

                if ($children !== []) {
                    $any->orWhereIn('notice_recipients.student_id', $children);

                    // A child now in a chosen class (and section, if one is
                    // named), in the notice's own session.
                    $any->orWhereExists(fn (QueryBuilder $e) => $e->select(DB::raw(1))
                        ->from('enrollments')
                        ->whereIn('enrollments.student_id', $children)
                        ->where('enrollments.status', 'ACTIVE')
                        ->whereColumn('enrollments.academic_session_id', 'notices.academic_session_id')
                        ->whereColumn('enrollments.school_class_id', 'notice_recipients.school_class_id')
                        ->where(fn (QueryBuilder $s) => $s->whereNull('notice_recipients.section_id')
                            ->orWhereColumn('enrollments.section_id', 'notice_recipients.section_id')));
                }
            });
    }

    /** @return list<string> the staff groups this login belongs to */
    private function groupsOf(User $user): array
    {
        $staff = $user->staff;
        $groups = ['ALL'];

        if ($staff?->is_teaching) {
            $groups[] = 'TEACHING';
        }

        if ($staff && ! $staff->is_teaching) {
            $groups[] = 'OFFICE';
        }

        if (in_array($user->role?->code, self::HEAD_ROLES, true)) {
            $groups[] = 'HEADS';
        }

        return $groups;
    }

    /**
     * A parent's login: one with no staff record that holds a parent role or
     * reaches children through its guardian (ParentScope). A parent-role login
     * not yet linked to a family is still a parent - it reads no staff notice,
     * it just has no children to be addressed through yet. A member of staff
     * who is also a parent here is read as staff, as everywhere else.
     */
    public function readsAsParent(?User $user): bool
    {
        return $user !== null && $this->isParentLogin($user);
    }

    private function isParentLogin(User $user): bool
    {
        // A member of staff in the app's Parent view (ViewAs) reads as the parent.
        if (app(ViewAs::class)->isParent($user)) {
            return true;
        }

        if ($user->staff) {
            return false;
        }

        return $user->role?->scope === 'parent' || $this->teaching->isParent($user);
    }

    /**
     * The people a published notice should reach, as accounts - never the
     * author, who already knows, and never a blocked login.
     *
     * For a CUSTOM notice the accounts are found directly from the chosen
     * readers - the logins of the chosen roles, of the chosen staff, and of
     * the chosen students' parents (guardian -> family -> child, as
     * ParentScope reads it) - rather than by walking every user in the
     * school. Each candidate is then asked sees(), so the bell never points
     * somebody at a notice the board would not show them.
     *
     * @return Collection<int, User>
     */
    private function audienceUsers(Notice $notice, ?int $except): Collection
    {
        $users = User::query()
            ->with(['role', 'staff', 'guardian'])
            ->whereNull('blocked_at')
            ->when($except, fn (Builder $q) => $q->whereKeyNot($except));

        if ($notice->isCustom()) {
            $chosen = $notice->recipients()->get()->groupBy('recipient_type')
                ->map(fn (Collection $rows) => $rows->map->recipientId()->filter()->values()->all());

            $roleIds = $chosen->get(NoticeRecipient::ROLE, []);
            $staffUsers = Staff::query()->whereKey($chosen->get(NoticeRecipient::STAFF, []))->whereNotNull('user_id')->pluck('user_id');
            $students = $this->targetedStudentIds($notice);
            $families = Student::query()->whereKey($students)->whereNotNull('family_id')->pluck('family_id');
            $parentUsers = $families->isEmpty()
                ? collect()
                : Guardian::query()->whereIn('family_id', $families)->whereNotNull('user_id')->pluck('user_id');

            $userIds = $staffUsers->merge($parentUsers)->unique()->values()->all();

            $users->where(fn (Builder $q) => $q
                ->whereIn('role_id', $roleIds ?: [0])
                ->orWhereIn('id', $userIds ?: [0]));
        }

        return $users->get()
            ->filter(fn (User $user) => $this->sees($user, $notice))
            ->values();
    }

    /**
     * The students a custom notice names, one by one or by their class or
     * section. None for a notice to a whole group.
     *
     * @return list<int>
     */
    private function targetedStudentIds(Notice $notice): array
    {
        if (! $notice->isCustom()) {
            return [];
        }

        $notice->loadMissing('recipients');
        $classKeys = $notice->recipients->where('recipient_type', NoticeRecipient::SCHOOL_CLASS)->map->classKey()->all();

        return array_values(array_unique(array_map('intval', [
            ...$notice->recipients->where('recipient_type', NoticeRecipient::STUDENT)->map->recipientId()->filter()->all(),
            ...($classKeys === [] ? [] : $this->enrolledIn($classKeys, (int) $notice->academic_session_id)->pluck('enrollments.student_id')->all()),
        ])));
    }

    /**
     * Each parent login of a child the notice names => that child's first
     * name(s), for the push title ("Riya: New notice").
     *
     * @return array<int, string>
     */
    private function childNamesByParent(Notice $notice): array
    {
        $students = $this->targetedStudentIds($notice);

        if ($students === []) {
            return [];
        }

        $children = Student::query()->whereKey($students)->whereNotNull('family_id')->orderBy('first_name')->get(['id', 'first_name', 'family_id']);
        $names = [];

        foreach (Guardian::query()->whereIn('family_id', $children->pluck('family_id')->unique()->values())->whereNotNull('user_id')->get(['user_id', 'family_id']) as $guardian) {
            $names[(int) $guardian->user_id] = $children->where('family_id', $guardian->family_id)->pluck('first_name')->filter()->unique()->implode(', ');
        }

        return $names;
    }

    /**
     * Tell everybody the notice is for: staff as staff, parents as parents
     * (`for` on the bell row and the push, Support\Push\Audience). A member
     * of staff linked to a family whose child the notice names (ViewAs) is
     * told as a parent too - their Parent view lists it.
     */
    private function tell(Notice $notice, ?int $except): void
    {
        $names = $this->childNamesByParent($notice);
        [$parents, $staff] = $this->audienceUsers($notice, $except)
            ->partition(fn (User $user) => Audience::ofRecipient($user) === Audience::PARENT);

        Notification::send($staff, new NoticePublished($notice, Audience::STAFF));
        Notification::send($parents, new NoticePublished($notice, Audience::PARENT, $names));

        if ($names !== []) {
            $linked = User::query()->whereKey(array_keys($names))->whereHas('staff')->has('guardian')
                ->whereNull('blocked_at')
                ->when($except, fn (Builder $q) => $q->whereKeyNot($except))
                ->get();

            Notification::send($linked, new NoticePublished($notice, Audience::PARENT, $names));
        }
    }

    /** Whether one person may see one notice - the same rule as visibleTo(). */
    public function sees(User $user, Notice $notice): bool
    {
        $parent = $this->isParentLogin($user);

        if ($notice->audience !== Notice::CUSTOM) {
            return ! $parent && in_array($notice->audience, $this->groupsOf($user), true);
        }

        $notice->loadMissing('recipients');
        $children = $parent ? ($this->parents->childIds($user) ?? []) : [];
        $staffId = $parent ? null : $user->staff?->id;

        $classKeys = $notice->recipients->where('recipient_type', NoticeRecipient::SCHOOL_CLASS)->map->classKey()->all();

        if ($children !== [] && $classKeys !== []
            && $this->enrolledIn($classKeys, (int) $notice->academic_session_id)->whereIn('enrollments.student_id', $children)->exists()) {
            return true;
        }

        return $notice->recipients->contains(fn (NoticeRecipient $r) => match ($r->recipient_type) {
            NoticeRecipient::ROLE => $user->role_id !== null && $r->role_id === (int) $user->role_id,
            NoticeRecipient::STAFF => $staffId !== null && $r->staff_id === (int) $staffId,
            NoticeRecipient::STUDENT => $r->student_id !== null && in_array($r->student_id, $children, true),
            default => false,
        });
    }

    // ------------------------------------------------ choosing the readers

    /**
     * Every role a notice can be addressed to: those that sign in, but not
     * super admin - who runs the school and reads whatever it likes. The
     * parent role is here on purpose: choosing it addresses every parent.
     *
     * @return list<array{id: int, name: string, code: string}>
     */
    public function recipientRoles(): array
    {
        return $this->recipientRoleQuery()
            ->ordered()
            ->get(['id', 'name', 'code'])
            ->map(fn (Role $role) => ['id' => (int) $role->id, 'name' => (string) $role->name, 'code' => (string) $role->code])
            ->values()->all();
    }

    /** @return Builder<Role> */
    private function recipientRoleQuery(): Builder
    {
        return Role::query()->signsIn()->where('code', '!=', 'super_admin');
    }

    /**
     * Members of staff still at the school (working or on leave), by name,
     * employee code or mobile - for the picker. $except are the ones already
     * chosen, left out so the list offers only what can still be added.
     *
     * @param  list<int>  $except
     * @return list<array{id: int, name: string, label: string}>
     */
    public function searchStaff(string $term, int $limit = 20, array $except = []): array
    {
        return Staff::query()
            ->whereIn('status', ['ACTIVE', 'ON_LEAVE'])
            ->search($term)
            ->when($except !== [], fn (Builder $q) => $q->whereKeyNot($except))
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->limit(max(1, min($limit, self::SEARCH_CAP)))
            ->get()
            ->map(fn (Staff $staff) => $this->staffOption($staff))
            ->values()->all();
    }

    /**
     * Students enrolled in the session being worked in, by name or admission
     * number, optionally in one class and section - for the picker. A student
     * who has left is not offered.
     *
     * $filters, all optional: classes ("12", or "12:3" for one section), rte
     * (YES or NO), late (only students with a fee past its due date).
     *
     * @param  list<int>  $except
     * @param  array{classes?: list<string>, rte?: string, late?: bool}  $filters
     * @return list<array{id: int, name: string, label: string}>
     */
    public function searchStudents(string $term, ?int $classId = null, ?int $sectionId = null, int $limit = 20, array $except = [], array $filters = []): array
    {
        $sessionId = $this->context->sessionId();

        if (! $sessionId) {
            return [];
        }

        $rte = $filters['rte'] ?? '';
        $rteConcession = $this->lookups->find('concession_type', 'RTE');

        return Enrollment::query()
            ->where('enrollments.academic_session_id', $sessionId)
            ->when(! empty($filters['classes']), fn (Builder $q) => $q->where(fn (Builder $w) => $this->inClasses($w, $filters['classes'])))
            // As Student::isRte().
            ->when($rte === 'YES', fn (Builder $q) => $q->whereHas('student', fn (Builder $s) => $s->where(fn (Builder $w) => $w->where('is_rte', true)->orWhere('concession_type_id', $rteConcession ?? 0))))
            ->when($rte === 'NO', fn (Builder $q) => $q->whereHas('student', fn (Builder $s) => $s->where(fn (Builder $w) => $w->where('is_rte', false)->orWhereNull('is_rte'))
                ->where(fn (Builder $w) => $w->whereNull('concession_type_id')->orWhere('concession_type_id', '!=', $rteConcession ?? 0))))
            ->when(! empty($filters['late']), fn (Builder $q) => $q->whereIn('enrollments.student_id', $this->dues->defaulterIds()))
            ->when($classId, fn (Builder $q) => $q->where('enrollments.school_class_id', $classId))
            ->when($sectionId, fn (Builder $q) => $q->where('enrollments.section_id', $sectionId))
            // Left the class this session (TC, withdrawn): not somebody to write to.
            ->where('enrollments.status', 'ACTIVE')
            ->when($except !== [], fn (Builder $q) => $q->whereNotIn('enrollments.student_id', $except))
            ->whereHas('student', fn (Builder $s) => $s->where('status', 'ACTIVE')->search($term))
            // By name without a join: a join would make the global scopes'
            // school_id ambiguous.
            ->orderBy(Student::query()->select('first_name')->whereColumn('students.id', 'enrollments.student_id')->limit(1))
            ->orderBy('enrollments.student_id')
            ->with(['student', 'schoolClass', 'section'])
            ->limit(max(1, min($limit, self::SEARCH_CAP)))
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->map(fn (Enrollment $e) => $this->studentOption($e->student, $e))
            ->values()->all();
    }

    /**
     * The chosen readers of a notice, labelled as the pickers label them - to
     * fill the edit form. A reader removed since is left out, and saving the
     * form then drops them.
     *
     * @return array{classes: list<string>, roles: list<array{id: int, name: string, label: string}>, staff: list<array{id: int, name: string, label: string}>, students: list<array{id: int, name: string, label: string}>}
     */
    public function recipientsOf(Notice $notice): array
    {
        $ids = $notice->recipients()->get()->groupBy('recipient_type')
            ->map(fn (Collection $rows) => $rows->map->recipientId()->filter()->values()->all());

        $roles = $this->recipientRoleQuery()->whereKey($ids->get(NoticeRecipient::ROLE, []))->ordered()->get()
            ->map(fn (Role $role) => ['id' => (int) $role->id, 'name' => (string) $role->name, 'label' => (string) $role->name]);

        $staff = Staff::query()->whereKey($ids->get(NoticeRecipient::STAFF, []))
            ->orderBy('first_name')->orderBy('last_name')->get()
            ->map(fn (Staff $s) => $this->staffOption($s));

        $sessionId = $this->context->sessionId();
        $students = Student::query()->whereKey($ids->get(NoticeRecipient::STUDENT, []))
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])
            ->orderBy('first_name')->orderBy('last_name')->get()
            ->map(fn (Student $s) => $this->studentOption($s, $s->enrollments->first()));

        return [
            'classes' => $notice->recipients()->where('recipient_type', NoticeRecipient::SCHOOL_CLASS)->get()->map->classKey()->all(),
            'roles' => $roles->values()->all(),
            'staff' => $staff->values()->all(),
            'students' => $students->values()->all(),
        ];
    }

    /** @return array{id: int, name: string, label: string} "Asha Rao · PRT · SPH-MEM-00001" */
    private function staffOption(Staff $staff): array
    {
        $name = $staff->fullName();

        return [
            'id' => (int) $staff->id,
            'name' => $name,
            'label' => collect([$name, $staff->lookupLabel('designation_code'), $staff->employee_code])->filter()->implode(' · '),
        ];
    }

    /** @return array{id: int, name: string, label: string} "Tushar Das · VI / A · Roll 7 · ADM-0012" */
    private function studentOption(Student $student, ?Enrollment $enrollment): array
    {
        $name = $student->fullName();
        $class = $enrollment?->classLabel();

        return [
            'id' => (int) $student->id,
            'name' => $name,
            'label' => collect([
                $name,
                $class !== '—' ? $class : null,
                $enrollment?->roll_no ? __('Roll :no', ['no' => $enrollment->roll_no]) : null,
                $student->admission_no,
            ])->filter()->implode(' · '),
        ];
    }

    /** The numbers on the board screen. */
    public function summary(?User $viewer = null): array
    {
        $today = CarbonImmutable::today();

        return [
            'live' => $this->sentList($viewer)->live($today)->count(),
            'drafts' => $this->sentList($viewer)->where('status', Notice::DRAFT)->count(),
            'upcoming' => $this->sentList($viewer)->published()->upcoming($today)->count(),
            'expiring' => $this->expiring($this->sentList($viewer), $today)->count(),
        ];
    }

    /**
     * The notices a sender works with on the Notice board (owner, 2026-12-04):
     * their own - written or put up from their login - unless they may see
     * every notice (notices.all: admin and principal by default). With no
     * viewer, every notice, as before.
     *
     * Only the notices of the session picked in the top bar (owner,
     * 2026-12-06): Notice has no session scope, BelongsToSession only stamps
     * the id on create. The board, its counts and the chatbot's drafts all
     * read through here.
     *
     * @return Builder<Notice>
     */
    public function sentList(?User $viewer): Builder
    {
        return Notice::query()->where('notices.academic_session_id', $this->context->sessionId())->when(
            $viewer !== null && ! $this->seesAllSent($viewer),
            fn (Builder $q) => $q->where(fn (Builder $own) => $own
                ->where('created_by', $viewer->id)
                ->orWhere('published_by', $viewer->id)),
        );
    }

    /**
     * Sent within these days (Y-m-d, either end open): put up on them, or for
     * a draft, written on them - the date the card shows (owner, 2026-12-04).
     *
     * @param  Builder<Notice>  $query
     * @return Builder<Notice>
     */
    private function sentBetween(Builder $query, ?string $from, ?string $to): Builder
    {
        $when = 'COALESCE(notices.published_at, notices.created_at)';

        return $query
            ->when($from, fn (Builder $q) => $q->whereRaw("$when >= ?", [CarbonImmutable::parse($from)->startOfDay()]))
            ->when($to, fn (Builder $q) => $q->whereRaw("$when < ?", [CarbonImmutable::parse($to)->addDay()->startOfDay()]));
    }

    public function seesAllSent(?User $viewer): bool
    {
        return $viewer !== null && Abilities::allows($viewer, self::SEES_ALL);
    }

    /**
     * On the board today and due to come down within a week.
     *
     * @param  Builder<Notice>  $query
     * @return Builder<Notice>
     */
    private function expiring(Builder $query, CarbonImmutable $today): Builder
    {
        return $query->live($today)
            ->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', $today->addDays(7)->toDateString());
    }

    /**
     * Everybody a notice was sent to, by name, for the board's "Sent to" list
     * (owner, 2026-12-04): staff with their designation, students with class,
     * section and admission number. A group notice ("Teaching staff") lists
     * the staff now in that group; a CUSTOM one its chosen staff, the staff in
     * its chosen roles, its chosen students and the students of its chosen
     * classes. A reader removed since is left out.
     *
     * @return array{staff: list<array{id: int, name: string, designation: string, code: ?string}>, students: list<array{id: int, name: string, class: string, section: string, admission_no: ?string}>}
     */
    public function sentTo(Notice $notice): array
    {
        $staff = Staff::query()->whereIn('status', ['ACTIVE', 'ON_LEAVE']);
        $studentIds = [];

        if ($notice->isCustom()) {
            $notice->loadMissing('recipients');
            $chosen = $notice->recipients->groupBy('recipient_type')
                ->map(fn (Collection $rows) => $rows->map->recipientId()->filter()->values()->all());
            $roleIds = $chosen->get(NoticeRecipient::ROLE, []);
            $staffIds = $chosen->get(NoticeRecipient::STAFF, []);

            $staff->where(fn (Builder $q) => $q->whereKey($staffIds ?: [0])
                ->when($roleIds !== [], fn (Builder $r) => $r->orWhereIn('user_id', User::query()->whereIn('role_id', $roleIds)->select('id'))));

            $classKeys = $notice->recipients->where('recipient_type', NoticeRecipient::SCHOOL_CLASS)->map->classKey()->all();
            $studentIds = array_values(array_unique([
                ...$chosen->get(NoticeRecipient::STUDENT, []),
                ...($classKeys === [] ? [] : $this->enrolledIn($classKeys, (int) $notice->academic_session_id)->pluck('enrollments.student_id')->all()),
            ]));
        } else {
            match ($notice->audience) {
                'TEACHING' => $staff->where('is_teaching', true),
                'OFFICE' => $staff->where('is_teaching', false),
                'HEADS' => $staff->whereIn('user_id', User::query()->whereHas('role', fn (Builder $r) => $r->whereIn('code', self::HEAD_ROLES))->select('id')),
                default => null,
            };
        }

        $staffRows = $staff->orderBy('first_name')->orderBy('last_name')->get()
            ->map(fn (Staff $s) => [
                'id' => (int) $s->id,
                'name' => $s->fullName(),
                'designation' => (string) ($s->lookupLabel('designation_code') ?: '—'),
                'code' => $s->employee_code,
            ])->values()->all();

        $sessionId = (int) $notice->academic_session_id;
        $studentRows = $studentIds === [] ? [] : Student::query()->whereKey($studentIds)
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])
            ->get()
            ->map(function (Student $s) {
                $enrollment = $s->enrollments->first();

                return [
                    'id' => (int) $s->id,
                    'name' => $s->fullName(),
                    'class' => (string) ($enrollment?->schoolClass?->name ?? '—'),
                    'class_order' => (int) ($enrollment?->schoolClass?->sequence ?? PHP_INT_MAX),
                    'section' => (string) ($enrollment?->section?->name ?? '—'),
                    'admission_no' => $s->admission_no,
                ];
            })
            ->sortBy([['class_order', 'asc'], ['section', 'asc'], ['name', 'asc']])
            ->map(fn (array $row) => collect($row)->except('class_order')->all())
            ->values()->all();

        return ['staff' => $staffRows, 'students' => $studentRows];
    }

    /** Everybody who could be an audience, for the screen's help text. */
    public function staffCount(): int
    {
        return Staff::query()->whereIn('status', ['ACTIVE', 'ON_LEAVE'])->count();
    }
}
