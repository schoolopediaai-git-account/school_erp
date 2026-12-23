<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One document type's place on the school's admission application: asked or
 * not, when it is required, photo only or not, the note the applicant reads,
 * and its order. Edited on Admission settings -> Documents; read through
 * App\Support\Admissions\AdmissionDocumentRules.
 */
class AdmissionDocumentRule extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_asked' => 'boolean',
            'images_only' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<Lookup, $this> the row of student_document_type */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'document_type_id');
    }
}
