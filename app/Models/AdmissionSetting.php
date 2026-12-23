<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Whether the school is taking admission applications, for which session and
 * classes, until when, and what it tells applicants (Admission settings).
 * One row per school; AdmissionSettingsService reads and writes it.
 */
class AdmissionSetting extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_open' => 'boolean',
            'last_date' => 'date',
        ];
    }

    /** @return BelongsTo<AcademicSession, $this> the session applicants join */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /** @return BelongsToMany<SchoolClass, $this> the classes open for applications */
    public function classes(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class, 'admission_setting_classes')->withTimestamps();
    }
}
