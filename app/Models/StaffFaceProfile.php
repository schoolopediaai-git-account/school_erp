<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A staff member's Face ID (staff-face-desktop-plan.md 4a): FID-0001 and so
 * on, one row per staff member, never reused in the school. Registering
 * again keeps the row and the Face ID with the next version; removing the
 * face, or the staff member leaving, retires it. Written only through
 * FaceDeskService and FaceKioskService::removeFace().
 *
 * @property int $id
 * @property int $school_id
 * @property int $staff_id
 * @property string $face_id
 * @property int $version
 * @property string $model_version
 * @property int|null $registered_by
 * @property Carbon $registered_at
 * @property Carbon|null $retired_at
 */
class StaffFaceProfile extends Model
{
    use BelongsToSchool;

    /** "FID-" and four digits or more. */
    public const PREFIX = 'FID-';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'registered_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    /** The Face ID for a number: 12 -> FID-0012. */
    public static function faceIdFor(int $number): string
    {
        return self::PREFIX.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    /** The number inside a Face ID: FID-0012 -> 12. */
    public static function numberOf(string $faceId): int
    {
        return (int) substr($faceId, strlen(self::PREFIX));
    }

    public function isLive(): bool
    {
        return $this->retired_at === null;
    }

    /**
     * @param  Builder<StaffFaceProfile>  $query
     * @return Builder<StaffFaceProfile>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('retired_at');
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<User, $this> */
    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    /** @return HasMany<StaffFaceTemplate, $this> */
    public function templates(): HasMany
    {
        return $this->hasMany(StaffFaceTemplate::class, 'face_profile_id');
    }
}
