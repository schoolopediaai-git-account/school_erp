<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A fee, waive off or concession that was deleted, as it was. Written only
 * through FeeEntryRemovalService, and never changed or deleted itself.
 */
class FeeEntryDeletion extends Model
{
    use BelongsToSchool;

    public $timestamps = false;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['entry_date' => 'date', 'deleted_on' => 'datetime', 'amount' => 'decimal:2', 'fine_amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        $refuse = fn () => throw new LedgerIsAppendOnly('The record of a deleted fee cannot be changed or deleted.');

        static::updating($refuse);
        static::deleting($refuse);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Lookup, $this> */
    public function mode(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'mode_id');
    }

    /** @return BelongsTo<User, $this> */
    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }
}
