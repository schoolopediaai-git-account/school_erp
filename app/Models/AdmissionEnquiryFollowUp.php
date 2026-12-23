<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One talk with an enquiring family (front-desk-module.md §4.2). Insert-only:
 * a mistake is put right by writing another follow up, so the history stays
 * as it happened. Update and delete throw.
 *
 * @property int $id
 * @property string|null $status_from
 * @property string|null $status_to
 */
class AdmissionEnquiryFollowUp extends Model
{
    use BelongsToSchool, HasLookups;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'followed_on' => 'date',
            'next_follow_up_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('A follow up is never changed. Write a new one instead.');
        });

        static::deleting(function () {
            throw new LogicException('A follow up is never removed. Write a new one instead.');
        });
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return ['mode_code' => ['followup_mode', 'mode_id']];
    }

    /** @return BelongsTo<AdmissionEnquiry, $this> */
    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(AdmissionEnquiry::class, 'admission_enquiry_id');
    }

    /** @return BelongsTo<User, $this> who wrote it */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function changedStatus(): bool
    {
        return $this->status_to !== null && $this->status_to !== $this->status_from;
    }
}
