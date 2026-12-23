<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The part of a session's received RTE money adjusted to one student
 * (docs/design/rte-claim-received-plan.md §3). One row per student per
 * session; `amount` is the total adjusted so far.
 *
 * Holds no money of its own: the money is the Receipt in Accounts. Written
 * only through RteAdjustmentService.
 */
class RteClaimAdjustment extends Model
{
    use BelongsToSchool, BelongsToSession;

    /** A student's tag on RTE claims: the whole claim received, some of it, none. */
    public const ADJUSTED = 'adjusted';

    public const PART = 'part';

    public const PENDING = 'pending';

    public const TAGS = [self::ADJUSTED, self::PART, self::PENDING];

    protected $guarded = [];

    /** The tag for a student's claim and what is adjusted to it; null with no claim. */
    public static function tagFor(float $claim, float $adjusted): ?string
    {
        if ($claim <= 0.004) {
            return null;
        }

        return match (true) {
            $adjusted + 0.004 >= $claim => self::ADJUSTED,
            $adjusted > 0.004 => self::PART,
            default => self::PENDING,
        };
    }

    /** "Adjusted", "Part", "Pending" - what the screen and the export call a tag. */
    public static function tagLabel(?string $tag): string
    {
        return match ($tag) {
            self::ADJUSTED => __('Adjusted'),
            self::PART => __('Part'),
            self::PENDING => __('Pending'),
            default => '',
        };
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
