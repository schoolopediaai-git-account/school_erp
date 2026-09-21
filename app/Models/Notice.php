<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    /**
     * Who a notice is for. Deliberately four broad groups rather than a list
     * of roles: a person putting up "school closes at 12:30" should not have
     * to think about the role table, and a group that is too fine is a group
     * somebody gets wrong.
     */
    public const AUDIENCES = ['ALL', 'TEACHING', 'OFFICE', 'HEADS'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'event_on' => 'date',
            'publish_on' => 'date',
            'expires_on' => 'date',
            'is_pinned' => 'boolean',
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

    public function audienceLabel(): string
    {
        return match ($this->audience) {
            'TEACHING' => __('Teaching staff'),
            'OFFICE' => __('Office staff'),
            'HEADS' => __('Heads only'),
            default => __('Everybody'),
        };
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
