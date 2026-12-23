<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Lookup;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What a teacher or a department asked the store for ("Ask for items",
 * inventory-module.md §5.8, M19-31). Written only by StockRequestService:
 * asked, cancelled by the asker, refused with a reason, or given - in one
 * Stock out or in parts, each a StockService::issue() entry linked through
 * stock_request_entries.
 *
 * @property int $id
 * @property int $school_id
 * @property string $number
 * @property int $asked_by
 * @property int|null $staff_id
 * @property int|null $department_id
 * @property Carbon|null $needed_by
 * @property string $status
 * @property string|null $note
 * @property string|null $refused_reason
 * @property int|null $refused_by
 * @property Carbon|null $refused_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $given_at
 * @property Carbon|null $created_at
 * @property-read Collection<int, StockRequestLine> $lines
 * @property-read User $asker
 * @property-read Staff|null $staff
 * @property-read Lookup|null $department
 */
class StockRequest extends Model
{
    use BelongsToSchool;

    /** Nothing given yet. */
    public const WAITING = 'waiting';

    /** Some given; the rest still waiting. */
    public const PART_GIVEN = 'part_given';

    /** Everything asked for was given. */
    public const GIVEN = 'given';

    /** The store said no - to all of it, or to the rest after a part was given. */
    public const REFUSED = 'refused';

    /** The asker took it back before anything was given. */
    public const CANCELLED = 'cancelled';

    /** Still with the store: waiting, or part given. */
    public const OPEN = [self::WAITING, self::PART_GIVEN];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'needed_by' => 'date',
            'refused_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'given_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Whether anything at all has been given on it. */
    public function anythingGiven(): bool
    {
        return $this->lines->contains(fn (StockRequestLine $l) => bccomp((string) $l->qty_given, '0', 3) > 0);
    }

    /** The status in the words the screen shows. */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::WAITING => __('Waiting'),
            self::PART_GIVEN => __('Part given'),
            self::GIVEN => __('Given'),
            self::REFUSED => $this->anythingGiven() ? __('Part given, rest refused') : __('Refused'),
            self::CANCELLED => __('Cancelled'),
            default => $this->status,
        };
    }

    /** @param Builder<StockRequest> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', self::OPEN);
    }

    /** @return HasMany<StockRequestLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockRequestLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function asker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by');
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<Lookup, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'department_id');
    }

    /** @return BelongsTo<User, $this> */
    public function refuser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refused_by');
    }

    /** @return BelongsToMany<StockEntry, $this> the Stock out entries that gave it */
    public function entries(): BelongsToMany
    {
        return $this->belongsToMany(StockEntry::class, 'stock_request_entries')->withTimestamps()->orderBy('stock_entries.id');
    }
}
