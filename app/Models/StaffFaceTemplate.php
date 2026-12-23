<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One registered face print of a staff member (staff-face-kiosk-contract.md
 * 2.5): the model's number list packed as little-endian float32
 * (pack('g*')), with the model that made it. Written only through
 * FaceDeskService::enrol(); a Face Desk print belongs to a Face ID
 * (face_profile_id), an old kiosk print has none.
 *
 * @property int $id
 * @property int $school_id
 * @property int $staff_id
 * @property int|null $face_profile_id
 * @property string $embedding packed float32 little-endian
 * @property int $dims
 * @property string $model_version
 * @property string|null $photo_path
 * @property int|null $enrolled_by
 * @property Carbon $enrolled_at
 */
class StaffFaceTemplate extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected $hidden = ['embedding'];

    protected function casts(): array
    {
        return [
            'dims' => 'integer',
            'enrolled_at' => 'datetime',
        ];
    }

    /**
     * Pack a number list the way the column keeps it.
     *
     * @param  list<float>  $vector
     */
    public static function pack(array $vector): string
    {
        return pack('g*', ...array_map('floatval', $vector));
    }

    /**
     * The face print as numbers.
     *
     * @return list<float>
     */
    public function vector(): array
    {
        $values = unpack('g*', (string) $this->embedding);

        return $values === false ? [] : array_values(array_map('floatval', $values));
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<StaffFaceProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(StaffFaceProfile::class, 'face_profile_id');
    }

    /** @return BelongsTo<User, $this> */
    public function enrolledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enrolled_by');
    }
}
