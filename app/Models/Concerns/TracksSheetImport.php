<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Excel sheet being read onto a register on the `imports` queue, a chunk
 * at a time (StudentImport, StaffImport): its status, its counts, and the
 * progress the page shows.
 *
 * @property string $status
 * @property int $total_rows
 * @property int $processed_rows
 * @property string|null $rejects_path
 */
trait TracksSheetImport
{
    public const QUEUED = 'QUEUED';

    public const RUNNING = 'RUNNING';

    public const DONE = 'DONE';

    public const FAILED = 'FAILED';

    /** The rows that were not imported, each with its reason. */
    abstract public function rejects(): HasMany;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isWaiting(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }

    public function hasRejectsFile(): bool
    {
        return $this->status === self::DONE && $this->rejects_path !== null;
    }

    /** 0-100, for the progress bar. */
    public function percent(): int
    {
        if ($this->status === self::DONE) {
            return 100;
        }

        return $this->total_rows > 0 ? (int) floor(min($this->processed_rows, $this->total_rows) * 100 / $this->total_rows) : 0;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::DONE => __('Finished'),
            self::FAILED => __('Stopped'),
            self::RUNNING => __('Importing…'),
            default => __('Waiting to start'),
        };
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeRecent(Builder $query): Builder
    {
        return $query->orderByDesc('id');
    }
}
