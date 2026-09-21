<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who a version applies to (M08-02): a class, a stream, a category, any mix of
 * them, or everybody.
 *
 * Null means "any", and the most specific match wins - class first, then
 * stream, then category, so "XI Science" beats "XI" and "XI EWS" beats "XI". That is what lets
 * "Class I-V" and "Class I-V, EWS" sit side by side without the school having
 * to build a second structure for the exception - the legacy ERP's answer,
 * which is how it ended up with eight fee groups for six classes.
 */
class FeeStructureScope extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    /** @return BelongsTo<FeeStructureVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(FeeStructureVersion::class, 'fee_structure_version_id');
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** @return BelongsTo<Lookup, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'category_id');
    }

    /** @return BelongsTo<Lookup, $this> */
    public function stream(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'stream_id');
    }

    /**
     * Class 4 · stream 2 · category 1, added up.
     *
     * Weights rather than a count, so the order is strict: a class-and-stream
     * row (6) beats a class-and-category row (5), which beats the class alone
     * (4). Two price lists at the same number are refused, never guessed.
     */
    public static function specificityOf(?int $classId, ?int $categoryId, ?int $streamId = null): int
    {
        return ($classId !== null ? 4 : 0) + ($streamId !== null ? 2 : 0) + ($categoryId !== null ? 1 : 0);
    }

    /** Does this row cover a student in this class, stream and category? */
    public function covers(?int $classId, ?int $categoryId, ?int $streamId): bool
    {
        return ($this->school_class_id === null || $this->school_class_id === $classId)
            && ($this->stream_id === null || $this->stream_id === $streamId)
            && ($this->category_id === null || $this->category_id === $categoryId);
    }
}
