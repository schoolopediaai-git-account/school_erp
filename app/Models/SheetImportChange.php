<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * One row of a student or staff import that went in: the person it added or
 * changed, and each column that changed - {column, old, new}, the column in
 * the school's wording at the time. Written only by SheetImporter.
 *
 * @property string $register 'students' or 'staff'
 * @property string $outcome 'created' or 'updated'
 * @property list<array{column: string, old: string|null, new: string|null}> $changes
 */
class SheetImportChange extends Model
{
    use BelongsToSchool;

    public const STUDENTS = 'students';

    public const STAFF = 'staff';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['changes' => 'array'];
    }

    /** The import this row came in on - a StudentImport or a StaffImport. */
    public function import(): ?Model
    {
        $model = $this->register === self::STAFF ? StaffImport::class : StudentImport::class;

        return $model::query()->find($this->import_id);
    }
}
