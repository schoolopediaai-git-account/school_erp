<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one exam's admit cards print besides the schedule: the exam name on
 * the card (null = the exam's own name, '' = none) and the numbered
 * instructions. Written only through AdmitCardService::saveWording().
 *
 * @property ?string $title
 * @property list<string> $instructions
 */
class AdmitCardSetting extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['instructions' => 'array'];
    }

    /** @return BelongsTo<Exam, $this> */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }
}
