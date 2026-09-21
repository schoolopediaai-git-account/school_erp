<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file in a staff member's personal file. Same private disk and same upload
 * handler as everything else - there is one way a file enters this system.
 *
 * Unlike a student document, some of these expire: police verification and
 * medical fitness are asked for at inspection with a date on them.
 */
class StaffDocument extends Model
{
    use BelongsToSchool, HasLookups, SoftDeletesKeepingKeys;

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return ['type' => ['staff_document_type', 'type_id']];
    }

    /** "Police verification" - the school's name for the type. */
    public function typeLabel(): string
    {
        return $this->lookupLabel('type') ?? (string) $this->type;
    }

    protected function casts(): array
    {
        return ['issued_on' => 'date', 'expires_on' => 'date'];
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** The only URL this file has: streamed by the app, never from public/. */
    public function url(): string
    {
        return route('files.staff', ['document' => $this]);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }

    public function reductionPercent(): int
    {
        if ($this->original_bytes <= 0) {
            return 0;
        }

        return (int) round((1 - ($this->bytes / $this->original_bytes)) * 100);
    }

    public function hasExpired(): bool
    {
        return $this->expires_on !== null && $this->expires_on->isPast();
    }

    /** Close enough to expiry that somebody should be chasing it. */
    public function expiresSoon(int $days = 60): bool
    {
        return $this->expires_on !== null
            && ! $this->hasExpired()
            && $this->expires_on->isBefore(now()->addDays($days));
    }
}
