<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file the `reports` queue builds - a class's report cards, an export -
 * and waits behind a signed link. Written only through ReportFileService.
 */
class ReportFile extends Model
{
    use BelongsToSchool;

    public const QUEUED = 'QUEUED';

    public const RUNNING = 'RUNNING';

    public const READY = 'READY';

    public const FAILED = 'FAILED';

    /** Report cards for a class or section of one result. */
    public const REPORT_CARDS = 'report_cards';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isReady(): bool
    {
        return $this->status === self::READY && ! $this->hasExpired();
    }

    public function isWaiting(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->status === self::FAILED => __('Could not be built'),
            $this->hasExpired() => __('Expired'),
            $this->status === self::READY => __('Ready'),
            $this->status === self::RUNNING => __('Building…'),
            default => __('Waiting for the queue'),
        };
    }

    /** "1.4 MB" */
    public function sizeLabel(): ?string
    {
        return $this->bytes === null ? null : __(':n MB', ['n' => number_format($this->bytes / 1048576, 1)]);
    }

    public function scopeRecent(Builder $query): Builder
    {
        return $query->orderByDesc('id');
    }
}
