<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One code of the day's QR on the office screen (staff-face-kiosk-contract.md
 * 2.2). Only the hash is kept; made and found through FaceQrService.
 *
 * @property int $id
 * @property int $school_id
 * @property string $code_hash
 * @property Carbon $valid_on
 * @property Carbon $expires_at
 * @property int|null $created_by
 */
class StaffFaceQrCode extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'valid_on' => 'date',
            'expires_at' => 'datetime',
        ];
    }
}
