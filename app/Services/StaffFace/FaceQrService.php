<?php

namespace App\Services\StaffFace;

use App\Models\StaffFaceQrCode;
use Carbon\Carbon;

/**
 * What is left of the old phone kiosk's day QR (staff-face-kiosk-plan.md
 * 3.1): the kiosk is switched off (staff-face-desk-contract.md 5), so no
 * code is made any more; the daily face task still deletes old codes.
 */
class FaceQrService
{
    /**
     * Delete codes from before today. Called by the daily face task.
     */
    public function prune(): int
    {
        return StaffFaceQrCode::query()->where('valid_on', '<', Carbon::today()->toDateString())->delete();
    }
}
