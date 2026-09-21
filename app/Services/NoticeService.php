<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Notice;
use App\Models\Staff;
use App\Models\User;
use App\Notifications\NoticePublished;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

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
 */
class NoticeService
{
    /** Roles that count as "heads" for a HEADS-only notice. */
    private const HEAD_ROLES = ['super_admin', 'admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department'];

    public function __construct(private readonly SchoolContext $context) {}

    // --------------------------------------------------------------- writes

    /** @param  array<string, mixed>  $data */
    public function save(array $data, ?Notice $notice = null, ?int $userId = null): Notice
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
        ];

        if ($notice) {
            $notice->update($attributes);

            return $notice->fresh();
        }

        return Notice::create($attributes + [
            'status' => Notice::DRAFT,
            'created_by' => $userId,
        ]);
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

        Notification::send($this->audienceUsers($notice, $userId), new NoticePublished($notice));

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

    public function pin(Notice $notice, bool $pinned): Notice
    {
        $notice->update(['is_pinned' => $pinned]);

        return $notice->fresh();
    }

    // ---------------------------------------------------------------- reads

    /**
     * The management screen's list: everything, newest first, filtered.
     *
     * @return Collection<int, Notice>
     */
    public function board(string $status = 'ALL', ?string $kind = null): Collection
    {
        return Notice::query()
            ->when($status !== 'ALL', fn (Builder $q) => $q->where('status', $status))
            ->when($kind, fn (Builder $q) => $q->where('kind', $kind))
            ->with(['publishedBy', 'createdBy'])
            ->boardOrder()
            ->get();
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
            ->with('publishedBy')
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
            ->limit($limit)
            ->get();
    }

    /**
     * The audience rule, in one place.
     *
     * Teaching and office are read from the **staff record**, not the login
     * role: a teacher who is also the exam coordinator still teaches, and it
     * is the staff row that says so. Somebody with no staff record - an office
     * login that belongs to no one person - sees the everybody notices and the
     * heads' notices if their role is a head's.
     */
    private function visibleTo(Builder $query, User $user): Builder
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

        return $query->whereIn('audience', $groups);
    }

    /**
     * The people a published notice should reach, as accounts - never the
     * author, who already knows.
     *
     * @return Collection<int, User>
     */
    private function audienceUsers(Notice $notice, ?int $except): Collection
    {
        return User::query()
            ->with(['role', 'staff'])
            ->when($except, fn (Builder $q) => $q->whereKeyNot($except))
            ->get()
            ->filter(fn (User $user) => $this->sees($user, $notice))
            ->values();
    }

    /** Whether one person may see one notice - the same rule as visibleTo(). */
    public function sees(User $user, Notice $notice): bool
    {
        return match ($notice->audience) {
            'TEACHING' => (bool) $user->staff?->is_teaching,
            'OFFICE' => $user->staff !== null && ! $user->staff->is_teaching,
            'HEADS' => in_array($user->role?->code, self::HEAD_ROLES, true),
            default => true,
        };
    }

    /** The numbers on the board screen. */
    public function summary(): array
    {
        $today = CarbonImmutable::today();

        return [
            'live' => Notice::query()->live($today)->count(),
            'drafts' => Notice::query()->where('status', Notice::DRAFT)->count(),
            'upcoming' => Notice::query()->published()->upcoming($today)->count(),
            'expiring' => Notice::query()->live($today)
                ->whereNotNull('expires_on')
                ->whereDate('expires_on', '<=', $today->addDays(7)->toDateString())
                ->count(),
        ];
    }

    /** Everybody who could be an audience, for the screen's help text. */
    public function staffCount(): int
    {
        return Staff::query()->whereIn('status', ['ACTIVE', 'ON_LEAVE'])->count();
    }
}
