<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Guardian extends Model
{
    use BelongsToSchool, HasFactory, HasLookups;

    protected $guarded = [];

    /**
     * FATHER and MOTHER are built-in codes the student record relies on
     * (Student::father()); a school's own relationships sit beside them.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lookupAttributes(): array
    {
        return [
            'relationship' => ['relationship', 'relationship_id'],
            'qualification_code' => ['qualification', 'qualification_id'],
        ];
    }

    protected function casts(): array
    {
        return [
            'annual_income' => 'decimal:2',
            'is_primary_contact' => 'boolean',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
