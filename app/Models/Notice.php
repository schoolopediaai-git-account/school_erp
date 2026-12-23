<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Support\Files\Attachment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * One notice on the board - or one event, which is a notice with a date.
 * Written only through NoticeService.
 */
class Notice extends Model
{
    use BelongsToSchool, BelongsToSession, SoftDeletesKeepingKeys;

    public const NOTICE = 'NOTICE';

    public const EVENT = 'EVENT';

    public const DRAFT = 'DRAFT';

    public const PUBLISHED = 'PUBLISHED';

    public const ARCHIVED = 'ARCHIVED';

    /** Addressed to chosen roles, members of staff and students (NoticeRecipient). */
    public const CUSTOM = 'CUSTOM';

    /**
     * Who a notice is for. Four broad groups first, because a person putting
     * up "school closes at 12:30" should not have to think about the role
     * table. The groups are all staff groups - ALL means all staff, and a
     * parent never reads one.
     *
     * CUSTOM is the fifth (owner, 2026-09-26): chosen roles, chosen members of
     * staff, chosen students - any mix. A student's notice is read by that
     * student's parents, since students do not sign in.
     */
    public const AUDIENCES = ['ALL', 'TEACHING', 'OFFICE', 'HEADS', self::CUSTOM];

    /**
     * What a list of notices loads so audienceLabel() names its readers
     * without a query per notice.
     */
    public const RECIPIENT_RELATIONS = ['recipients.role', 'recipients.staff', 'recipients.student', 'recipients.schoolClass', 'recipients.section'];

    /**
     * Gives a list of notices what audienceLabel() reads, and no more: every
     * reader row, but a name only for the rows the label names (one or two of
     * a kind, up to four classes). A board page of 20 notices has 6,000
     * readers; drawing every one's student record took half a second (owner,
     * 2026-12-04: no page over a second). Use as ->afterQuery(...).
     *
     * @param  iterable<Notice>  $notices
     */
    public static function loadAudienceNames(iterable $notices): void
    {
        // afterQuery() runs on pluck() and value() too: only notices get names.
        $notices = collect($notices)->filter(fn ($n) => $n instanceof Notice)->values();
        if ($notices->isEmpty()) {
            return;
        }

        (new \Illuminate\Database\Eloquent\Collection($notices->all()))->loadMissing('recipients');

        $named = $notices->flatMap(fn (Notice $notice) => $notice->recipients
            ->groupBy('recipient_type')
            ->flatMap(fn ($rows, $type) => $rows->count() <= ($type === NoticeRecipient::SCHOOL_CLASS ? 4 : 2) ? $rows : []))
            ->values();

        if ($named->isNotEmpty()) {
            (new \Illuminate\Database\Eloquent\Collection($named->all()))->loadMissing(['role', 'staff', 'student', 'schoolClass', 'section']);
        }
    }

    /**
     * What may be attached: a PDF, a Word file, or a photograph - a circular
     * is as often a phone photo of the printed sheet as a PDF. Sniffed, not
     * trusted by its extension (Support\Files\Attachment).
     */
    public const ATTACHMENT_MIMES = Attachment::DOCUMENTS + Attachment::PHOTOS;

    public const MAX_ATTACHMENT_KB = 10240;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'event_on' => 'date',
            'publish_on' => 'date',
            'expires_on' => 'date',
            'is_pinned' => 'boolean',
            'attachment_bytes' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The chosen readers of a CUSTOM notice. Empty for the four groups.
     *
     * @return HasMany<NoticeRecipient, $this>
     */
    public function recipients(): HasMany
    {
        return $this->hasMany(NoticeRecipient::class);
    }

    public function hasAttachment(): bool
    {
        return $this->attachment_path !== null;
    }

    /** A photograph, which the reading page can show rather than only link to. */
    public function attachmentIsPhoto(): bool
    {
        return $this->hasAttachment() && Attachment::isPhoto($this->attachment_mime);
    }

    /** "PDF · 240 KB", "JPG · 1.2 MB", or null with nothing attached. */
    public function attachmentLabel(): ?string
    {
        if (! $this->hasAttachment()) {
            return null;
        }

        return Attachment::label($this->attachment_mime, $this->attachment_name, (int) $this->attachment_bytes);
    }

    public function isCustom(): bool
    {
        return $this->audience === self::CUSTOM;
    }

    public function isEvent(): bool
    {
        return $this->kind === self::EVENT && $this->event_on !== null;
    }

    public function isPublished(): bool
    {
        return $this->status === self::PUBLISHED;
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::PUBLISHED);
    }

    /**
     * Published, started, and not yet expired - what "on the board today"
     * means. A notice with no expiry stays until somebody takes it down.
     */
    public function scopeLive(Builder $query, CarbonInterface $on): Builder
    {
        $date = $on->toDateString();

        return $query->published()
            ->whereDate('publish_on', '<=', $date)
            // orWhere, not where: "no end date" OR "not past it". Chained as
            // an AND this reads "has no expiry and its expiry is in the
            // future", which nothing can satisfy - the board came up empty.
            ->where(fn (Builder $q) => $q->whereNull('expires_on')->orWhereDate('expires_on', '>=', $date));
    }

    /** Events still to happen, soonest first. */
    public function scopeUpcoming(Builder $query, CarbonInterface $from): Builder
    {
        return $query->where('kind', self::EVENT)
            ->whereNotNull('event_on')
            ->whereDate('event_on', '>=', $from->toDateString())
            ->orderBy('event_on');
    }

    /**
     * The board's own order: pinned first, then an event by when it happens
     * and a notice by when it went up. A notice posted this morning should
     * not push next week's meeting off the top of somebody's dashboard.
     */
    public function scopeBoardOrder(Builder $query): Builder
    {
        return $query->orderByDesc('is_pinned')
            ->orderByRaw('coalesce(event_on, publish_on) desc')
            ->orderByDesc('id');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::PUBLISHED => __('On the board'),
            self::ARCHIVED => __('Taken down'),
            default => __('Draft'),
        };
    }

    /**
     * Who the notice is for, as a person reads it. $nameStudents is false on
     * what a parent reads: a notice for three children must not tell one
     * child's parent the other two names - they are counted instead.
     */
    public function audienceLabel(bool $nameStudents = true): string
    {
        return match ($this->audience) {
            'TEACHING' => __('Teaching staff'),
            'OFFICE' => __('Office staff'),
            'HEADS' => __('Heads only'),
            self::CUSTOM => $this->recipientSummary($nameStudents),
            // It always meant the staff: a parent does not read an ALL notice.
            default => __('All staff'),
        };
    }

    /**
     * "Class teacher, Accountant · 2 staff · 3 students": each kind by name
     * when there are one or two of it, else by count - a label that names
     * forty children is not a label.
     *
     * A reader removed since the notice was written still counts, but is not
     * named.
     */
    private function recipientSummary(bool $nameStudents): string
    {
        self::loadAudienceNames([$this]);

        /** @var Collection<string, Collection<int, NoticeRecipient>> $byType */
        $byType = $this->recipients->groupBy('recipient_type');

        $part = function (string $type, callable $counted, bool $named = true) use ($byType): ?string {
            $rows = $byType->get($type, collect());

            if ($rows->isEmpty()) {
                return null;
            }

            // Names asked only when they are shown: loadAudienceNames() drew
            // no others, and asking would fetch them one by one.
            $names = $named && $rows->count() <= 2 ? $rows->map(fn (NoticeRecipient $r) => $r->displayName())->filter() : null;

            return $names !== null && $names->count() === $rows->count()
                ? $names->implode(', ')
                : $counted($rows->count());
        };

        // "Class V, Class VI (A)": up to four by name, else how many classes.
        $classes = $byType->get(NoticeRecipient::SCHOOL_CLASS, collect());
        $classNames = $classes->count() <= 4 ? $classes->map(fn (NoticeRecipient $r) => $r->displayName())->filter() : null;
        $classCount = $classes->pluck('school_class_id')->unique()->count();

        return collect([
            match (true) {
                $classes->isEmpty() => null,
                $classNames !== null && $classNames->isNotEmpty() => $classNames->implode(', '),
                default => trans_choice('{1}:count class|[2,*]:count classes', $classCount, ['count' => $classCount]),
            },
            $part(NoticeRecipient::ROLE, fn (int $n) => trans_choice(':count role|:count roles', $n, ['count' => $n])),
            $part(NoticeRecipient::STAFF, fn (int $n) => trans_choice(':count staff|:count staff', $n, ['count' => $n])),
            $part(NoticeRecipient::STUDENT, fn (int $n) => trans_choice(':count student|:count students', $n, ['count' => $n]), $nameStudents),
        ])->filter()->implode(' · ') ?: __('Chosen people');
    }

    /** "5 Oct · 09:00 · Primary wing", or null for a plain notice. */
    public function whenLabel(): ?string
    {
        if (! $this->isEvent()) {
            return null;
        }

        return collect([
            $this->event_on->translatedFormat('j M'),
            $this->event_time,
            $this->venue,
        ])->filter()->implode(' · ');
    }
}
