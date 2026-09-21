<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One move from a session to the next (M07): the rules it follows, the list
 * it produced, and where it has got to. Written only through RolloverService.
 */
class SessionRollover extends Model
{
    use BelongsToSchool, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    public const DRAFT = 'DRAFT';

    public const APPROVED = 'APPROVED';

    public const DONE = 'DONE';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'rules' => 'array',
            'previewed_at' => 'datetime',
            'approved_at' => 'datetime',
            'executed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function fromSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'from_session_id');
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function toSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class, 'to_session_id');
    }

    /** @return BelongsTo<ResultSetup, $this> */
    public function resultSetup(): BelongsTo
    {
        return $this->belongsTo(ResultSetup::class, 'result_setup_id');
    }

    /** @return HasMany<SessionRolloverStudent, $this> */
    public function students(): HasMany
    {
        return $this->hasMany(SessionRolloverStudent::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function executedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }

    public function isApproved(): bool
    {
        return in_array($this->status, [self::APPROVED, self::DONE], true);
    }

    public function isDone(): bool
    {
        return $this->status === self::DONE;
    }

    public function rule(string $key, string $default = ''): string
    {
        return (string) ($this->rules[$key] ?? $default);
    }

    public function scopeRecent(Builder $query): Builder
    {
        return $query->orderByDesc('id');
    }
}
