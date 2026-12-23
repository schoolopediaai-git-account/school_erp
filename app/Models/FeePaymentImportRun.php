<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Support\Progress\BackgroundProgress;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Throwable;

/**
 * A big fee payments sheet being imported in the background, a part of 50
 * rows at a time on the `imports` queue. Written only through
 * FeePaymentImportRunService.
 */
class FeePaymentImportRun extends Model
{
    use BelongsToSchool;

    public const WAITING = 'WAITING';

    public const DONE = 'DONE';

    public const FAILED = 'FAILED';

    public const STOPPED = 'STOPPED';

    public const PHASE_SETUP = 'SETUP';

    public const PHASE_ROWS = 'ROWS';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'totals' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'seen_at' => 'datetime',
        ];
    }

    /** Still going: there are parts left to import. */
    public function isWaiting(): bool
    {
        return $this->status === self::WAITING;
    }

    /**
     * Whether any school has an import going on: waiting, and moved within
     * the last few minutes (a run nobody has moved for that long is stuck,
     * and must not hold the fee daily tasks back all day).
     */
    public static function anyGoingOn(): bool
    {
        try {
            return static::query()
                ->withoutGlobalScopes()
                ->where('status', self::WAITING)
                ->where('updated_at', '>=', now()->subMinutes(BackgroundProgress::STALE_AFTER_MINUTES))
                ->exists();
        } catch (Throwable) {
            // No table yet (a site updated without its SQL).
            return false;
        }
    }

    /** @return BelongsTo<User, $this> who pressed Import */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'academic_session_id');
    }
}
